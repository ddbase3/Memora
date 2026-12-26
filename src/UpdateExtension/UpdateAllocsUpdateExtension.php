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

namespace Base3\Memora\UpdateExtension;

use Base3\CoreFoundation\Api\ISortable;
use Base3\Memora\Api\IMemoraUpdateExtension;
use Base3\Memora\Api\IMemoraQueryService;
use Base3\Memora\Query\EntryQueryExpression as Q;

class UpdateAllocsUpdateExtension implements IMemoraUpdateExtension, ISortable {

	public function __construct(private readonly IMemoraQueryService $dataqueryservice) {}

	public function isApplicable(array $patch): bool {
		return !empty($patch['addallocs'])
			|| !empty($patch['removeallocs'])
			|| array_key_exists('replaceallocs', $patch);
	}

	public function beforeUpdate(array &$patch, array &$context): void {
		$hasReplace = array_key_exists('replaceallocs', $patch);
		$hasAddRemove = !empty($patch['addallocs']) || !empty($patch['removeallocs']);

		if ($hasReplace && $hasAddRemove) {
			throw new \InvalidArgumentException("updateEntry patch must not combine replaceallocs with addallocs/removeallocs.");
		}

		$entryId = (int)($context['entry_id'] ?? 0);
		if ($entryId <= 0) {
			throw new \RuntimeException("Missing context['entry_id'] in update pipeline.");
		}

		if (array_key_exists('replaceallocs', $patch)) {
			$patch['replaceallocs'] = $this->normalizeAllocs(
				$patch['replaceallocs'],
				$entryId,
				'replaceallocs'
			);
		}
		if (array_key_exists('addallocs', $patch)) {
			$patch['addallocs'] = $this->normalizeAllocs($patch['addallocs'], $entryId, 'addallocs');
		}
		if (array_key_exists('removeallocs', $patch)) {
			$patch['removeallocs'] = $this->normalizePeerIds(
				$patch['removeallocs'],
				$entryId,
				'removeallocs'
			);
		}
	}

	public function update(array $patch, array &$context): void {
		$entryId = (int)($context['entry_id'] ?? 0);
		if ($entryId <= 0) {
			throw new \RuntimeException("Missing context['entry_id'] in update pipeline.");
		}

		if (array_key_exists('replaceallocs', $patch)) {
			$context['transaction_queries'][] = [
				'type' => 'delete',
				'table' => 'base3system_sysalloc',
				'where' => [
					'type' => 'op',
					'operator' => 'OR',
					'params' => [
						[
							'type' => 'op',
							'operator' => '=',
							'params' => [
								[
									'type' => 'fld',
									'table' => 'base3system_sysalloc',
									'field' => 'entry_id_1'
								],
								$entryId
							]
						],
						[
							'type' => 'op',
							'operator' => '=',
							'params' => [
								[
									'type' => 'fld',
									'table' => 'base3system_sysalloc',
									'field' => 'entry_id_2'
								],
								$entryId
							]
						]
					]
				]
			];

			$replace = $patch['replaceallocs'] ?? [];
			if (!empty($replace)) {
				$values = [];
				foreach ($replace as $pair) {
					$values[] = [
						'entry_id_1' => $pair['entry_id_1'],
						'entry_id_2' => $pair['entry_id_2']
					];
				}

				$context['transaction_queries'][] = [
					'type' => 'insert',
					'ignore' => true,
					'table' => 'base3system_sysalloc',
					'values' => $values
				];
			}

			return;
		}

		$remove = $patch['removeallocs'] ?? [];
		if (!empty($remove)) {
			$context['transaction_queries'][] = [
				'type' => 'delete',
				'table' => 'base3system_sysalloc',
				'where' => $this->relationCondition($entryId, $remove)
			];
		}

		$add = $patch['addallocs'] ?? [];
		if (!empty($add)) {
			$values = $this->missingAllocations($entryId, $add, $remove);
			if ($values !== []) {
				$context['transaction_queries'][] = [
					'type' => 'insert',
					'ignore' => true,
					'table' => 'base3system_sysalloc',
					'values' => $values
				];
			}
		}
	}

	/**
	 * Both stored orientations denote the same allocation. Select and remove
	 * by the same native predicate, without transforming existing row IDs.
	 * @param int $entryId Native source ID.
	 * @param int[] $peerIds Nonempty list of native peer IDs.
	 * @return array Structured DataHawk condition.
	 */
	private function relationCondition(int $entryId, array $peerIds): array {
		$table = 'base3system_sysalloc';
		$first = Q::field($table, 'entry_id_1');
		$second = Q::field($table, 'entry_id_2');
		return Q::op(
			'OR',
			Q::op('AND', Q::op('=', $first, $entryId), Q::op('IN', $second, ...$peerIds)),
			Q::op('AND', Q::op('=', $second, $entryId), Q::op('IN', $first, ...$peerIds))
		);
	}

	/**
	 * Keep existing allocations (including legacy reverse rows) unchanged.
	 * Runs in Memora's write transaction after both endpoint rows were locked
	 * and source edit access was verified. The locking read observes current
	 * rows even within an existing transaction snapshot. Remove-then-add
	 * retains its established semantics for overlapping delta payloads.
	 * @param int $entryId Native source ID.
	 * @param array<int,array{entry_id_1:int,entry_id_2:int}> $add Canonical requested pairs.
	 * @param int[] $remove Peers scheduled for removal in the same transaction.
	 * @return array<int,array{entry_id_1:int,entry_id_2:int}> Only pairs requiring insertion.
	 * @throws \RuntimeException On an untrustworthy native query result.
	 */
	private function missingAllocations(int $entryId, array $add, array $remove): array {
		$values = [];
		foreach ($add as $pair) {
			$peerId = $pair['entry_id_1'] === $entryId ? $pair['entry_id_2'] : $pair['entry_id_1'];
			$values[$peerId] = $pair;
		}
		$check = array_values(array_diff(array_keys($values), $remove));
		if ($check === []) return array_values($values);

		$table = 'base3system_sysalloc';
		$result = $this->dataqueryservice->executeQuery([
			'type' => 'select',
			'table' => $table,
			'fields' => [
				['element' => Q::field($table, 'entry_id_1'), 'alias' => 'entry_id_1'],
				['element' => Q::field($table, 'entry_id_2'), 'alias' => 'entry_id_2']
			],
			'where' => $this->relationCondition($entryId, $check),
			'for_update' => true
		]);
		foreach ($result->rows as $row) {
			$first = $row['entry_id_1'] ?? null;
			$second = $row['entry_id_2'] ?? null;
			if ((!is_int($first) && !is_string($first)) || !ctype_digit((string)$first)
				|| (!is_int($second) && !is_string($second)) || !ctype_digit((string)$second)) {
				throw new \RuntimeException('Invalid native allocation result.');
			}
			$first = (int)$first;
			$second = (int)$second;
			$peerId = $first === $entryId ? $second : ($second === $entryId ? $first : 0);
			if (!in_array($peerId, $check, true)) throw new \RuntimeException('Unexpected native allocation result.');
			unset($values[$peerId]);
		}
		return array_values($values);
	}

	public function afterUpdate(array $patch, array &$context): void {}

	private function normalizeAllocs(mixed $value, int $entryId, string $key): array {
		if (!is_array($value)) {
			throw new \InvalidArgumentException("updateEntry patch['" . $key . "'] must be an array.");
		}

		$normalized = [];

		foreach ($value as $peerId) {
			if (is_string($peerId) && ctype_digit($peerId)) {
				$peerId = (int)$peerId;
			}
			if (!is_int($peerId) || $peerId <= 0 || $peerId === $entryId) {
				continue;
			}

			$pair = $this->makeCanonicalPair($entryId, $peerId);
			$normalized[$pair['entry_id_1'] . ':' . $pair['entry_id_2']] = $pair;
		}

		return array_values($normalized);
	}

	private function normalizePeerIds(mixed $value, int $entryId, string $key): array {
		if (!is_array($value)) {
			throw new \InvalidArgumentException("updateEntry patch['" . $key . "'] must be an array.");
		}

		$normalized = [];

		foreach ($value as $peerId) {
			if (is_string($peerId) && ctype_digit($peerId)) {
				$peerId = (int)$peerId;
			}
			if (!is_int($peerId) || $peerId <= 0 || $peerId === $entryId) {
				continue;
			}

			$normalized[$peerId] = $peerId;
		}

		return array_values($normalized);
	}

	private function makeCanonicalPair(int $entryId, int $peerId): array {
		if ($entryId < $peerId) {
			return [
				'entry_id_1' => $entryId,
				'entry_id_2' => $peerId
			];
		}

		return [
			'entry_id_1' => $peerId,
			'entry_id_2' => $entryId
		];
	}

	public function getPriority(): int {
		return 400;
	}
}
