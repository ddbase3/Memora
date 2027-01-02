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

namespace Base3\Memora\Service;

use Base3\CoreFoundation\Api\IClassMap;
use Base3\CoreFoundation\Event\Api\IEventManager;
use Base3\Memora\Event\MemoraEntryChangedEvent;
use Base3\Memora\Api\IMemoraCreateExtension;
use Base3\Memora\Api\IMemoraQueryExtension;
use Base3\Memora\Api\IMemoraQueryService;
use Base3\Memora\Api\IMemoraInventoryReader;
use Base3\Memora\Api\IMemoraEntryReadService;
use Base3\Memora\Api\IMemoraEntryWriteService;
use Base3\Memora\Query\EntryReadFields;
use Base3\Memora\Query\EntryReadQuery;
use Base3\Memora\Query\EntryQueryExpression as Q;
use Base3\Memora\Api\IMemoraStructureService;
use Base3\Memora\Extension\AccessExtension;
use Base3\Memora\Extension\LoadAccessExtension;
use Base3\Memora\Api\IMemoraUpdateExtension;
use Base3\ResourceFoundation\Api\IEntityDataService;
use Base3\ResourceFoundation\Api\IEntityProfileService;
use Base3\ResourceFoundation\Exception\AccessDeniedException;
use Base3\ResourceFoundation\Exception\QueryValidationException;

class MemoraEntityDataService implements IMemoraEntryWriteService, IMemoraInventoryReader, IMemoraEntryReadService {

	public function __construct(
		private readonly IMemoraQueryService $dataqueryservice,
		private readonly IClassMap $classmap,
		private readonly IEntityProfileService $profiles,
		private readonly IEventManager $events,
		private readonly IMemoraStructureService $structure
	) {}

	public function getEntries(array $options = []): array {
		return $this->readEntries($this->applyProfileOptions($options), $this->getQueryExtensions());
	}

	public function getEntriesPage(array $options = []): array {
		$limit = $options['limitcount'] ?? 50;
		$offset = $options['limitoffset'] ?? 0;
		if (!is_int($limit) || !is_int($offset)) throw new \InvalidArgumentException('Invalid page size or offset.');
		$this->validatePage($limit, $offset);
		$options['limitcount'] = $limit;
		$options['limitoffset'] = $offset;
		// Page and count use the same applied profile and native query selection.
		return $this->dataqueryservice->runInTransaction(function() use ($options): array {
			$options = $this->applyProfileOptions($options);
			$extensions = $this->getReadQueryExtensions();
			$query = $this->buildEntryQuery($options, $extensions);
			$idField = Q::field(Q::ENTRY, 'id');
			if (!in_array($idField, array_column($query['order_by'] ?? [], 'element'), true)) {
				$query['order_by'][] = ['element' => $idField, 'direction' => 'ASC'];
			}
			$total = $this->countEntryQuery($query);
			$items = $this->executeEntryQuery($query, $options, $extensions);
			if (count($items) !== min($options['limitcount'], max(0, $total - $options['limitoffset']))) {
				throw new \RuntimeException('Native page and total do not agree.');
			}
			return ['items' => $items, 'total' => $total];
		});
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
				'type' => 'op',
				'operator' => 'AND',
				'params' => [
					$this->inventoryContentFilter(),
					[
						'type' => 'op',
						'operator' => '>',
						'params' => [
							[
								'type' => 'fld',
								'table' => 'base3system_sysentry',
								'field' => 'id'
							],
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
		$options = [
			'entry' => $id,
			'archive' => 'all',
			'loadtype' => true,
			'filter' => $this->inventoryContentFilter()
		];
		if ($withPayload) $options += ['loaddata' => true, 'loadname' => true];
		$rows = $this->readEntries($options, $this->getInventoryExtensions());
		return $rows[0] ?? null;
	}

	public function getInventoryEntriesByIds(array $ids): array {
		if ($ids === []) return [];
		foreach ($ids as $id) {
			if (!is_int($id) || $id <= 0) throw new \InvalidArgumentException('Invalid inventory reference ID.');
		}
		return $this->readEntries(
			[
				'entry' => array_values(array_unique($ids)),
				'archive' => 'all',
				'loadtype' => true
			],
			$this->getInventoryExtensions()
		);
	}

	/**
	 * Native XRM type 1 reserves a UUID for references to nonlocal or moved entries.
	 * Such rows are not content entries (see Base3Xrm::getAllEntryIds()).
	 * Apply this before the page limit and to exact content lookups, not to relation lookups.
	 */
	private function inventoryContentFilter(): array {
		return [
			'type' => 'op',
			'operator' => '!=',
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
		return array_values(
			array_filter(
				$this->getQueryExtensions(),
				static fn($extension): bool =>
			!($extension instanceof AccessExtension) && !($extension instanceof LoadAccessExtension)
			)
		);
	}

	private function buildEntryQuery(array $options, array $extensions): array {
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

		if (isset($query['where']) && array_is_list($query['where'])) {
			$query['where'] = Q::combine('AND', $query['where']);
		}
		return $query;
	}

	private function readEntries(array $options, array $extensions): array {
		return $this->executeEntryQuery($this->buildEntryQuery($options, $extensions), $options, $extensions);
	}

	private function executeEntryQuery(array $query, array $options, array $extensions): array {
		$result = $this->dataqueryservice->executeQuery($query);
		$rows = $result->rows ?? [];

		foreach ($extensions as $ext) {
			if ($ext->isApplicable($options)) {
				$rows = $ext->processResult($rows, $options);
			}
		}

		return $rows;
	}

	/**
	 * Fail closed if a required native read extension is not available in the class map.
	 */
	private function getReadQueryExtensions(): array {
		$extensions = $this->getQueryExtensions();
		foreach ([
			'BaseFieldsExtension',
			'AccessExtension',
			'FilterByCustomSqlExtension',
			'FilterByEntryExtension',
			'FilterByAllocExtension',
			'FilterByTypeExtension',
			'FilterByModuleExtension',
			'FilterByTagExtension',
			'FilterByArchiveExtension',
			'FilterBySpecialSearchExtension',
			'LoadNameExtension',
			'LoadTypeExtension',
			'LoadAccessExtension',
			'LoadDataExtension',
			'LoadMetadataExtension',
			'LoadTagsExtension',
			'DefaultGroupingExtension',
			'OrderExtension',
			'LimitExtension'
		] as $name) {
			$class = 'Base3\\Memora\\Extension\\' . $name;
			if (!array_filter($extensions, static fn($extension): bool => $extension instanceof $class)) {
				throw new \RuntimeException('Required native read extension unavailable: ' . $name);
			}
		}
		return $extensions;
	}

	/**
	 * The same native selection extensions are used for search, counts, aggregation and every relationship hop.
	 */
	private function readableIds(EntryReadQuery $builder, array $criteria, int $depth = 0): array {
		$options = $builder->options(
			$criteria,
			fn(
				array $peer,
				int $level
			): array => $this->readableIds(
				$builder,
				$peer,
				$level
			),
			$depth
		);
		$query = $this->buildEntryQuery($options, $this->getReadQueryExtensions());
		$query['fields'] = [['element' => Q::field(Q::ENTRY, 'id')]];
		$query['distinct'] = true;
		unset($query['order_by'], $query['limit'], $query['offset'], $query['group_by']);
		return $query;
	}

	public function searchReadEntries(
		array $criteria,
		array $include,
		array $order,
		int $limit,
		int $offset,
		bool $includeCount = false,
		?array $fields = null
	): array {
		$this->validatePage($limit, $offset);
		$fieldCatalog = new EntryReadFields($this->dataqueryservice, $this->structure);
		$builder = new EntryReadQuery($fieldCatalog);
		$options = $builder->options(
			$criteria,
			fn(
				array $peer,
				int $depth
			): array => $this->readableIds(
				$builder,
				$peer,
				$depth
			)
		);
		if (!array_is_list($include) || array_diff(
			$include,
			EntryReadFields::PROJECTION_SECTIONS
		)) throw new \InvalidArgumentException('Unsupported read projection.');
		if ($fields !== null && $include !== []) throw new \InvalidArgumentException('Use fields or include, not both.');
		$projection = $fields === null ? null : $fieldCatalog->projection($fields, $options['type'] ?? []);
		if ($projection !== null) {
			$include = $projection['include'];
			if ($projection['data_by_type'] !== null) $options['readpayloadfields'] = $projection['data_by_type'];
			if ($projection['metadata_keys'] !== null) $options['readmetadatakeys'] = $projection['metadata_keys'];
		}
		$options += [
			'loadname' => $projection === null || in_array(
				'name',
				$projection['fields'],
				true
			),
			'localizedname' => true,
			'loadtype' => true,
			'readmetadataobjects' => true,
			'limitcount' => $limit + 1,
			'limitoffset' => $offset
		];
		foreach ([
			'data' => 'loaddata',
			'system_tags' => 'loadtags',
			'metadata' => 'loadmetadata',
			'access' => 'loadaccess'
		] as $name => $option) $options[$option] = in_array(
			$name,
			$include,
			true
		);
		if (!array_is_list($order) || count($order) > 3) throw new \InvalidArgumentException('Order supports up to three fields.');
		$orderExpressions = [];
		$types = $criteria['types'] ?? [];
		foreach ($order as $item) {
			if (!is_array($item) || array_diff(
				array_keys($item),
				[
					'field',
					'direction'
				]
			) || !is_string($item['field'] ?? null)) throw new \InvalidArgumentException('Invalid ordering.');
			$direction = strtoupper((string)($item['direction'] ?? 'ASC'));
			if (!in_array(
				$direction,
				[
					'ASC',
					'DESC'
				],
				true
			)) throw new \InvalidArgumentException('Invalid order direction.');
			if ($item['field'] === 'name') $options['loadname'] = true;
			[$element, $type] = $builder->field($item['field'], $types);
			if ($type === 'json') throw new \InvalidArgumentException('JSON objects are not sortable.');
			$orderExpressions[] = ['element' => $element, 'direction' => $direction];
		}
		$orderExpressions[] = ['element' => Q::field(Q::ENTRY, 'id'), 'direction' => 'ASC'];
		$options['readorder'] = $orderExpressions;
		$rows = $this->readEntries($options, $this->getReadQueryExtensions());
		$more = count($rows) > $limit;
		$items = [];
		foreach (array_slice(
			$rows,
			0,
			$limit
		) as $row) $items[] = $this->projectReadRow(
			$row,
			$fieldCatalog,
			$include,
			$projection
		);
		return [
			'items' => $items,
			'total' => $includeCount ? $this->countReadEntries($criteria) : null,
			'limit' => $limit,
			'offset' => $offset,
			'has_more' => $more,
			'next_offset' => $more ? $offset + count($items) : null
		];
	}

	public function countReadEntries(array $criteria): int {
		$builder = new EntryReadQuery(new EntryReadFields($this->dataqueryservice, $this->structure));
		return $this->countEntryQuery($this->readableIds($builder, $criteria));
	}

	/** Counts the existing native selection before projection and pagination. */
	private function countEntryQuery(array $query): int {
		unset($query['order_by'], $query['limit'], $query['offset'], $query['group_by']);
		$query['fields'] = [
			[
				'element' => Q::fn(
					'COUNT',
					Q::field(
						Q::ENTRY,
						'id'
					)
				) + ['distinct' => true],
				'alias' => 'total'
			]
		];
		unset($query['distinct']);
		$rows = $this->dataqueryservice->executeQuery($query)->rows;
		$total = $rows[0]['total'] ?? null;
		if (count($rows) !== 1 || (!is_int($total) && !is_string($total)) || !preg_match('/^(0|[1-9][0-9]*)$/D', (string)$total)
			|| (string)(int)$total !== (string)$total) throw new \RuntimeException('Count query returned no valid total.');
		return (int)$total;
	}

	public function aggregateReadEntries(
		array $criteria,
		array $groupBy,
		string $operation,
		?string $field,
		int $limit,
		int $offset
	): array {
		$this->validatePage($limit, $offset);
		if (!array_is_list($groupBy) || count($groupBy) > 2 || count(array_unique($groupBy)) !== count($groupBy)) throw new \InvalidArgumentException('Group by up to two distinct fields.');
		if (!in_array(
			$operation,
			[
				'count',
				'sum',
				'min',
				'max',
				'avg'
			],
			true
		)) throw new \InvalidArgumentException('Unsupported aggregation.');
		$builder = new EntryReadQuery(new EntryReadFields($this->dataqueryservice, $this->structure));
		$selected = ['type' => 'subquery', 'query' => $this->readableIds($builder, $criteria)];
		$types = $criteria['types'] ?? [];
		$table = Q::ENTRY;
		$id = Q::field($table, 'id');
		$groups = [];
		$groupTypes = [];
		$conditions = [];
		if (in_array('system_tag', $groupBy, true) || in_array('metadata_key', $groupBy, true)) {
			if (count($groupBy) !== 1 || $operation !== 'count') throw new \InvalidArgumentException('System tag and metadata key grouping support only count, with one group field.');
			$table = $groupBy[0] === 'system_tag' ? 'base3system_systag' : 'base3system_sysmetadata';
			$id = Q::field($table, 'entry_id');
			$groups[] = Q::field($table, $groupBy[0] === 'system_tag' ? 'tag' : 'name');
			$groupTypes[] = 'string';
			if ($groupBy[0] === 'metadata_key') $conditions[] = EntryReadFields::metadataKeyCondition($groups[0]);
		} else {
			foreach ($groupBy as $group) {
				if (!is_string($group)) throw new \InvalidArgumentException('Invalid group field.');
				if (in_array($group, ['created_month', 'changed_month'], true)) {
					$groups[] = Q::fn(
						'DATE_FORMAT',
						Q::field(
							Q::ENTRY,
							substr(
								$group,
								0,
								-6
							)
						),
						'%Y-%m'
					);
					$groupTypes[] = 'string';
					continue;
				}
				if ($group === 'name') throw new \InvalidArgumentException('Group by type or typed name, not a localized display name.');
				[$expression, $type] = $builder->field($group, $types);
				if ($type === 'json') throw new \InvalidArgumentException('JSON objects cannot be grouped.');
				$groups[] = $expression;
				$groupTypes[] = $type === 'uuid' ? 'string' : $type;
			}
		}
		$conditions[] = Q::op('IN', $id, $selected);
		$entries = Q::fn('COUNT', $id) + ['distinct' => true];
		$value = $entries;
		if ($operation !== 'count') {
			if ($field === null || in_array(
				$field,
				['entry_id'],
				true
			)) throw new \InvalidArgumentException('Select a numeric measure field.');
			[$expression, $type] = $builder->field($field, $types);
			if (!in_array(
				$type,
				EntryReadFields::NUMERIC_TYPES,
				true
			)) throw new \InvalidArgumentException('Numeric measure required.');
			$value = Q::fn(strtoupper($operation), $expression);
		}
		$query = [
			'type' => 'select',
			'table' => $table,
			'fields' => [],
			'where' => Q::combine(
				'AND',
				$conditions
			)
		];
		foreach ($groups as $index => $expression) {
			$query['fields'][] = ['element' => $expression, 'alias' => 'group_' . $index];
			$query['group_by'][] = $expression;
			$query['order_by'][] = ['element' => $expression, 'direction' => 'ASC'];
		}
		$query['fields'][] = ['element' => $entries, 'alias' => 'entry_count'];
		$query['fields'][] = ['element' => $value, 'alias' => 'value'];
		$query['limit'] = $limit + 1;
		$query['offset'] = $offset;
		$rows = $this->dataqueryservice->executeQuery($query)->rows;
		$items = [];
		foreach (array_slice($rows, 0, $limit) as $row) {
			$group = new \stdClass();
			foreach ($groupBy as $index => $name) $group->{$name} = EntryReadFields::normalize(
				$row['group_' . $index] ?? null,
				$groupTypes[$index]
			);
			$items[] = [
				'group' => $group,
				'entry_count' => (int)$row['entry_count'],
				'value' => $row['value'] === null ? null : ($operation === 'count' ? (int)$row['value'] : (float)$row['value'])
			];
		}
		$more = count($rows) > $limit;
		return [
			'items' => $items,
			'limit' => $limit,
			'offset' => $offset,
			'has_more' => $more,
			'next_offset' => $more ? $offset + count($items) : null
		];
	}

	public function getReadFields(string $type): array {
		$definition = (new EntryReadFields($this->dataqueryservice, $this->structure))->definition($type);
		if ($definition['primary'] !== 'id' || !$this->dataqueryservice->getTable($definition['table'])) throw new \InvalidArgumentException('Type has no supported native write schema.');
		$out = [];
		foreach ($definition['fields'] as $name => $meta) {
			$kind = strtolower($meta->type);
			$operators = ['exists'];
			if ($kind !== 'json') {
				$operators = ['eq', 'ne', 'in', 'exists'];
				if (in_array(
					$kind,
					[
						...EntryReadFields::NUMERIC_TYPES,
						...EntryReadFields::DATE_TYPES
					],
					true
				)) array_push(
					$operators,
					'gt',
					'gte',
					'lt',
					'lte'
				);
				if (in_array(
					$kind,
					EntryReadFields::TEXT_TYPES,
					true
				)) array_push(
					$operators,
					'contains',
					'prefix',
					'keyword',
					'phrase'
				);
			}
			$out[] = [
				'field' => 'data.' . $name,
				'type' => $kind,
				'description' => $meta->description ?? '',
				'nullable' => $meta->nullable,
				'operators' => $operators
			];
		}
		return $out;
	}

	private function validatePage(int $limit, int $offset): void {
		if ($limit < 1 || $limit > 100 || $offset < 0 || $offset > 10000000) throw new \InvalidArgumentException('Invalid page size or offset.');
	}

	private function projectReadRow(
		array $row,
		EntryReadFields $fields,
		array $include,
		?array $projection
	): array {
		$type = (string)($row['type'] ?? '');
		$uuid = strtoupper((string)($row['uuid'] ?? ''));
		if ((int)($row['id'] ?? 0) <= 0 || !preg_match(
			'/^[0-9A-F]{32}$/D',
			$uuid
		) || $type === '') throw new \RuntimeException('Native entry identity is incomplete.');
		$data = null;
		if (in_array('data', $include, true)) {
			$data = new \stdClass();
			$definition = $fields->definition($type);
			if ($projection !== null && $projection['data_keys'] !== null) {
				foreach ($projection['data_keys'] as $name) {
					$meta = $definition['fields'][$name] ?? null;
					$data->{$name} = $meta === null ? null : EntryReadFields::normalize(
						$row['data'][$name] ?? null,
						$meta->type
					);
				}
			} else {
				foreach ($definition['fields'] as $name => $meta) {
					if (array_key_exists(
						$name,
						$row['data'] ?? []
					)) $data->{$name} = EntryReadFields::normalize(
						$row['data'][$name],
						$meta->type
					);
				}
			}
		}
		$metadata = null;
		if (in_array('metadata', $include, true)) {
			$metadata = EntryReadFields::redactJson((object)($row['metadata'] ?? []));
			if ($projection !== null && $projection['metadata_keys'] !== null) {
				$selected = new \stdClass();
				foreach ($projection['metadata_keys'] as $name) $selected->{$name} = $metadata->{$name} ?? null;
				$metadata = $selected;
			}
		}
		$item = [
			'entry_id' => (int)$row['id'],
			'entry_uuid' => $uuid,
			'type' => $type,
			'name' => isset($row['name']) ? (string)$row['name'] : null,
			'archive' => (bool)$row['archive'],
			'dellock' => (bool)$row['dellock'],
			'created' => isset($row['created']) ? (string)$row['created'] : null,
			'changed' => isset($row['changed']) ? (string)$row['changed'] : null,
			'etag' => isset($row['etag']) ? strtoupper((string)$row['etag']) : null,
			'data' => $data,
			'metadata' => $metadata,
			'system_tags' => in_array(
				'system_tags',
				$include,
				true
			) ? array_values(
				array_map(
					'strval',
					$row['tags'] ?? []
				)
			) : null,
			'access' => in_array('access', $include, true) ? (string)($row['access'] ?? 'none') : null
		];
		return $projection === null ? $item : array_intersect_key($item, array_flip($projection['fields']));
	}

	public function getEntry(int|string $id, array $options = []): ?array {
		$options['entry'] = $id;
		$entries = $this->getEntries($options);
		return $entries[0] ?? null;
	}

	public function withWriteTransaction(array $entryIds, callable $operation): mixed {
		foreach ($entryIds as $id) if (!is_int($id) || $id <= 0) throw new \InvalidArgumentException('Invalid write entry identity.');
		$ids = array_values(array_unique($entryIds));
		sort($ids, SORT_NUMERIC);
		return $this->dataqueryservice->runInTransaction(
			function() use ($ids, $operation): mixed {
			$this->structure->lockDefinitionsForEntryWrite();
			if ($ids) {
				$table = 'base3system_sysentry';
				$field = Q::field($table, 'id');
				$rows = $this->dataqueryservice->executeQuery(
					[
						'type' => 'select',
						'table' => $table,
						'fields' => [
							[
								'element' => $field,
								'alias' => 'id'
							]
						],
						'where' => Q::op(
							'IN',
							$field,
							...$ids
						),
						'order_by' => [
							[
								'element' => $field,
								'direction' => 'ASC'
							]
						],
						'for_update' => true
					]
				)->rows;
				if (array_map(
					'intval',
					array_column(
						$rows,
						'id'
					)
				) !== $ids) throw new \RuntimeException('One or more write entries no longer exist.');
			}
			return $operation();
		}
		);
	}

	public function getWriteFields(string $type): array {
		$definition = (new EntryReadFields($this->dataqueryservice, $this->structure))->definition($type);
		if ($definition['primary'] !== 'id' || !$this->dataqueryservice->getTable($definition['table'])) throw new \InvalidArgumentException('Type has no supported native write schema.');
		$out = [];
		foreach ($definition['fields'] as $name => $meta) {
			if ($meta->primaryKey || in_array(
				$name,
				[
					'id',
					'uuid',
					'etag',
					'created',
					'changed'
				],
				true
			)) continue;
			if ($type === 'file' && in_array($name, ['filename', 'mime', 'size'], true)) continue;
			$out[] = [
				'field' => $name,
				'type' => strtolower($meta->type),
				'description' => $meta->description ?? '',
				'nullable' => $meta->nullable,
				'required' => !$meta->nullable
			];
		}
		return $out;
	}

	public function createEntry(array $data): int|string {
		return $this->withWriteTransaction(
			$this->writePeerIds(
				$data['entry'] ?? $data,
				['allocs']
			),
			fn() => $this->createEntryInTransaction($data)
		);
	}

	/**
	 * @return int[] Existing peer IDs addressed by the native payload.
	 */
	private function writePeerIds(array $payload, array $keys): array {
		$ids = [];
		foreach ($keys as $key) foreach (is_array($payload[$key] ?? null) ? $payload[$key] : [] as $id) {
			if ((is_int($id) || is_string($id)) && ctype_digit((string)$id) && (int)$id > 0) $ids[] = (int)$id;
		}
		return array_values(array_unique($ids));
	}

	private function createEntryInTransaction(array $data): int|string {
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

		if (empty($context['entry_id'])) throw new \RuntimeException("Create pipeline finished without an entry id.");
		if ($context['transaction_queries']) $this->dataqueryservice->executeQuery(
			[
				'type' => 'transaction',
				'queries' => $context['transaction_queries']
			]
		);
		$this->dataqueryservice->afterCommit(
			function() use ($extensions, $entry, $context): void {
			try {
				foreach ($extensions as $ext) if ($ext->isApplicable($entry)) $ext->afterCreate(
					$entry,
					$context
				);
			} catch (\Throwable $e) {
				error_log('Memora post-create observer failed: ' . $e::class);
			} finally {
				$this->publishChange(
					'created',
					(int)$context['entry_id'],
					is_array($entry['allocs'] ?? null) ? $entry['allocs'] : []
				);
			}
		}
		);
		return $context['entry_id'];
	}

	public function updateEntry(int|string $id, array $patch): int|string {
		if (!ctype_digit((string)$id) || (int)$id <= 0) throw new \InvalidArgumentException('Invalid entry id.');
		$nativePatch = $patch['patch'] ?? $patch;
		return $this->withWriteTransaction(
			array_merge(
				[(int)$id],
				$this->writePeerIds(
					$nativePatch,
					[
						'addallocs',
						'removeallocs',
						'replaceallocs'
					]
				)
			),
			function() use ($id, $patch, $nativePatch): int|string {
			if (array_key_exists('replaceallocs', $nativePatch)) {
				return $this->withWriteTransaction(
					$this->readRelationPeerIds((int)$id),
					fn() => $this->updateEntryInTransaction(
						$id,
						$patch
					)
				);
			}
			return $this->updateEntryInTransaction($id, $patch);
		}
		);
	}

	private function updateEntryInTransaction(int|string $id, array $patch): int|string {
		$patch = $patch['patch'] ?? $patch;

		if (!is_array($patch) || empty($patch)) {
			throw new \InvalidArgumentException("updateEntry expects a non-empty patch array.");
		}

		$currentEntry = $this->getEntry(
			$id,
			['loadaccess' => true] + (!empty($patch['setmetadata']) ? ['loadtype' => true, 'loadtags' => true] : [])
		);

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
		$this->dataqueryservice->executeQuery(
			[
				'type' => 'transaction',
				'queries' => $txQueries
			]
		);

		$this->dataqueryservice->afterCommit(
			function() use ($extensions, $patch, $context, $id, $affectedPeers): void {
			try {
				foreach ($extensions as $ext) if ($ext->isApplicable($patch)) $ext->afterUpdate(
					$patch,
					$context
				);
			} catch (\Throwable $e) {
				error_log('Memora post-update observer failed: ' . $e::class);
			} finally {
				$this->publishChange('updated', (int)$id, $affectedPeers);
			}
		}
		);
		return $id;
	}

	public function deleteEntry(int|string $id): bool {
		if (!ctype_digit((string)$id) || (int)$id <= 0) return false;
		try {
			return $this->withWriteTransaction(
				[(int)$id],
				function() use ($id): bool {
				$entry = $this->getEntry($id, ['loadaccess' => true]);
				if (!$entry || ($entry['access'] ?? 'none') !== 'edit' || !empty($entry['dellock'])) return false;
				$affectedPeers = $this->readRelationPeerIds((int)$id);
				return $this->withWriteTransaction(
					$affectedPeers,
					function() use ($id, $affectedPeers): bool {
					$result = $this->dataqueryservice->executeQuery(
						[
							'type' => 'delete',
							'table' => Q::ENTRY,
							'where' => Q::op(
								'=',
								Q::field(
									Q::ENTRY,
									'id'
								),
								(int)$id
							),
							'limit' => 1
						]
					);
					if (($result->affectedRows ?? 0) !== 1) return false;
					$this->dataqueryservice->afterCommit(
						fn() => $this->publishChange(
							'deleted',
							(int)$id,
							$affectedPeers
						)
					);
					return true;
				}
				);
			}
			);
		} catch (\Throwable $e) {
			return false;
		}
	}

	/**
	 * Reads all peers through the relation owner's native query, before removal.
	 */
	private function readRelationPeerIds(int $id): array {
		$rows = $this->dataqueryservice->executeQuery(MemoraRelationService::buildRelationsQuery($id))->rows;
		return array_map('intval', array_column($rows, 'peer_id'));
	}

	/**
	 * Uses the normalized pairs from UpdateAllocsUpdateExtension.
	 */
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
			$ids = array_values(
				array_unique(
					array_filter(
						array_map(
							'intval',
							$peers
						),
						static fn(int $peer): bool => $peer > 0 && $peer !== $id
					)
				)
			);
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
