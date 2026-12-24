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
use Base3\Memora\Query\EntryQueryExpression as Q;

class FilterByAllocExtension implements IMemoraQueryExtension, ISortable {

	public function isApplicable(array $options): bool {
		return !empty($options['alloc']) || !empty($options['inalloc']) || !empty($options['excludealloc']);
	}

	public function applyToQuery(array $query, array $options): array {
		$table = 'base3system_sysallocview';
		foreach ((array)($options['alloc'] ?? []) as $id) {
			$query['where'][] = Q::entryIn(
				$table,
				'entry_id',
				Q::op(
					'=',
					Q::field(
						$table,
						'peer_id'
					),
					(int)$id
				)
			);
		}
		foreach (['inalloc' => false, 'excludealloc' => true] as $key => $negate) {
			$ids = array_values(array_map('intval', (array)($options[$key] ?? [])));
			if ($ids !== []) $query['where'][] = Q::entryIn(
				$table,
				'entry_id',
				Q::op(
					'IN',
					Q::field(
						$table,
						'peer_id'
					),
					...$ids
				),
				$negate
			);
		}
		return $query;
	}

	public function processResult(array $rows, array $options): array { return $rows; }
	public function getPriority(): int { return 120; }
}
