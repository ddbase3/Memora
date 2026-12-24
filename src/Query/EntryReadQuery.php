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

namespace Base3\Memora\Query;

use Base3\Memora\Query\EntryQueryExpression as Q;
use Base3\Memora\Search\SearchIndexWords;

/**
 * Maps the bounded domain criteria onto the existing Memora query extensions and DataHawk expressions.
 */
final class EntryReadQuery {

	public const OPERATORS = [
		'eq',
		'ne',
		'gt',
		'gte',
		'lt',
		'lte',
		'in',
		'contains',
		'prefix',
		'keyword',
		'phrase',
		'exists'
	];
	public const SEARCH_MODES = ['auto', 'phonetic', 'keyword', 'contains', 'exact', 'phrase', 'prefix'];
	public const BASE_FIELDS = [
		'entry_id' => 'integer',
		'entry_uuid' => 'uuid',
		'name' => 'string',
		'type' => 'string',
		'archive' => 'boolean',
		'dellock' => 'boolean',
		'created' => 'datetime',
		'changed' => 'datetime'
	];
	public const MAX_DEPTH = 3;
	private int $nodes = 0;

	public function __construct(private readonly EntryReadFields $fields) {}

	/**
	 * @param callable(array,int):array $visibleIds Builds a SELECT of authorized native entry IDs using the same extensions.
	 */
	public function options(array $criteria, callable $visibleIds, int $depth = 0): array {
		if ($depth > self::MAX_DEPTH || ++$this->nodes > 100) throw new \InvalidArgumentException('Query complexity limit exceeded.');
		$this->keys(
			$criteria,
			[
				'entry_ids',
				'entry_uuids',
				'types',
				'modules',
				'system_tags_all',
				'system_tags_any',
				'system_tags_none',
				'archive',
				'search',
				'where',
				'related'
			]
		);
		$options = ['ignoreprofile' => true, 'archive' => $criteria['archive'] ?? 'all'];
		if (!in_array(
			$options['archive'],
			[
				'none',
				'all',
				'archived'
			],
			true
		)) throw new \InvalidArgumentException('Invalid archive selection.');
		$conditions = [Q::op('>', Q::field(Q::ENTRY, 'type_id'), 1)];
		foreach ([
			'entry_ids' => 'entry',
			'types' => 'type',
			'modules' => 'module',
			'system_tags_all' => 'tag',
			'system_tags_any' => 'intag',
			'system_tags_none' => 'excludetag'
		] as $key => $option) {
			if (!array_key_exists($key, $criteria)) continue;
			$list = $this->list($criteria[$key], $key, $key === 'entry_ids' ? 'integer' : 'string');
			if (!$list) $conditions[] = Q::op(
				'=',
				1,
				0
			); // Explicit empty selection never broadens a query.
			else $options[$option] = $list;
		}
		if (array_key_exists('entry_uuids', $criteria)) {
			$uuids = $this->list($criteria['entry_uuids'], 'entry_uuids', 'string');
			$values = array_map(
				fn(string $uuid): array => Q::fn(
					'UNHEX',
					Q::text($this->uuid($uuid))
				),
				$uuids
			);
			$conditions[] = $values ? Q::op(
				'IN',
				Q::field(
					Q::ENTRY,
					'uuid'
				),
				...$values
			) : Q::op(
				'=',
				1,
				0
			);
		}
		$types = $options['type'] ?? [];
		if (isset($criteria['search'])) {
			$search = $criteria['search'];
			if (!is_array($search)) throw new \InvalidArgumentException('Invalid search.');
			$this->keys($search, ['query', 'mode', 'required_terms', 'excluded_terms', 'any_terms']);
			$mode = $search['mode'] ?? 'auto';
			if (!in_array(
				$mode,
				self::SEARCH_MODES,
				true
			)) throw new \InvalidArgumentException('Invalid search mode.');
			if (isset($search['query'])) {
				$text = $this->string($search['query']);
				if (in_array($mode, ['auto', 'phonetic'], true)) {
					$options['specialsearch'] = $text;
					$options['specialsearchmode'] = $mode;
				} else {
					$conditions[] = $this->textSearch($text, $mode, $types);
				}
			}
			foreach (['required_terms', 'any_terms', 'excluded_terms'] as $key) {
				if (!isset($search[$key])) continue;
				$terms = $this->list($search[$key], $key, 'string', 16);
				$matches = array_map(
					fn(string $term): array => $this->textSearch(
						$term,
						'keyword',
						$types
					),
					$terms
				);
				if ($key === 'excluded_terms') foreach ($matches as $match) $conditions[] = $this->not($match);
				elseif ($matches) $conditions[] = Q::combine(
					$key === 'any_terms' ? 'OR' : 'AND',
					$matches
				);
			}
		}
		if (isset($criteria['where'])) $conditions[] = $this->condition($criteria['where'], $types, 0);
		if (isset($criteria['related'])) {
			if (!is_array($criteria['related']) || !array_is_list($criteria['related']) || count($criteria['related']) > 8) throw new \InvalidArgumentException('Invalid related criteria.');
			foreach ($criteria['related'] as $relation) {
				if (!is_array($relation)) throw new \InvalidArgumentException('Invalid relation.');
				$this->keys($relation, ['operator', 'query']);
				$operator = $relation['operator'] ?? 'exists';
				if (!in_array(
					$operator,
					[
						'exists',
						'not_exists'
					],
					true
				) || !is_array($relation['query'] ?? null)) throw new \InvalidArgumentException('Invalid relation operator/query.');
				$peer = $visibleIds($relation['query'], $depth + 1);
				$table = 'base3system_sysallocview';
				$conditions[] = Q::entryIn(
					$table,
					'entry_id',
					Q::op(
						'IN',
						Q::field(
							$table,
							'peer_id'
						),
						[
							'type' => 'subquery',
							'query' => $peer
						]
					),
					$operator === 'not_exists'
				);
			}
		}
		$options['filter'] = Q::combine('AND', $conditions);
		return $options;
	}

	/**
	 * Returns an expression suitable for SELECT/order/group, with a known scalar type.
	 */
	public function field(string $name, array $types): array {
		if (isset(self::BASE_FIELDS[$name])) {
			$type = self::BASE_FIELDS[$name];
			$expression = match ($name) {
				'entry_id' => Q::field(Q::ENTRY, 'id'),
				'entry_uuid' => Q::fn('HEX', Q::field(Q::ENTRY, 'uuid')),
				'type' => Q::field('base3system_systype', 'alias'),
				'name' => [
					'type' => 'fld',
					'field' => 'name'
				], // Alias of the existing localized name projection.
				default => Q::field(Q::ENTRY, $name)
			};
			return [$expression, $type];
		}
		if (str_starts_with($name, 'data.')) {
			if (count($types) !== 1) throw new \InvalidArgumentException('Typed field order/aggregation requires exactly one type.');
			$field = substr($name, 5);
			$definition = $this->fields->definition($types[0]);
			$meta = $definition['fields'][$field] ?? null;
			if (!$meta) throw new \InvalidArgumentException('Unknown or unavailable typed field: ' . $field);
			return [
				Q::field(
					$definition['table'],
					$field
				) + ['variant' => 'optional'],
				strtolower($meta->type)
			];
		}
		throw new \InvalidArgumentException('Unsupported field: ' . $name);
	}

	private function condition(mixed $node, array $types, int $depth): array {
		if (!is_array($node) || $depth > 4 || ++$this->nodes > 100) throw new \InvalidArgumentException('Invalid or excessively nested where condition.');
		foreach (['and', 'or', 'not'] as $logical) {
			if (!array_key_exists($logical, $node)) continue;
			$this->keys($node, [$logical]);
			if ($logical === 'not') return $this->not(
				$this->condition(
					$node[$logical],
					$types,
					$depth + 1
				)
			);
			if (!is_array($node[$logical]) || !array_is_list($node[$logical]) || count($node[$logical]) < 1 || count($node[$logical]) > 12) throw new \InvalidArgumentException('Invalid logical operands.');
			return Q::combine(
				strtoupper($logical),
				array_map(
					fn($child): array => $this->condition(
						$child,
						$types,
						$depth + 1
					),
					$node[$logical]
				)
			);
		}
		$this->keys($node, ['field', 'type', 'operator', 'value', 'path']);
		$field = $this->string($node['field'] ?? null);
		$operator = $node['operator'] ?? '';
		if (!in_array(
			$operator,
			self::OPERATORS,
			true
		)) throw new \InvalidArgumentException('Invalid field operator.');
		if ($operator !== 'exists' && !array_key_exists(
			'value',
			$node
		)) throw new \InvalidArgumentException('Field comparison requires value.');
		$value = $node['value'] ?? null;
		if (isset($node['path']) && !str_starts_with(
			$field,
			'metadata.'
		)) throw new \InvalidArgumentException('Path is only supported for metadata.');
		if (isset($node['type']) && !str_starts_with(
			$field,
			'data.'
		)) throw new \InvalidArgumentException('Type is only supported for typed data fields.');
		if (str_starts_with($field, 'metadata.')) {
			$key = substr($field, 9);
			if ($key === '' || !EntryReadFields::allowedMetadataKey($key)) throw new \InvalidArgumentException('Unavailable metadata key.');
			$table = 'base3system_sysmetadata';
			$raw = Q::field($table, 'data');
			if ($operator === 'in') {
				if (!is_array($value) || !array_is_list($value) || !$value || count($value) > 100) throw new \InvalidArgumentException('Invalid metadata IN values.');
				return Q::combine(
					'OR',
					array_map(
						fn($v): array => $this->condition(
							array_replace(
								$node,
								[
									'operator' => 'eq',
									'value' => $v
								]
							),
							$types,
							$depth + 1
						),
						$value
					)
				);
			}
			if (is_array($value)) throw new \InvalidArgumentException('Metadata comparison requires a scalar value.');
			$path = '$';
			if (isset($node['path'])) {
				foreach ($this->list($node['path'], 'path', 'string', 8) as $segment) {
					if (!preg_match(
						'/^[a-zA-Z_][a-zA-Z0-9_]*$/D',
						$segment
					) || !EntryReadFields::allowedMetadataKey($segment)) throw new \InvalidArgumentException('Invalid or unavailable metadata path.');
					$path .= '.' . $segment;
				}
			}
			// Only valid JSON participates in JSON-path comparisons; no implicit comparison of malformed data.
			$expression = Q::fn(
				'JSON_EXTRACT',
				Q::fn(
					'IF',
					Q::fn(
						'JSON_VALID',
						$raw
					),
					$raw,
					Q::text('null')
				),
				Q::text($path)
			);
			if ($operator === 'exists') $comparison = $path === '$' ? Q::op(
				'=',
				1,
				1
			) : Q::op(
				'IS NOT NULL',
				$expression
			);
			else {
				$scalar = Q::fn('JSON_UNQUOTE', $expression);
				if (is_int($value) || is_float($value)) {
					$comparison = Q::combine(
						'AND',
						[
							Q::op(
								'IN',
								Q::fn(
									'JSON_TYPE',
									$expression
								),
								'INTEGER',
								'DOUBLE',
								'DECIMAL'
							),
							$this->compare(
								Q::fn(
									'CAST',
									$scalar,
									'DECIMAL(30,10)'
								),
								$operator,
								$value,
								'number'
							)
						]
					);
				} elseif (is_bool($value)) {
					$comparison = Q::combine(
						'AND',
						[
							Q::op(
								'=',
								Q::fn(
									'JSON_TYPE',
									$expression
								),
								'BOOLEAN'
							),
							$this->compare(
								$scalar,
								$operator,
								$value ? 'true' : 'false',
								'string'
							)
						]
					);
				} elseif ($value === null && $operator === 'eq') $comparison = Q::op(
					'=',
					Q::fn(
						'JSON_TYPE',
						$expression
					),
					'NULL'
				);
				else $comparison = Q::combine(
					'AND',
					[
						Q::op(
							'=',
							Q::fn(
								'JSON_TYPE',
								$expression
							),
							'STRING'
						),
						$this->compare(
							$scalar,
							$operator,
							$value,
							'string'
						)
					]
				);
			}
			return Q::entryIn(
				$table,
				'entry_id',
				Q::combine(
					'AND',
					[
						Q::textEquals(
							Q::field(
								$table,
								'name'
							),
							$key
						),
						$comparison
					]
				)
			);
		}
		if (str_starts_with($field, 'data.')) {
			$type = $node['type'] ?? (count($types) === 1 ? $types[0] : null);
			if (!is_string($type)) throw new \InvalidArgumentException('Specify type for a typed field.');
			$definition = $this->fields->definition($type);
			$name = substr($field, 5);
			$meta = $definition['fields'][$name] ?? null;
			if (!$meta) throw new \InvalidArgumentException('Unknown or unavailable typed field: ' . $name);
			$comparison = $this->compare(
				Q::field(
					$definition['table'],
					$name
				),
				$operator,
				$value,
				strtolower($meta->type)
			);
			return Q::combine(
				'AND',
				[
					Q::op(
						'=',
						Q::field(
							Q::ENTRY,
							'type_id'
						),
						$definition['id']
					),
					Q::entryIn(
						$definition['table'],
						$definition['primary'],
						$comparison
					)
				]
			);
		}
		if ($field === 'name') return Q::entryIn(
			'base3system_sysname',
			'entry_id',
			$this->compare(
				Q::field(
					'base3system_sysname',
					'name'
				),
				$operator,
				$value,
				'string'
			)
		);
		if ($field === 'type') return Q::op(
			'IN',
			Q::field(
				Q::ENTRY,
				'type_id'
			),
			Q::subquery(
				'base3system_systype',
				'id',
				$this->compare(
					Q::field(
						'base3system_systype',
						'alias'
					),
					$operator,
					$value,
					'string'
				)
			)
		);
		[$expression, $type] = $this->field($field, $types);
		return $this->compare($expression, $operator, $value, $type);
	}

	private function compare(array $expression, string $operator, mixed $value, string $type): array {
		if ($operator === 'exists') return Q::op('IS NOT NULL', $expression);
		if (in_array(
			$operator,
			[
				'gt',
				'gte',
				'lt',
				'lte'
			],
			true
		) && !in_array(
			$type,
			[
				...EntryReadFields::NUMERIC_TYPES,
				...EntryReadFields::DATE_TYPES
			],
			true
		)) throw new \InvalidArgumentException('Range comparison requires a number or date.');
		if (in_array($type, EntryReadFields::TEXT_TYPES, true)) $expression = Q::utf8($expression);
		if ($operator === 'in') {
			if (!is_array($value) || !array_is_list($value) || !$value || count($value) > 100) throw new \InvalidArgumentException('Invalid IN values.');
			return Q::op('IN', $expression, ...array_map(fn($v) => $this->literal($v, $type), $value));
		}
		if ($value === null && in_array(
			$operator,
			[
				'eq',
				'ne'
			],
			true
		)) return Q::op(
			$operator === 'eq' ? 'IS NULL' : 'IS NOT NULL',
			$expression
		);
		if (in_array($operator, ['contains', 'prefix', 'keyword', 'phrase'], true)) {
			if (!in_array(
				$type,
				EntryReadFields::TEXT_TYPES,
				true
			)) throw new \InvalidArgumentException('Text operator requires text field.');
			return $this->textMatch($expression, $operator, $this->string($value));
		}
		return Q::op(
			[
				'eq' => '=',
				'ne' => '!=',
				'gt' => '>',
				'gte' => '>=',
				'lt' => '<',
				'lte' => '<='
			][$operator],
			$expression,
			$this->literal(
				$value,
				$type
			)
		);
	}

	private function literal(mixed $value, string $type): mixed {
		if (in_array($type, EntryReadFields::NUMERIC_TYPES, true)) {
			if ((!is_int($value) && !is_float($value)) || !is_finite((float)$value) || (in_array(
				$type,
				[
					'integer',
					'int'
				],
				true
			) && !is_int($value))) throw new \InvalidArgumentException('Numeric field requires a number of the declared type.');
			return $value;
		}
		if (in_array($type, ['boolean', 'bool'], true)) {
			if (!is_bool($value)) throw new \InvalidArgumentException('Boolean field requires true or false.');
			return (int)$value;
		}
		if ($type === 'uuid') return Q::text($this->uuid($this->string($value)));
		if (in_array($type, EntryReadFields::DATE_TYPES, true)) {
			$text = $this->string($value);
			if (!preg_match(
				'/^(?:\d{4}-\d{2}-\d{2})(?: \d{2}:\d{2}:\d{2})?$/D',
				$text
			) && !($type === 'time' && preg_match(
				'/^\d{2}:\d{2}:\d{2}$/D',
				$text
			))) throw new \InvalidArgumentException('Use native date/time format YYYY-MM-DD or YYYY-MM-DD HH:MM:SS.');
			return Q::text($text);
		}
		if (!in_array(
			$type,
			EntryReadFields::TEXT_TYPES,
			true
		)) throw new \InvalidArgumentException('Unsupported scalar field type.');
		if (!is_string($value) || strlen($value) > 512 || !preg_match(
			'//u',
			$value
		)) throw new \InvalidArgumentException('Invalid text value.');
		return Q::text($value);
	}

	private function textSearch(string $text, string $mode, array $types): array {
		if ($mode === 'keyword') {
			$terms = SearchIndexWords::terms($text);
			if (!$terms) throw new \InvalidArgumentException('Empty keyword search.');
			return Q::combine(
				'AND',
				array_map(
					fn(string $term): array => $this->textSearch(
						$term,
						'word',
						$types
					),
					$terms
				)
			);
		}
		$matches = [
			Q::entryIn(
				'base3system_sysname',
				'entry_id',
				$this->textMatch(
					Q::field(
						'base3system_sysname',
						'name'
					),
					$mode,
					$text
				)
			)
		];
		$types = $types ?: $this->fields->types();
		if (count($types) > 50) throw new \InvalidArgumentException('Narrow text search to fewer types.');
		foreach ($types as $type) {
			$definition = $this->fields->definition($type);
			$conditions = [];
			foreach ($definition['fields'] as $name => $meta) if (in_array(
				strtolower($meta->type),
				EntryReadFields::TEXT_TYPES,
				true
			)) $conditions[] = $this->textMatch(
				Q::field(
					$definition['table'],
					$name
				),
				$mode,
				$text
			);
			if ($conditions) $matches[] = Q::combine(
				'AND',
				[
					Q::op(
						'=',
						Q::field(
							Q::ENTRY,
							'type_id'
						),
						$definition['id']
					),
					Q::entryIn(
						$definition['table'],
						$definition['primary'],
						Q::combine(
							'OR',
							$conditions
						)
					)
				]
			);
		}
		return Q::combine('OR', $matches);
	}

	private function textMatch(array $expression, string $mode, string $text): array {
		return match ($mode) {
			'exact' => Q::op('=', Q::utf8($expression), Q::text($text)),
			'prefix' => Q::op('=', Q::fn('LOCATE', Q::text($text), Q::utf8($expression)), 1),
			'keyword', 'word', 'phrase' => Q::op(
				'REGEXP',
				Q::fn(
					'LOWER',
					Q::utf8($expression)
				),
				Q::fn(
					'LOWER',
					Q::text($this->wordPattern($text))
				)
			),
			default => Q::contains($expression, $text)
		};
	}

	private function wordPattern(string $text): string {
		$words = preg_split('/[^\p{L}\p{N}_]+/u', $text, -1, PREG_SPLIT_NO_EMPTY);
		if (!$words) throw new \InvalidArgumentException('Text query must contain words.');
		return '(^|[^[:alnum:]_])' . implode('[^[:alnum:]_]+', $words) . '($|[^[:alnum:]_])';
	}

	private function not(array $condition): array { return Q::op('=', Q::fn('COALESCE', $condition, 0), 0); }
	private function keys(array $value, array $keys): void {
		if (array_diff(
			array_keys($value),
			$keys
		)) throw new \InvalidArgumentException('Unsupported query property.');
	}
	private function string(mixed $value): string {
		if (!is_string($value) || trim($value) === '' || strlen($value) > 512 || !preg_match(
			'//u',
			$value
		)) throw new \InvalidArgumentException('Expected non-empty UTF-8 string (max 512 bytes).');
		return $value;
	}
	private function uuid(string $value): string {
		if (!preg_match(
			'/^[0-9a-f]{32}$/iD',
			$value
		)) throw new \InvalidArgumentException('Use a native 32-character hexadecimal entry UUID.');
		return strtoupper($value);
	}
	private function list(mixed $value, string $key, string $type, int $max = 100): array {
		if (!is_array($value) || !array_is_list($value) || count($value) > $max) throw new \InvalidArgumentException('Invalid list: ' . $key);
		foreach ($value as $item) {
			if ($type === 'string') $this->string($item);
			elseif (!is_int($item) || $item <= 0) throw new \InvalidArgumentException('Invalid native ID: ' . $key);
		}
		return array_values(array_unique($value));
	}
}
