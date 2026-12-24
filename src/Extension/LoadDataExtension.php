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

namespace Base3\Memora\Extension;

use Base3\CoreFoundation\Api\ISortable;
use Base3\Memora\Api\IMemoraQueryExtension;
use Base3\Memora\Api\IMemoraQueryService;

class LoadDataExtension implements IMemoraQueryExtension, ISortable {

	public function __construct(
		private readonly IMemoraQueryService $dataqueryservice
	) {}

	public function isApplicable(array $options): bool {
		return !empty($options['loaddata']);
	}

	public function applyToQuery(array $query, array $options): array {
		$existingAliases = array_column($query['fields'] ?? [], 'alias');

		// Temporary helper field for grouped payload loading.
		if (!in_array('type_alias', $existingAliases, true)) {
			$query['fields'][] = [
				'element' => [ 'type' => 'fld', 'table' => 'base3system_systype', 'field' => 'alias' ],
				'alias' => 'type_alias'
			];
		}

		// Helper fields for payload table resolution.
		if (!in_array('type_dbtable', $existingAliases, true)) {
			$query['fields'][] = [
				'element' => [
					'type' => 'fld',
					'table' => 'base3system_systype',
					'field' => 'dbtable'
				],
				'alias' => 'type_dbtable'
			];
		}
		if (!in_array('type_primary', $existingAliases, true)) {
			$query['fields'][] = [
				'element' => [
					'type' => 'fld',
					'table' => 'base3system_systype',
					'field' => 'primary'
				],
				'alias' => 'type_primary'
			];
		}

		return $query;
	}

	public function processResult(array $rows, array $options): array {
		if (empty($rows)) {
			return $rows;
		}

		$typeGroups = [];
		foreach ($rows as $row) {
			$type = $row['type_alias'] ?? null;
			if ($type) {
				$typeGroups[$type][] = $row;
			}
		}

		foreach ($typeGroups as $typeAlias => $entries) {
			$dbtable = $entries[0]['type_dbtable'] ?? null;
			$primary = $entries[0]['type_primary'] ?? 'id';

			if (!$dbtable || !$primary) continue;

			$ids = array_values(
				array_filter(
					array_column($entries, 'id'),
					static fn($id): bool => $id !== null && $id !== ''
				)
			);

			if (empty($ids)) continue;

			// The bounded read service supplies schema-validated fields for an exact projection.
			$payloadFields = ['*'];
			if (isset($options['readpayloadfields'])) {
				$selected = $options['readpayloadfields'][$typeAlias] ?? [];
				if ($selected === []) continue;
				$payloadFields = array_values(array_unique([$primary, ...$selected]));
			}
			$payloadQuery = [
				'type' => 'select',
				'fields' => array_map(
					static fn(string $field): array => [
						'element' => [
							'type' => 'fld',
							'table' => $dbtable,
							'field' => $field
						]
					],
					$payloadFields
				),
				'table' => $dbtable,
				'where' => [
					'type' => 'op',
					'operator' => 'IN',
					'params' => [
						[ 'type' => 'fld', 'table' => $dbtable, 'field' => $primary ],
						$ids
					]
				]
			];

			$payloadResult = $this->dataqueryservice->executeQuery($payloadQuery);
			$payloadRows = $payloadResult->rows ?? [];
			if (empty($payloadRows)) continue;

			$payloadById = [];
			foreach ($payloadRows as $p) {
				if (array_key_exists($primary, $p)) {
					$payloadById[$p[$primary]] = $p;
				}
			}

			foreach ($rows as &$row) {
				if (($row['type_alias'] ?? null) === $typeAlias && array_key_exists(
					$row['id'],
					$payloadById
				)) {
					$row['data'] = $payloadById[$row['id']];
				}
			}
			unset($row);
		}

		foreach ($rows as &$row) {
			unset($row['type_alias'], $row['type_dbtable'], $row['type_primary']);
		}
		unset($row);

		return $rows;
	}

	public function getPriority(): int {
		return 990;
	}
}
