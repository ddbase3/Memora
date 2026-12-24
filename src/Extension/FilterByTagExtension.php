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

class FilterByTagExtension implements IMemoraQueryExtension, ISortable {

	public function isApplicable(array $options): bool {
		return !empty($options['tag']) || !empty($options['intag']) || !empty($options['excludetag']);
	}

	public function applyToQuery(array $query, array $options): array {
		$table = 'base3system_systag';
		foreach ((array)($options['tag'] ?? []) as $tag) $query['where'][] = Q::tag((string)$tag);
		foreach (['intag' => false, 'excludetag' => true] as $key => $negate) {
			$tags = array_map('strval', array_values((array)($options[$key] ?? [])));
			if ($tags !== []) $query['where'][] = Q::entryIn(
				$table,
				'entry_id',
				Q::textIn(
					Q::field(
						$table,
						'tag'
					),
					$tags
				),
				$negate
			);
		}
		return $query;
	}

	public function processResult(array $rows, array $options): array { return $rows; }
	public function getPriority(): int { return 130; }
}
