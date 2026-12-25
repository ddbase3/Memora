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

namespace Base3\Memora\Test\Service;

use Base3\CoreFoundation\Database\Api\IDatabase;
use RuntimeException;

/**
 * In-memory transaction double: tests the service's actual SQL calls and commit order.
 */
final class SearchIndexDatabaseDouble implements IDatabase {

	public array $entries = [];
	public array $names = [];
	public array $index = [];
	public bool $failInsert = false;
	public bool $locked = false;
	public string $engine = 'InnoDB';
	public int $commits = 0;
	public int $rollbacks = 0;
	private ?array $snapshot = null;
	private bool $connected = false;
	private array $result = [];
	public function withConnectionScope(callable $work): mixed { return $work(); }


	public function connect(): void { $this->connected = true; }
	public function connected(): bool { return $this->connected; }
	public function disconnect(): void { $this->connected = false; }
	public function beginTransaction(): void { $this->snapshot = $this->index; }
	public function commit(): void { $this->snapshot = null; $this->commits++; }
	public function rollback(): void { $this->index = $this->snapshot ?? $this->index; $this->snapshot = null; $this->rollbacks++; }
	public function escape(string $str): string { return str_replace("'", "''", $str); }
	public function isError(): bool { return false; }
	public function errorNumber(): int { return 0; }
	public function errorMessage(): string { return ''; }
	public function affectedRows(): int { return 0; }
	public function insertId(): int|string { return 0; }

	public function scalarQuery(string $query): mixed {
		if (str_contains($query, 'GET_LOCK(')) return $this->locked ? 0 : 1;
		if (str_contains($query, 'RELEASE_LOCK(')) return 1;
		if (str_contains($query, 'information_schema.TABLES')) return $this->engine;
		throw new RuntimeException('Unexpected scalar SQL: ' . $query);
	}

	public function singleQuery(string $query): ?array {
		if (preg_match(
			'/^SELECT id, type_id FROM base3system_sysentry WHERE id=(\d+) FOR UPDATE$/D',
			$query,
			$m
		)) {
			return $this->entries[(int)$m[1]] ?? null;
		}
		if ($query === 'SELECT * FROM base3system_systype WHERE id=2') return [
			'alias' => 'contact',
			'dbtable' => 'base3system_entrycontact',
			'primary' => 'id',
			'desctable' => ''
		];
		if (preg_match(
			'/^SELECT \* FROM `base3system_entrycontact` WHERE `id`=(\d+)$/D',
			$query,
			$m
		)) return [
			'id' => (int)$m[1],
			'description' => 'Nacht',
			'secret' => 'Vertraulich'
		];
		throw new RuntimeException('Unexpected single SQL: ' . $query);
	}

	public function &multiQuery(string $query): array {
		if (preg_match(
			'/^SELECT id FROM base3system_sysentry WHERE id > (\d+) ORDER BY id LIMIT (\d+)$/D',
			$query,
			$m
		)) {
			$ids = array_keys($this->entries);
			sort($ids);
			$this->result = array_map(
				static fn($id) => ['id' => $id],
				array_slice(
					array_values(
						array_filter(
							$ids,
							static fn($id) => $id > (int)$m[1]
						)
					),
					0,
					(int)$m[2]
				)
			);
		} elseif (preg_match(
			'/^SELECT lang_id, name FROM base3system_sysname WHERE entry_id=(\d+)$/D',
			$query,
			$m
		)) {
			$this->result = $this->names[(int)$m[1]] ?? [];
		} elseif (str_starts_with($query, 'SELECT DISTINCT s.entry_id FROM base3system_syssearch')) {
			$this->result = array_map(
				static fn($id) => ['entry_id' => $id],
				array_keys(
					array_diff_key(
						$this->index,
						$this->entries
					)
				)
			);
		} elseif (preg_match(
			"/^SELECT id, changed FROM base3system_sysentry WHERE changed >= '([^']+)' AND changed < '([^']+)' AND \\(changed > '([^']+)' OR \\(changed = '([^']+)' AND id > (\\d+)\\)\\) ORDER BY changed, id LIMIT (\\d+)$/D",
			$query,
			$m
		)) {
			$this->result = array_values(
				array_filter(
					$this->entries,
					static fn($e) => $e['changed'] >= $m[1] && $e['changed'] < $m[2] && ($e['changed'] > $m[3] || ($e['changed'] === $m[4] && $e['id'] > (int)$m[5]))
				)
			);
			usort($this->result, static fn($a,$b) => [$a['changed'],$a['id']] <=> [$b['changed'],$b['id']]);
			$this->result = array_slice($this->result, 0, (int)$m[6]);
		} else {
			throw new RuntimeException('Unexpected rows SQL: ' . $query);
		}
		return $this->result;
	}

	public function &listQuery(string $query): array {
		throw new RuntimeException('Unexpected list SQL: ' . $query);
	}

	public function nonQuery(string $query): void {
		if (preg_match('/^DELETE FROM base3system_syssearch WHERE entry_id=(\d+)$/D', $query, $m)) {
			unset($this->index[(int)$m[1]]);
			return;
		}
		if (str_starts_with($query, 'INSERT INTO base3system_syssearch (entry_id,lang_id,word) VALUES ')) {
			if ($this->failInsert) throw new RuntimeException('Test insert failure');
			preg_match_all('/\((\d+),(\d+),(\d+)\)/', $query, $matches, PREG_SET_ORDER);
			foreach ($matches as $m) $this->index[(int)$m[1]][(int)$m[2]][] = $m[3];
			return;
		}
		if (str_starts_with($query, 'DELETE s FROM base3system_syssearch')) {
			$this->index = array_intersect_key($this->index, $this->entries);
			return;
		}
		throw new RuntimeException('Unexpected write SQL: ' . $query);
	}
}
