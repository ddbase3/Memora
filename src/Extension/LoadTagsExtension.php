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
use Base3\Memora\Query\EntryQueryExpression as Q;

class LoadTagsExtension implements IMemoraQueryExtension, ISortable {

	public function __construct(private readonly IMemoraQueryService $dataqueryservice) {}

	public function isApplicable(array $options): bool { return !empty($options['loadtags']); }
	public function applyToQuery(array $query, array $options): array { return $query; }

	public function processResult(array $rows, array $options): array {
		$tags = [];
		$table = 'base3system_systag';
		foreach (array_chunk(
			array_values(
				array_unique(
					array_map(
						'intval',
						array_column(
							$rows,
							'id'
						)
					)
				)
			),
			500
		) as $ids) {
			foreach ($this->dataqueryservice->executeQuery(
				[
					'type' => 'select',
					'table' => $table,
					'fields' => [
						[
							'element' => Q::field(
								$table,
								'entry_id'
							),
							'alias' => 'entry_id'
						],
						[
							'element' => Q::field(
								$table,
								'tag'
							),
							'alias' => 'tag'
						]
					],
					'where' => Q::op('IN', Q::field($table, 'entry_id'), ...$ids)
				]
			)->rows as $tag) $tags[(int)$tag['entry_id']][] = (string)$tag['tag'];
		}
		foreach ($rows as &$row) {
			$row['tags'] = $this->normalizeTags($tags[(int)$row['id']] ?? []);
			sort($row['tags'], SORT_STRING);
		}
		unset($row);
		return $rows;
	}

	protected function normalizeTags(mixed $value): array {
		if ($value === null || $value === '') return [];
		$tags = is_array($value) ? $value : explode(',', (string)$value);
		return array_values(
			array_unique(
				array_filter(
					array_map(
						'trim',
						$tags
					),
					static fn(string $tag): bool => $tag !== ''
				)
			)
		);
	}

	public function getPriority(): int { return 850; }
}
