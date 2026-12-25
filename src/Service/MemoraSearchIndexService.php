<?php declare(strict_types=1);

/***********************************************************************
 * This file is part of Memora for BASE3 Framework.
 *
 * Memora is a modular XRM/CRM backend and knowledge graph for BASE3.
 * It provides structured entities, relations, metadata and tags.
 * ResourceFoundation contracts govern its shared entity services.
 *
 * Developed by Daniel Dahme
 * Licensed under GPL-3.0
 * https://www.gnu.org/licenses/gpl-3.0.en.html
 *
 * https://base3.de/v/memora
 * https://github.com/ddbase3/Memora
 **********************************************************************/

namespace Base3\Memora\Service;

use Base3\CoreFoundation\Database\Api\IDatabase;
use Base3\CoreFoundation\State\Api\IStateStore;
use Base3\Memora\Search\SearchIndexWords;

/**
 * Maintains the existing local SQL search index. This is an internal worker service, not a resource API.
 */
final class MemoraSearchIndexService {

	public const STATE_KEY = 'memora.searchindex.cursor.v1';
	private const DEFAULT_LANGUAGE = 1;
	private const BATCH_SIZE = 100;
	private const SAFETY_SECONDS = 120;
	private const LOCK = "CONCAT('base3.memora.search.', MD5(DATABASE()))";

	public function __construct(
		private readonly IDatabase $database,
		private readonly IStateStore $state
	) {}

	/**
	 * Run one bounded batch, including cleanup; persists progress only after a successful entry commit.
	 */
	public function runBatch(): array {
		return $this->database->withConnectionScope(function() {
			$this->database->connect();
			if (!$this->database->connected()) throw new \RuntimeException('memora.searchindex.database');
			$lock = $this->scalar('SELECT GET_LOCK(' . self::LOCK . ', 0)');
			if ((string)$lock === '0') return ['locked' => true];
			if ((string)$lock !== '1') throw new \RuntimeException('memora.searchindex.lock');
			try {
				// No DDL. Do not pretend that a MyISAM delete/insert can be rolled back.
				$engine = $this->scalar("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='base3system_syssearch'");
				if (strtoupper((string)$engine) !== 'INNODB') throw new \RuntimeException('memora.searchindex.transactional_table_required');
				$entryEngine = $this->scalar("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='base3system_sysentry'");
				if (strtoupper((string)$entryEngine) !== 'INNODB') throw new \RuntimeException('memora.searchindex.transactional_entry_required');
				$cursor = $this->state->get(self::STATE_KEY);
				$this->check();
				if ($cursor === null) {
					$cursor = ['phase' => 'initial', 'id' => 0, 'since' => $this->cutoff()];
					$this->saveCursor($cursor);
				}
				$this->validateCursor($cursor);
				$indexed = 0;
				if ($cursor['phase'] === 'initial') {
					$rows = $this->rows('SELECT id FROM base3system_sysentry WHERE id > ' . $cursor['id'] . ' ORDER BY id LIMIT ' . self::BATCH_SIZE);
					foreach ($rows as $row) {
						$id = (int)$row['id'];
						$this->indexEntry($id);
						$cursor['id'] = $id;
						$this->saveCursor($cursor);
						$indexed++;
					}
					if (count($rows) < self::BATCH_SIZE) {
						$cursor = [
							'phase' => 'incremental',
							'from' => $cursor['since'],
							'until' => null,
							'changed' => $cursor['since'],
							'id' => 0
						];
						$this->saveCursor($cursor);
					}
				} else {
					$indexed = $this->incremental($cursor);
				}
				$removed = $this->removeOrphans();
				return ['phase' => $cursor['phase'], 'indexed' => $indexed, 'removed' => $removed];
			} finally {
				$this->scalar('SELECT RELEASE_LOCK(' . self::LOCK . ')');
			}
		});
	}

	private function incremental(array &$cursor): int {
		if ($cursor['until'] === null) {
			$until = $this->cutoff();
			if ($until <= $cursor['from']) return 0;
			$cursor['until'] = $until;
			$this->saveCursor($cursor);
		}
		$from = $this->quote($cursor['from']);
		$until = $this->quote($cursor['until']);
		$changed = $this->quote($cursor['changed']);
		$rows = $this->rows(
			'SELECT id, changed FROM base3system_sysentry WHERE changed >= ' . $from . ' AND changed < ' . $until
			. ' AND (changed > ' . $changed . ' OR (changed = ' . $changed . ' AND id > ' . $cursor['id'] . ')) ORDER BY changed, id LIMIT ' . self::BATCH_SIZE
		);
		foreach ($rows as $row) {
			$this->indexEntry((int)$row['id']);
			$cursor['changed'] = (string)$row['changed'];
			$cursor['id'] = (int)$row['id'];
			$this->saveCursor($cursor);
		}
		if (count($rows) < self::BATCH_SIZE) {
			$cursor['from'] = $cursor['until'];
			$cursor['changed'] = $cursor['from'];
			$cursor['id'] = 0;
			$cursor['until'] = null;
			$this->saveCursor($cursor);
		}
		return count($rows);
	}

	/**
	 * Replaces all languages for one entry in a single transaction; also handles a concurrently deleted entry.
	 */
	private function indexEntry(int $id): void {
		$this->database->beginTransaction();
		$this->check();
		try {
			$entry = $this->single('SELECT id, type_id FROM base3system_sysentry WHERE id=' . $id . ' FOR UPDATE');
			$texts = $entry === null ? [] : $this->loadTexts($id, (int)$entry['type_id']);
			$values = [];
			foreach ($texts as $lang => $text) {
				foreach (SearchIndexWords::materialize($text) as $word) {
					$values[] = '(' . $id . ',' . (int)$lang . ',' . $word . ')';
				}
			}
			$this->execute('DELETE FROM base3system_syssearch WHERE entry_id=' . $id);
			foreach (array_chunk($values, 500) as $chunk) {
				$this->execute(
					'INSERT INTO base3system_syssearch (entry_id,lang_id,word) VALUES ' . implode(
						',',
						$chunk
					)
				);
			}
			$this->database->commit();
			$this->check();
		} catch (\Throwable $e) {
			$this->database->rollback();
			throw $e;
		}
	}

	private function loadTexts(int $id, int $typeId): array {
		$texts = [];
		foreach ($this->rows('SELECT lang_id, name FROM base3system_sysname WHERE entry_id=' . $id) as $name) {
			$lang = (int)$name['lang_id'];
			if ($lang <= 0) continue;
			$texts[$lang] = ($texts[$lang] ?? '') . ' ' . $name['name'];
		}
		$type = $this->single('SELECT * FROM base3system_systype WHERE id=' . $typeId);
		if ($type === null) throw new \RuntimeException('memora.searchindex.type_missing');
		if (empty($type['dbtable'])) return $texts;
		$table = $this->payloadTable((string)$type['dbtable']);
		$primary = $this->identifier((string)$type['primary']);
		$base = $this->single('SELECT * FROM ' . $table . ' WHERE ' . $primary . '=' . $id);
		if ($base === null) return $texts;
		$baseText = $this->payloadText($base, $type['alias'], [(string)$type['primary']]);
		if (empty($type['desctable'])) {
			$texts[self::DEFAULT_LANGUAGE] = ($texts[self::DEFAULT_LANGUAGE] ?? '') . ' ' . $baseText;
			return $texts;
		}
		$descTable = $this->payloadTable((string)$type['desctable']);
		$descKey = $this->identifier((string)$type['desckey']);
		$descLang = (string)$type['desclang'];
		$this->identifier($descLang);
		$descriptions = $this->rows('SELECT * FROM ' . $descTable . ' WHERE ' . $descKey . '=' . $id);
		if (!$descriptions) $texts[self::DEFAULT_LANGUAGE] = ($texts[self::DEFAULT_LANGUAGE] ?? '') . ' ' . $baseText;
		foreach ($descriptions as $description) {
			$lang = (int)($description[$descLang] ?? 0);
			if ($lang <= 0) continue;
			$texts[$lang] = ($texts[$lang] ?? '') . ' ' . $baseText . ' ' . $this->payloadText(
				$description,
				$type['alias'],
				[
					(string)$type['desckey'],
					$descLang
				]
			);
		}
		return $texts;
	}

	private function payloadText(array $row, string $type, array $excluded): string {
		$values = [];
		foreach ($row as $field => $value) {
			if (in_array($field, $excluded, true) || !is_string($value)) continue;
			// Account data fields can contain credentials. Do not create a searchable derivative of them.
			if ($type === 'account' && preg_match('/^data[0-4]$/', $field)) continue;
			if (preg_match('/password|passwd|secret|token|private.?key/i', $field)) continue;
			if ($type === 'file' && in_array($field, ['tmpname', 'preview'], true)) continue;
			if ($type === 'file' && $field === 'content' && !str_starts_with(
				(string)($row['mime'] ?? ''),
				'text/'
			)) continue;
			if (!preg_match('//u', $value)) continue;
			$values[] = $value;
		}
		return implode(' ', $values);
	}

	private function removeOrphans(): int {
		$rows = $this->rows('SELECT DISTINCT s.entry_id FROM base3system_syssearch s LEFT JOIN base3system_sysentry e ON e.id=s.entry_id WHERE e.id IS NULL ORDER BY s.entry_id LIMIT ' . self::BATCH_SIZE);
		if (!$rows) return 0;
		$ids = implode(',', array_map('intval', array_column($rows, 'entry_id')));
		$this->execute('DELETE s FROM base3system_syssearch s LEFT JOIN base3system_sysentry e ON e.id=s.entry_id WHERE e.id IS NULL AND s.entry_id IN (' . $ids . ')');
		return count($rows);
	}

	private function cutoff(): string {
		// Both the current Memora write path and legacy Entry use PHP date(), not the database clock.
		return date('Y-m-d H:i:s', time() - self::SAFETY_SECONDS);
	}

	private function validateCursor(mixed $cursor): void {
		if (!is_array($cursor) || !isset($cursor['phase'], $cursor['id']) || !is_int($cursor['id']) || $cursor['id'] < 0) throw new \RuntimeException('memora.searchindex.cursor');
		$fields = match ($cursor['phase']) {
			'initial' => ['since'],
			'incremental' => ['from', 'changed'],
			default => throw new \RuntimeException('memora.searchindex.cursor')
		};
		if ($cursor['phase'] === 'incremental' && (!array_key_exists(
			'until',
			$cursor
		))) throw new \RuntimeException('memora.searchindex.cursor');
		if (isset($cursor['until'])) $fields[] = 'until';
		foreach ($fields as $field) {
			if (!is_string($cursor[$field] ?? null) || !preg_match(
				'/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D',
				$cursor[$field]
			)) throw new \RuntimeException('memora.searchindex.cursor');
		}
	}

	private function saveCursor(array $cursor): void {
		$this->state->set(self::STATE_KEY, $cursor);
		$this->state->flush();
		$this->check();
	}

	private function payloadTable(string $name): string {
		if (!preg_match(
			'/^base3system_entry[a-zA-Z0-9_]+$/D',
			$name
		)) throw new \RuntimeException('memora.searchindex.payload_table');
		return $this->identifier($name);
	}

	private function identifier(string $name): string {
		if (!preg_match(
			'/^[A-Za-z_][A-Za-z0-9_]*$/D',
			$name
		)) throw new \RuntimeException('memora.searchindex.identifier');
		return '`' . $name . '`';
	}

	private function quote(string $value): string {
		return "'" . $this->database->escape($value) . "'";
	}

	private function rows(string $sql): array {
		$result = $this->database->multiQuery($sql);
		$this->check();
		return $result;
	}

	private function single(string $sql): ?array {
		$result = $this->database->singleQuery($sql);
		$this->check();
		return $result;
	}

	private function scalar(string $sql): mixed {
		$result = $this->database->scalarQuery($sql);
		$this->check();
		return $result;
	}

	private function execute(string $sql): void {
		$this->database->nonQuery($sql);
		$this->check();
	}

	private function check(): void {
		if ($this->database->isError()) throw new \RuntimeException('memora.searchindex.database_error.' . $this->database->errorNumber());
	}
}
