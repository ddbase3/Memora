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
use Base3\Memora\Api\IMemoraMetadataTypes;
use Base3\Memora\Api\IMemoraQueryExtension;
use Base3\Memora\Api\IMemoraQueryService;
use Base3\Memora\Query\EntryQueryExpression as Q;

class LoadMetadataExtension implements IMemoraQueryExtension, ISortable {

	public function __construct(
		private readonly IMemoraQueryService $dataqueryservice,
		private readonly IMemoraMetadataTypes $types
	) {}

	public function isApplicable(array $options): bool {
		return !empty($options['loadmetadata']);
	}

	public function applyToQuery(array $query, array $options): array {
		// No additional select fields needed. Metadata is loaded in processResult().
		return $query;
	}

	public function processResult(array $rows, array $options): array {
		if (empty($rows)) {
			return $rows;
		}

		$ids = [];
		foreach ($rows as $row) {
			if (isset($row['id'])) {
				$ids[] = $row['id'];
			}
		}
		$ids = array_values(array_unique($ids));
		if (empty($ids)) {
			return $rows;
		}

		$metaQuery = [
			'type' => 'select',
			'fields' => [
				[
					'element' => [
						'type' => 'fld',
						'table' => 'base3system_sysmetadata',
						'field' => 'entry_id'
					],
					'alias' => 'entry_id'
				],
				[
					'element' => [
						'type' => 'fld',
						'table' => 'base3system_sysmetadata',
						'field' => 'name'
					],
					'alias' => 'name'
				],
				[
					'element' => [
						'type' => 'fld',
						'table' => 'base3system_sysmetadata',
						'field' => 'data'
					],
					'alias' => 'data'
				]
			],
			'table' => 'base3system_sysmetadata',
			'where' => [
				'type' => 'op',
				'operator' => 'IN',
				'params' => [
					[
						'type' => 'fld',
						'table' => 'base3system_sysmetadata',
						'field' => 'entry_id'
					],
					$ids
				]
			]
		];

		if (isset($options['readmetadatakeys'])) {
			$metaQuery['where'] = Q::combine(
				'AND',
				[
					$metaQuery['where'],
					Q::textIn(
						Q::field(
							'base3system_sysmetadata',
							'name'
						),
						$options['readmetadatakeys']
					)
				]
			);
		}
		$metaResult = $this->dataqueryservice->executeQuery($metaQuery);
		$metaRows = $metaResult->rows ?? [];
		if (empty($metaRows)) {
			foreach ($rows as &$row) {
				$row['metadata'] = $row['metadata'] ?? [];
			}
			unset($row);
			return $rows;
		}

		$metaByEntry = [];
		foreach ($metaRows as $m) {
			$entryId = $m['entry_id'] ?? null;
			$name = $m['name'] ?? null;
			if (!$entryId || !$name) continue;

			$raw = (string)($m['data'] ?? '');
			$decoded = $this->types->isRegistered($name)
				? $this->types->decode($name, $raw)
				: $this->decodeMetadataValue($raw, !empty($options['readmetadataobjects']));

			$metaByEntry[$entryId][$name] = $decoded;
		}

		foreach ($rows as &$row) {
			$id = $row['id'] ?? null;
			$row['metadata'] = $metaByEntry[$id] ?? [];
		}
		unset($row);

		return $rows;
	}

	private function decodeMetadataValue(string $raw, bool $objects = false): mixed {
		$raw = trim($raw);
		if ($raw === '') {
			return null;
		}

		$decoded = json_decode($raw, !$objects);
		if (json_last_error() === JSON_ERROR_NONE) {
			return $decoded;
		}

		return $raw;
	}

	public function getPriority(): int {
		return 995;
	}
}
