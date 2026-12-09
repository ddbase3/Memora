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
 * https://base3.de
 * https://github.com/ddbase3/Memora
 **********************************************************************/

namespace Base3\Memora\Service;

use Base3\CoreFoundation\Api\IClassMap;
use Base3\CoreFoundation\Event\Api\IEventManager;
use Base3\Memora\Event\MemoraEntryChangedEvent;
use Base3\Memora\Api\IMemoraCreateExtension;
use Base3\Memora\Api\IMemoraQueryExtension;
use Base3\Memora\Api\IMemoraQueryService;
use Base3\Memora\Api\IMemoraInventoryReader;
use Base3\Memora\Extension\AccessExtension;
use Base3\Memora\Extension\LoadAccessExtension;
use Base3\Memora\Api\IMemoraUpdateExtension;
use Base3\ResourceFoundation\Api\IEntityDataService;
use Base3\ResourceFoundation\Api\IEntityProfileService;
use Base3\ResourceFoundation\Exception\AccessDeniedException;
use Base3\ResourceFoundation\Exception\QueryValidationException;

class MemoraEntityDataService implements IEntityDataService, IMemoraInventoryReader {

	public function __construct(
		private readonly IMemoraQueryService $dataqueryservice,
		private readonly IClassMap $classmap,
		private readonly IEntityProfileService $profiles,
		private readonly IEventManager $events
	) {}

	public function getEntries(array $options = []): array {
		return $this->readEntries($this->applyProfileOptions($options), $this->getQueryExtensions());
	}

	public function getInventoryEntries(int $afterId, int $limit, ?array $types = null): array {
		if ($afterId < 0 || $limit <= 0) throw new \InvalidArgumentException('Invalid inventory cursor or limit.');
		if ($types !== null) {
			if (!array_is_list($types)) throw new \InvalidArgumentException('Invalid inventory type selection.');
			foreach ($types as $type) {
				if (!is_string($type) || trim($type) === '') throw new \InvalidArgumentException('Invalid inventory type alias.');
			}
			if ($types === []) return [];
		}
		$options = [
			'archive' => 'all',
			'loadtype' => true,
			'orderfield' => 'id',
			'orderdir' => 'ASC',
			'limitcount' => $limit,
			'filter' => [
				'type' => 'op', 'operator' => 'AND',
				'params' => [
					$this->inventoryContentFilter(),
					[
						'type' => 'op', 'operator' => '>',
						'params' => [
							['type' => 'fld', 'table' => 'base3system_sysentry', 'field' => 'id'],
							$afterId
						]
					]
				]
			]
		];
		// Reuse Memora's native FilterByTypeExtension, before ORDER BY / LIMIT.
		if ($types !== null) $options['type'] = array_values(array_unique($types));
		return $this->readEntries($options, $this->getInventoryExtensions());
	}

	public function getInventoryEntry(int $id, bool $withPayload = false): ?array {
		if ($id <= 0) throw new \InvalidArgumentException('Invalid inventory entry ID.');
		$options = ['entry' => $id, 'archive' => 'all', 'loadtype' => true, 'filter' => $this->inventoryContentFilter()];
		if ($withPayload) $options += ['loaddata' => true, 'loadname' => true];
		$rows = $this->readEntries($options, $this->getInventoryExtensions());
		return $rows[0] ?? null;
	}

	public function getInventoryEntriesByIds(array $ids): array {
		if ($ids === []) return [];
		foreach ($ids as $id) {
			if (!is_int($id) || $id <= 0) throw new \InvalidArgumentException('Invalid inventory reference ID.');
		}
		return $this->readEntries([
			'entry' => array_values(array_unique($ids)), 'archive' => 'all', 'loadtype' => true
		], $this->getInventoryExtensions());
	}

	/**
	 * Native XRM type 1 reserves a UUID for references to nonlocal or moved entries.
	 * Such rows are not content entries (see Base3Xrm::getAllEntryIds()).
	 * Apply this before the page limit and to exact content lookups, not to relation lookups.
	 */
	private function inventoryContentFilter(): array {
		return [
			'type' => 'op', 'operator' => '!=',
			'params' => [
				['type' => 'fld', 'table' => 'base3system_sysentry', 'field' => 'type_id'],
				1
			]
		];
	}

	private function getQueryExtensions(): array {
		$extensions = $this->classmap->getInstancesByInterface(IMemoraQueryExtension::class);
		usort($extensions, fn($a, $b) => $a->getPriority() <=> $b->getPriority());
		return $extensions;
	}

	private function getInventoryExtensions(): array {
		// Only the native actor-dependent access projections are omitted for the
		// internal storage snapshot. No request option can select this path.
		return array_values(array_filter($this->getQueryExtensions(), static fn($extension): bool =>
			!($extension instanceof AccessExtension) && !($extension instanceof LoadAccessExtension)
		));
	}

	private function readEntries(array $options, array $extensions): array {
		$query = [
			'type' => 'select',
			'fields' => [],
			'table' => null,
			'where' => []
		];

		foreach ($extensions as $ext) {
			if ($ext->isApplicable($options)) {
				$query = $ext->applyToQuery($query, $options);
			}
		}

		if (!empty($query['where']) && is_array($query['where'])) {
			if (!isset($query['where']['type']) && count($query['where']) > 1) {
				$query['where'] = [
					'type' => 'op',
					'operator' => 'AND',
					'params' => $query['where']
				];
			} elseif (empty($query['where'])) {
				unset($query['where']);
			}
		}

		$result = $this->dataqueryservice->executeQuery($query);
		$rows = $result->rows ?? [];

		foreach ($extensions as $ext) {
			if ($ext->isApplicable($options)) {
				$rows = $ext->processResult($rows, $options);
			}
		}

		return $rows;
	}

	public function getEntry(int|string $id, array $options = []): ?array {
		$options['entry'] = $id;
		$entries = $this->getEntries($options);
		return $entries[0] ?? null;
	}

	public function createEntry(array $data): int|string {
		$entry = $data['entry'] ?? $data;

		if (!is_array($entry) || empty($entry)) {
			throw new \InvalidArgumentException("createEntry expects an 'entry' array payload.");
		}

		$extensions = $this->classmap->getInstancesByInterface(IMemoraCreateExtension::class);
		if (empty($extensions)) {
			throw new \RuntimeException("No IMemoraCreateExtension implementations registered.");
		}

		usort($extensions, fn($a, $b) => $a->getPriority() <=> $b->getPriority());

		$context = [
			'entry_id' => null,
			'type_id' => null,
			'type_alias' => null,
			'type_dbtable' => null,
			'type_primary' => null,
			'transaction_queries' => []
		];

		foreach ($extensions as $ext) {
			if ($ext->isApplicable($entry)) {
				$ext->beforeCreate($entry, $context);
			}
		}

		foreach ($extensions as $ext) {
			if (!$ext->isApplicable($entry)) continue;
			$ext->create($entry, $context);
		}

		if (empty($context['entry_id'])) {
			throw new \RuntimeException("Create pipeline finished without setting context['entry_id'].");
		}

		$txQueries = $context['transaction_queries'] ?? [];
		if (is_array($txQueries) && count($txQueries)) {
			try {
				$this->dataqueryservice->executeQuery([
					'type' => 'transaction',
					'queries' => $txQueries
				]);
			} catch (\Throwable $e) {
				try {
					$this->dataqueryservice->executeQuery([
						'type' => 'delete',
						'table' => 'base3system_sysentry',
						'where' => [
							'type' => 'op',
							'operator' => '=',
							'params' => [
								[ 'type' => 'fld', 'table' => 'base3system_sysentry', 'field' => 'id' ],
								$context['entry_id']
							]
						],
						'limit' => 1
					]);
				} catch (\Throwable $cleanupError) {
				}

				throw $e;
			}
		}

		try {
			foreach ($extensions as $ext) {
				if ($ext->isApplicable($entry)) {
					$ext->afterCreate($entry, $context);
				}
			}
		} finally {
			$this->publishChange('created', (int)$context['entry_id'], is_array($entry['allocs'] ?? null) ? $entry['allocs'] : []);
		}
		return $context['entry_id'];
	}

	public function updateEntry(int|string $id, array $patch): int|string {
		$patch = $patch['patch'] ?? $patch;

		if (!is_array($patch) || empty($patch)) {
			throw new \InvalidArgumentException("updateEntry expects a non-empty patch array.");
		}

		$currentEntry = $this->getEntry($id, [
			'loadaccess' => true
		]);

		if ($currentEntry === null) {
			throw new \RuntimeException("Entry not found: " . $id);
		}
		if (($currentEntry['access'] ?? 'none') !== 'edit') {
			throw new AccessDeniedException("Update denied for entry " . $id . ".");
		}
		if (!empty($currentEntry['dellock'])) {
			throw new \RuntimeException("Entry " . $id . " is delete-locked and cannot be updated.");
		}

		$extensions = $this->classmap->getInstancesByInterface(IMemoraUpdateExtension::class);
		if (empty($extensions)) {
			throw new \RuntimeException("No IMemoraUpdateExtension implementations registered.");
		}

		usort($extensions, fn($a, $b) => $a->getPriority() <=> $b->getPriority());

		$context = [
			'entry_id' => (int)$id,
			'current_entry' => $currentEntry,
			'transaction_queries' => []
		];

		foreach ($extensions as $ext) {
			if ($ext->isApplicable($patch)) {
				$ext->beforeUpdate($patch, $context);
			}
		}

		foreach ($extensions as $ext) {
			if (!$ext->isApplicable($patch)) continue;
			$ext->update($patch, $context);
		}

		$txQueries = $context['transaction_queries'] ?? [];
		if (!is_array($txQueries) || empty($txQueries)) {
			throw new \InvalidArgumentException("Patch did not contain any supported update operations.");
		}

		$affectedPeers = $this->affectedUpdatePeers((int)$id, $patch);
		$this->dataqueryservice->executeQuery([
			'type' => 'transaction',
			'queries' => $txQueries
		]);

		try {
			foreach ($extensions as $ext) {
				if ($ext->isApplicable($patch)) {
					$ext->afterUpdate($patch, $context);
				}
			}
		} finally {
			$this->publishChange('updated', (int)$id, $affectedPeers);
		}
		return $id;
	}

	public function deleteEntry(int|string $id): bool {
		$entry = $this->getEntry($id, [
			'loadaccess' => true
		]);

		if (!$entry) return false;
		if (($entry['access'] ?? 'none') !== 'edit') return false;
		if (!empty($entry['dellock'])) return false;

		$query = [
			'type' => 'delete',
			'table' => 'base3system_sysentry',
			'where' => [
				'type' => 'op',
				'operator' => '=',
				'params' => [
					[ 'type' => 'fld', 'table' => 'base3system_sysentry', 'field' => 'id' ],
					$id
				]
			],
			'limit' => 1
		];

		try {
			$affectedPeers = $this->readRelationPeerIds((int)$id);
			$result = $this->dataqueryservice->executeQuery($query);
		} catch (AccessDeniedException|QueryValidationException|\Throwable $e) {
			return false;
		}

		$sql = $result->debugSql ?? '';
		if ($sql !== '' && str_contains($sql, '❌ DB Error:')) {
			return false;
		}

		if (($result->affectedRows ?? 0) > 0) $this->publishChange('deleted', (int)$id, $affectedPeers);
		return true;
	}

	/** Reads all peers through the relation owner's native query, before removal. */
	private function readRelationPeerIds(int $id): array {
		try {
			$rows = $this->dataqueryservice->executeQuery(MemoraRelationService::buildRelationsQuery($id))->rows;
			return array_map('intval', array_column($rows, 'peer_id'));
		} catch (\Throwable $e) {
			// A notification read cannot add a new authorization requirement to native writes.
			error_log('Memora relation change notification incomplete: ' . $e::class);
			return [];
		}
	}

	/** Uses the normalized pairs from UpdateAllocsUpdateExtension. */
	private function affectedUpdatePeers(int $id, array $patch): array {
		$ids = array_key_exists('replaceallocs', $patch) ? $this->readRelationPeerIds($id) : [];
		foreach (['replaceallocs', 'addallocs'] as $key) {
			foreach (is_array($patch[$key] ?? null) ? $patch[$key] : [] as $pair) {
				$ids[] = $pair['entry_id_1'] === $id ? $pair['entry_id_2'] : $pair['entry_id_1'];
			}
		}
		return array_merge($ids, is_array($patch['removeallocs'] ?? null) ? $patch['removeallocs'] : []);
	}

	/**
	 * Native writes are already committed. An observer cannot undo them or
	 * report a failed write to the caller. Do not log content or grant values.
	 */
	private function publishChange(string $operation, int $id, array $peers): void {
		try {
			$ids = array_values(array_unique(array_filter(array_map('intval', $peers), static fn(int $peer): bool => $peer > 0 && $peer !== $id)));
			$this->events->fire(new MemoraEntryChangedEvent($operation, $id, $ids));
		} catch (\Throwable $e) {
			error_log('Memora entry change notification failed: ' . $operation . ' (' . $e::class . ')');
		}
	}

	private function applyProfileOptions(array $options): array {
		if (!empty($options['ignoreprofile']) || isset($options['entry'])) {
			unset($options['ignoreprofile']);
			return $options;
		}

		$profile = $this->profiles->getActiveProfile();
		if (!$profile || empty($profile['profile'])) {
			return $options;
		}

		$expr = (string)$profile['profile'];
		preg_match_all('/\[(.*?)\]/', $expr, $matches);

		foreach ($matches[1] as $block) {
			if (!str_contains($block, '=')) continue;

			[$key, $val] = explode('=', $block, 2);
			$key = trim($key);
			$val = trim($val);

			switch ($key) {
				case 'excludealloc':
				case 'excludetag':
				case 'tag':
				case 'module':
					$options[$key] = $this->mergeOptionList($options[$key] ?? [], $val);
					break;

				case 'archive':
					if ($val !== '') {
						$options['archive'] = $val;
					}
					break;

				default:
					break;
			}
		}

		return $options;
	}

	private function mergeOptionList(mixed $current, mixed $append): array {
		$values = array_merge(
			$this->normalizeOptionList($current),
			$this->normalizeOptionList($append)
		);

		return array_values(array_unique($values));
	}

	private function normalizeOptionList(mixed $value): array {
		if (is_array($value)) {
			$result = [];

			foreach ($value as $item) {
				foreach ($this->normalizeOptionList($item) as $normalizedItem) {
					$result[] = $normalizedItem;
				}
			}

			return array_values(array_unique($result));
		}

		$string = trim((string)$value);
		if ($string === '') {
			return [];
		}

		$parts = array_map('trim', explode(',', $string));
		$parts = array_filter($parts, static fn(string $part): bool => $part !== '');

		return array_values(array_unique($parts));
	}
}
