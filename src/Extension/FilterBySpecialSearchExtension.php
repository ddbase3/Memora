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
use Base3\CoreFoundation\Usermanager\Api\IUsermanager;
use Base3\Memora\Api\IMemoraQueryExtension;
use Base3\Memora\Dto\VerifiedResourceQuery;
use Base3\Memora\Search\SearchIndexWords;
use Base3\Memora\Search\SearchQueryLanguage;
use Base3\Memora\Query\EntryQueryExpression as Q;

/**
 * Extends the existing entry query, before ordering/limit and without replacing its ACL.
 */
final class FilterBySpecialSearchExtension implements IMemoraQueryExtension, ISortable {

	public function __construct(
		private readonly IUsermanager $usermanager,
		private readonly AccessExtension $access
	) {}

	public function isApplicable(array $options): bool {
		return array_key_exists('specialsearch', $options);
	}

	public function applyToQuery(array $query, array $options): array {
		if (!is_string($options['specialsearch'])) throw new \InvalidArgumentException('specialsearch.type');
		$terms = SearchIndexWords::terms($options['specialsearch']);
		$id = $this->field('base3system_sysentry', 'id');
		// The legacy Suggest path never returned the reserved root entry (ID 1).
		$query['where'][] = $this->op('>', $id, 1);
		if (!$terms) {
			$query['where'][] = $this->op('=', $id, -1);
			return $query;
		}
		$userId = (int)($this->usermanager->getUser()?->id ?? 0);
		$mode = $options['specialsearchmode'] ?? 'auto';
		if (!in_array(
			$mode,
			[
				'auto',
				'phonetic'
			],
			true
		)) throw new \InvalidArgumentException('specialsearch.mode');
		foreach ($terms as $term) {
			$matches = $mode === 'phonetic' ? [] : [
				$this->inQuery(
					$id,
					'base3system_systag',
					'entry_id',
					$this->contains(
						'base3system_systag',
						'tag',
						$term
					)
				),
				$this->inQuery(
					$this->field(
						'base3system_sysentry',
						'type_id'
					),
					'base3system_systypedesc',
					'type_id',
					$this->op(
						'AND',
						SearchQueryLanguage::condition('base3system_systypedesc', $userId),
						$this->contains('base3system_systypedesc', 'name', $term)
					)
				),
				$this->linkedTagMatch($term, $options),
				$this->inQuery(
					$id,
					'base3system_systag',
					'entry_id',
					Q::op(
						'IN',
						Q::field(
							'base3system_systag',
							'tag'
						),
						Q::subquery(
							'base3system_systagdesc',
							'tag',
							Q::contains(
								Q::field(
									'base3system_systagdesc',
									'description'
								),
								$term
							)
						)
					)
				)
			];
			$code = SearchIndexWords::queryCode($term);
			if ($code !== '') {
				$matches[] = $this->inQuery(
					$id,
					'base3system_syssearch',
					'entry_id',
					$this->op(
						'AND',
						SearchQueryLanguage::condition('base3system_syssearch', $userId),
						$this->op(
							'LIKE',
							$this->field(
								'base3system_syssearch',
								'word'
							),
							'%' . $code
						)
					)
				);
			}
			$query['where'][] = Q::combine('OR', $matches);
		}
		return $query;
	}

	public function processResult(array $rows, array $options): array {
		return $rows;
	}

	public function getPriority(): int {
		return 700;
	}

	private function linkedTagMatch(string $term, array $options): array {
		$tagQuery = [
			'type' => 'select',
			'table' => 'base3system_sysentry',
			'fields' => [['element' => $this->field('base3system_sysentry', 'id')]],
			'where' => [
				$this->op('=', $this->field('base3system_systype', 'alias', 'required'), 'tag'),
				$this->contains('base3system_entrytag', 'tag', $term)
			]
		];
		// A linked tag must itself be visible under the existing authority. A verified technical
		// resource policy applies to the tag as well, not only the result entry.
		$marker = $options['__memora_verified_resource_query'] ?? null;
		if ($marker instanceof VerifiedResourceQuery && is_array($options['filter'] ?? null) && $marker->matches($options['filter'])) {
			$tagQuery['where'][] = $options['filter'];
		} elseif ($this->access->isApplicable([])) {
			$tagQuery = $this->access->applyToQuery($tagQuery, []);
		}
		$tagQuery['where'] = $this->op('AND', ...$tagQuery['where']);
		$peers = $this->op(
			'IN',
			$this->field(
				'base3system_sysallocview',
				'peer_id'
			),
			[
				'type' => 'subquery',
				'query' => $tagQuery
			]
		);
		return $this->inQuery(
			$this->field(
				'base3system_sysentry',
				'id'
			),
			'base3system_sysallocview',
			'entry_id',
			$peers
		);
	}

	private function field(string $table, string $field, ?string $variant = null): array {
		$result = ['type' => 'fld', 'table' => $table, 'field' => $field];
		if ($variant !== null) $result['variant'] = $variant;
		return $result;
	}

	private function op(string $operator, mixed ...$params): array {
		return ['type' => 'op', 'operator' => $operator, 'params' => $params];
	}

	private function inQuery(array $field, string $table, string $selected, array $where): array {
		return $this->op(
			'IN',
			$field,
			[
				'type' => 'subquery',
				'query' => [
					'type' => 'select',
					'table' => $table,
					'fields' => [['element' => $this->field($table, $selected)]],
					'where' => $where
				]
			]
		);
	}

	private function contains(string $table, string $field, string $term): array {
		// Numeric CHAR arguments keep user input out of SQL syntax. Cast both
		// operands to the same character set and its default collation; otherwise
		// LOCATE can reject an implicit column collation different from the literal.
		$literal = $this->asUtf8Text(
			[
				'type' => 'fn',
				'function' => 'CHAR',
				'params' => array_values(unpack('C*', $term))
			]
		);
		return $this->op(
			'>',
			[
				'type' => 'fn',
				'function' => 'LOCATE',
				'params' => [
					$literal,
					$this->asUtf8Text($this->field($table, $field, 'required'))
				]
			],
			0
		);
	}

	private function asUtf8Text(array $element): array {
		return ['type' => 'fn', 'function' => 'CAST', 'params' => [$element, 'CHAR CHARACTER SET utf8mb4']];
	}
}
