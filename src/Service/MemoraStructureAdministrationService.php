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

use Base3\CoreFoundation\Authorization\Api\IAuthorizationService;
use Base3\CoreFoundation\Authorization\Dto\AuthorizationRequest;
use Base3\CoreFoundation\Usermanager\Api\IUsermanager;
use Base3\CoreFoundation\Usermanager\Permission;
use Base3\Memora\Api\IMemoraQueryService;
use Base3\Memora\Api\IMemoraStructureService;
use Base3\Memora\Api\IMemoraStructureAdministrationService;
use Base3\Memora\Query\EntryQueryExpression as Q;

/**
 * Authorized combined structure administration and native impact analysis.
 * All definition persistence stays at the existing Memora structure owner.
 * This capability is not exposed by the legacy ResourceFoundation microservice.
 */
final class MemoraStructureAdministrationService extends AbstractMemoraTableService implements IMemoraStructureAdministrationService {

	public function __construct(
		IMemoraQueryService $dataqueryservice,
		private readonly IMemoraStructureService $structure,
		private readonly IAuthorizationService $authorization,
		private readonly IUsermanager $users
	) { parent::__construct($dataqueryservice); }

	private function administrator(): array {
		$user = $this->users->getUser();
		if (!$user || !ctype_digit((string)$user->id) || (int)$user->id <= 1 || (string)$user->userid === '' ||
			!$this->authorization->decide(
				new AuthorizationRequest(
					'base3',
					Permission::for('system', 'admin')
				)
			)->isAllowed()) {
			throw new \DomainException('Native structure administration denied.');
		}
		return ['id' => (int)$user->id, 'login' => (string)$user->userid];
	}

	public function getStructureOptions(): array {
		$this->administrator();
		$types = $this->structure->getTypes();
		$tables = array_column($types, 'dbtable');
		$aliases = array_column($types, 'alias');
		$prepared = [];
		foreach ($this->dataqueryservice->listTables() as $table) {
			if (!str_starts_with($table->name, 'base3system_entry')) continue;
			$alias = substr($table->name, strlen('base3system_entry'));
			if (!in_array(
				$table->name,
				$tables,
				true
			) && !in_array(
				$alias,
				$aliases,
				true
			) && $this->compatibleSchema(
				$alias,
				$table->name,
				'id'
			)) {
				$prepared[] = ['type' => $alias, 'dbtable' => $table->name, 'primary' => 'id'];
			}
		}
		usort($prepared, static fn(array $a, array $b): int => strcmp($a['type'], $b['type']));
		return ['languages' => $this->languages(), 'prepared_types' => $prepared];
	}

	private function languages(): array {
		$rows = $this->fetchRows('base3system_syslang', ['id', 'short']);
		$out = [];
		foreach ($rows as $row) $out[] = ['lang_id' => (int)$row['id'], 'code' => (string)$row['short']];
		usort($out, static fn(array $a, array $b): int => $a['lang_id'] <=> $b['lang_id']);
		return $out;
	}

	/**
	 * Registered content schema, not a way to reinterpret system or credential tables.
	 */
	private function compatibleSchema(string $alias, string $table, string $primary): bool {
		if (!preg_match(
			'/^[a-z][a-z0-9_]*$/D',
			$alias
		) || $primary !== 'id' || $table !== 'base3system_entry' . $alias) return false;
		$schema = $this->dataqueryservice->getTable($table);
		if (!$schema || $schema->name !== $table || $schema->domain !== 'xrm' || $schema->category !== 'data') return false;
		$fields = array_column($schema->fields, null, 'name');
		if (!isset($fields['id']) || !in_array(
			strtolower($fields['id']->type),
			[
				'integer',
				'int'
			],
			true
		) || $fields['id']->nullable) return false;
		foreach ($schema->joins as $join) {
			if ($join->targetTable === Q::ENTRY && ($join->on[$table . '.id'] ?? null) === Q::ENTRY . '.id') return true;
		}
		return false;
	}

	private function validatePreparedType(array $definition, array $catalog): void {
		if (!$this->compatibleSchema($definition['type'], $definition['dbtable'], $definition['primary'])) {
			throw new \InvalidArgumentException('Register only the matching prepared native content schema with primary id.');
		}
		foreach ($catalog['types'] as $type) {
			if ($type['type'] !== $definition['type'] && strcasecmp(
				$type['dbtable'],
				$definition['dbtable']
			) === 0) throw new \InvalidArgumentException('Payload table is already registered.');
		}
		// Probes the physical table via the existing query executor. A registered
		// JSON definition alone does not establish an installed, empty payload table.
		if ($this->fetchRows(
			$definition['dbtable'],
			array_column(
				$this->dataqueryservice->getTable($definition['dbtable'])->fields,
				'name'
			),
			null,
			[],
			1
		)) throw new \InvalidArgumentException('Prepared payload table is not empty. A data migration is required.');
	}

	private function sortedStrings(array $values): array {
		$out = [];
		foreach ($values as $value) $out[] = (string)$value;
		$out = array_values(array_unique($out));
		sort($out, SORT_STRING);
		return $out;
	}

	private function identifier(mixed $value): string {
		if (!is_string($value) || $value === '' || $value !== trim($value) || strlen($value) > 512 || !preg_match(
			'//u',
			$value
		) || preg_match(
			'/[\x00-\x1f\x7f]/',
			$value
		)) throw new \InvalidArgumentException('Invalid exact native identifier.');
		return $value;
	}

	private function description(mixed $value): string {
		if (!is_string($value) || strlen($value) > 8192 || !preg_match(
			'//u',
			$value
		)) throw new \InvalidArgumentException('Invalid structure description.');
		return $value;
	}

	private function keys(array $value, array $allowed, array $required = []): void {
		if (array_diff(
			array_keys($value),
			$allowed
		) || array_diff(
			$required,
			array_keys($value)
		)) throw new \InvalidArgumentException('Invalid structure operation fields.');
	}

	private function listValues(mixed $value): array {
		if (!is_array($value) || !array_is_list($value) || count($value) > 100) throw new \InvalidArgumentException('Expected a bounded identifier list.');
		return $this->sortedStrings(array_map(fn($name): string => $this->identifier($name), $value));
	}

	private function delta(array $current, mixed $value): array {
		if (!is_array($value)) throw new \InvalidArgumentException('Expected an assignment change.');
		$this->keys($value, ['add', 'remove', 'replace']);
		if (array_key_exists('replace', $value)) {
			if (count($value) !== 1) throw new \InvalidArgumentException('Use replace or add/remove, not both.');
			return $this->listValues($value['replace']);
		}
		$add = $this->listValues($value['add'] ?? []);
		$remove = $this->listValues($value['remove'] ?? []);
		if (array_intersect(
			$add,
			$remove
		)) throw new \InvalidArgumentException('Do not add and remove the same assignment.');
		return $this->sortedStrings(array_values(array_diff([...$current, ...$add], $remove)));
	}

	/**
	 * A transient native definition view, never stored or used as a second catalogue.
	 */
	private function catalogue(): array {
		$types = $modules = $scopes = $typeIds = $descriptions = [];
		foreach ($this->structure->getTypeDescriptions() as $row) {
			$descriptions[(int)$row['type_id']][(int)$row['lang_id']] = [
				'lang_id' => (int)$row['lang_id'],
				'name' => (string)$row['name'],
				'description' => (string)($row['description'] ?? '')
			];
		}
		foreach ($this->structure->getTypes() as $row) {
			$alias = (string)$row['alias'];
			$id = (int)$row['id'];
			$localized = $descriptions[$id] ?? [];
			ksort($localized, SORT_NUMERIC);
			$types[$alias] = [
				'type' => $alias,
				'type_id' => $id,
				'dbtable' => (string)$row['dbtable'],
				'primary' => (string)$row['primary'],
				'descriptions' => array_values($localized)
			];
			$typeIds[$id] = $alias;
		}
		$tags = $this->structure->getSystemTagDefinitions();
		$moduleTags = $moduleScopes = $scopeModules = $scopeTags = [];
		foreach ($tags as &$tag) {
			$tag['modules'] = $this->sortedStrings($tag['modules']);
			$tag['scopes'] = $this->sortedStrings($tag['scopes']);
			foreach ($tag['modules'] as $module) $moduleTags[$module][] = $tag['tag'];
			foreach ($tag['scopes'] as $scope) $scopeTags[$scope][] = $tag['tag'];
		}
		unset($tag);
		foreach ($this->structure->getScopeModules() as $row) {
			$moduleScopes[$row['module']][] = $row['scope'];
			$scopeModules[$row['scope']][] = $row['module'];
		}
		foreach ($this->structure->getModules() as $row) {
			$name = (string)$row['module'];
			$id = $row['type_id'] === null ? null : (int)$row['type_id'];
			$modules[$name] = [
				'module' => $name,
				'type' => $typeIds[$id] ?? null,
				'type_id' => $id,
				'single' => (bool)$row['single'],
				'description' => (string)$row['description'],
				'system_tags_all' => $this->sortedStrings($moduleTags[$name] ?? []),
				'scopes' => $this->sortedStrings($moduleScopes[$name] ?? [])
			];
		}
		foreach ($this->structure->getScopes() as $row) {
			$name = (string)$row['scope'];
			$scopes[$name] = [
				'scope' => $name,
				'description' => (string)$row['description'],
				'modules' => $this->sortedStrings($scopeModules[$name] ?? []),
				'system_tags' => $this->sortedStrings($scopeTags[$name] ?? [])
			];
		}
		ksort(
			$types,
			SORT_STRING
		); ksort(
			$modules,
			SORT_STRING
		); ksort(
			$scopes,
			SORT_STRING
		); ksort(
			$tags,
			SORT_STRING
		);
		return [
			'types' => $types,
			'modules' => $modules,
			'scopes' => $scopes,
			'system_tags' => $tags,
			'scope_modules' => $scopeModules,
			'type_ids' => $typeIds
		];
	}

	private function definition(array $catalog, string $kind, string $name): ?array {
		if ($kind === 'system_tag') return $this->tagDefinition($catalog, $name);
		$set = $catalog[$kind . 's'];
		if (isset($set[$name])) return $set[$name];
		// Reject case/collation aliases instead of silently editing a different key.
		$row = match ($kind) { 'module' => $this->structure->getModule($name), 'scope' => $this->structure->getScope($name), 'type' => $this->structure->getType($name) };
		if ($row !== null) throw new \InvalidArgumentException('Identifier collides with an existing native definition; use its exact name.');
		return null;
	}

	private function tagDefinition(array $catalog, string $name): ?array {
		if (isset($catalog['system_tags'][$name])) return $catalog['system_tags'][$name];
		foreach ([
			'base3system_systagdesc',
			'base3system_sysmoduletag',
			'base3system_systagscope',
			'base3system_systag'
		] as $table) {
			$row = $this->fetchRow($table, ['tag'], $this->eq($table, 'tag', $name));
			if (!$row) continue;
			if ($row['tag'] !== $name) throw new \InvalidArgumentException('Tag collides with an existing native identifier; use its exact name.');
			return ['tag' => $name, 'description' => null, 'modules' => [], 'scopes' => []];
		}
		return null;
	}

	private function requireReferences(array $catalog, string $kind, array $names): void {
		foreach ($names as $name) if ($this->definition(
			$catalog,
			$kind,
			$name
		) === null) throw new \InvalidArgumentException('Unknown structural reference: ' . $kind . ' ' . $name);
	}

	private function contentType(array $catalog, mixed $name): array {
		$type = $this->definition($catalog, 'type', $this->identifier($name));
		if ($type === null || $type['type_id'] <= 1) throw new \InvalidArgumentException('Specify an existing native content type.');
		return $type;
	}

	private function typeDescriptions(array $current, array $args): array {
		$this->keys($args, ['descriptions', 'remove_lang_ids']);
		$existing = array_column($current, null, 'lang_id');
		$languages = array_column($this->languages(), 'lang_id');
		$descriptions = $args['descriptions'] ?? [];
		$remove = $args['remove_lang_ids'] ?? [];
		if (!is_array($descriptions) || !array_is_list($descriptions) || count($descriptions) > 100 || !is_array($remove) || !array_is_list($remove) || count($remove) > 100 || (!$descriptions && !$remove)) throw new \InvalidArgumentException('Specify localized descriptions to set or remove.');
		foreach ($remove as $lang) {
			if (!is_int($lang) || $lang <= 0) throw new \InvalidArgumentException('Invalid native language ID.');
			unset($existing[$lang]);
		}
		$seen = [];
		foreach ($descriptions as $row) {
			if (!is_array($row)) throw new \InvalidArgumentException('Invalid localized type description.');
			$this->keys($row, ['lang_id', 'name', 'description'], ['lang_id', 'name', 'description']);
			$lang = $row['lang_id'];
			if (!is_int($lang) || !in_array(
				$lang,
				$languages,
				true
			) || isset($seen[$lang]) || in_array(
				$lang,
				$remove,
				true
			)) throw new \InvalidArgumentException('Unknown, duplicate or conflicting native language ID.');
			$name = $this->identifier($row['name']);
			$seen[$lang] = true;
			$existing[$lang] = [
				'lang_id' => $lang,
				'name' => $name,
				'description' => $this->description($row['description'])
			];
		}
		ksort($existing, SORT_NUMERIC);
		return array_values($existing);
	}

	private function canonical(mixed $value): mixed {
		if (!is_array($value)) return $value;
		if (!array_is_list($value)) ksort($value, SORT_STRING);
		foreach ($value as &$item) $item = $this->canonical($item);
		return $value;
	}

	/**
	 * Streams the complete native before/after union by identity; no private entry data leaves this service.
	 */
	private function membership(array $old, array $new): array {
		$id = Q::field(Q::ENTRY, 'id');
		$last = 0;
		$before = $after = $gained = $lost = 0;
		$hash = hash_init('sha256');
		do {
			$rows = $this->execute(
				[
					'type' => 'select',
					'table' => Q::ENTRY,
					'fields' => [
						[
							'element' => $id,
							'alias' => 'id'
						],
						[
							'element' => Q::fn(
								'IF',
								$old,
								1,
								0
							),
							'alias' => 'was_member'
						],
						[
							'element' => Q::fn(
								'IF',
								$new,
								1,
								0
							),
							'alias' => 'is_member'
						]
					],
					'where' => Q::combine(
						'AND',
						[
							Q::op(
								'>',
								$id,
								$last
							),
							Q::combine(
								'OR',
								[
									$old,
									$new
								]
							)
						]
					),
					'order_by' => [['element' => $id, 'direction' => 'ASC']],
					'limit' => 500
				]
			)->rows;
			foreach ($rows as $row) {
				$current = (int)$row['id'];
				if ($current <= $last) throw new \RuntimeException('Non-progressing native impact scan.');
				$last = $current;
				$a = (int)$row['was_member']; $b = (int)$row['is_member'];
				$before += $a; $after += $b; $gained += (int)(!$a && $b); $lost += (int)($a && !$b);
				hash_update($hash, $current . ':' . $a . ':' . $b . ';');
			}
		} while (count($rows) === 500);
		return [
			'entries_before' => $before,
			'entries_after' => $after,
			'entries_gained' => $gained,
			'entries_lost' => $lost,
			'digest' => hash_final($hash)
		];
	}

	private function moduleCondition(?array $definition): array {
		return $definition === null ? Q::combine(
			'OR',
			[]
		) : Q::moduleCondition(
			$definition['type_id'],
			$definition['system_tags_all']
		);
	}

	public function prepareStructureMutation(string $operation, array $arguments): array {
		$this->administrator();
		// Hold the same native catalogue boundary during the impact scan, not during
		// user confirmation. This produces a coherent preview even under READ COMMITTED.
		return $this->structure->withCatalogueWrite(fn(): array => $this->buildPlan($operation, $arguments));
	}

	private function buildPlan(string $operation, array $args): array {
		$actor = $this->administrator();
		if (!in_array(
			$operation,
			self::MUTATIONS,
			true
		)) throw new \InvalidArgumentException('Unknown native structure operation.');
		$verb = substr($operation, strrpos($operation, '_') + 1);
		$kind = substr($operation, 0, -(strlen($verb) + 1));
		$key = $kind === 'system_tag' ? 'tag' : $kind;
		$name = $this->identifier($args[$key] ?? null);
		if ($kind === 'type' && !preg_match(
			'/^[a-z][a-z0-9_]*$/D',
			$name
		)) throw new \InvalidArgumentException('Invalid native type alias.');
		$catalog = $this->catalogue();
		$before = $this->definition($catalog, $kind, $name);
		if (($verb === 'create') === ($before !== null)) throw new \InvalidArgumentException($verb === 'create' ? 'Structure identifier already exists.' : 'Structure identifier does not exist.');
		$after = $before;
		$blockers = [];
		$warnings = [];
		$references = [];
		$emptyCondition = Q::combine('OR', []);
		$usage = [
			'entries_before' => null,
			'entries_after' => null,
			'entries_gained' => null,
			'entries_lost' => null,
			'digest' => ''
		];
		$moduleReferences = $scopeReferences = $tagReferences = [];
		if ($verb === 'delete') {
			$this->keys($args, [$key], [$key]);
			$after = null;
			$warnings[] = 'external_dependencies_not_verified';
		} elseif ($verb === 'describe') {
			$this->keys($args, ['type', 'descriptions', 'remove_lang_ids'], ['type']);
			$after['descriptions'] = $this->typeDescriptions(
				$before['descriptions'],
				array_diff_key(
					$args,
					['type' => true]
				)
			);
			$references['languages'] = $this->languages();
		} else {
			$create = $verb === 'create';
			if (!$create) $this->keys($args, [$key, 'changes'], [$key, 'changes']);
			$changes = $create ? array_diff_key($args, [$key => true]) : $args['changes'];
			if (!is_array($changes)) throw new \InvalidArgumentException('Invalid structure changes.');
			switch ($kind) {
				case 'scope':
					$this->keys(
						$changes,
						[
							'description',
							'modules',
							'system_tags'
						],
						$create ? ['description'] : []
					);
					$after ??= [
						'scope' => $name,
						'description' => '',
						'modules' => [],
						'system_tags' => []
					];
					if (array_key_exists(
						'description',
						$changes
					)) $after['description'] = $this->description($changes['description']);
					foreach ([
						'modules',
						'system_tags'
					] as $field) if (array_key_exists(
						$field,
						$changes
					)) $after[$field] = $create ? $this->listValues($changes[$field]) : $this->delta(
						$after[$field],
						$changes[$field]
					);
					$this->requireReferences($catalog, 'module', $after['modules']);
					$this->requireReferences($catalog, 'system_tag', $after['system_tags']);
					break;
				case 'module':
					$this->keys(
						$changes,
						[
							'type',
							'single',
							'description',
							'system_tags_all',
							'scopes'
						],
						$create ? [
							'type',
							'description',
							'system_tags_all'
						] : []
					);
					$after ??= [
						'module' => $name,
						'type' => null,
						'type_id' => null,
						'single' => false,
						'description' => '',
						'system_tags_all' => [],
						'scopes' => []
					];
					if (array_key_exists('type', $changes)) {
						$type = $this->contentType($catalog, $changes['type']);
						$after['type'] = $type['type']; $after['type_id'] = $type['type_id'];
					}
					if (array_key_exists('single', $changes)) {
						if (!is_bool($changes['single'])) throw new \InvalidArgumentException('Expected boolean single.');
						$after['single'] = $changes['single'];
						$warnings[] = 'single_semantics_unchanged';
					}
					if (array_key_exists(
						'description',
						$changes
					)) $after['description'] = $this->description($changes['description']);
					foreach ([
						'system_tags_all',
						'scopes'
					] as $field) if (array_key_exists(
						$field,
						$changes
					)) $after[$field] = $create ? $this->listValues($changes[$field]) : $this->delta(
						$after[$field],
						$changes[$field]
					);
					$this->requireReferences($catalog, 'system_tag', $after['system_tags_all']);
					$this->requireReferences($catalog, 'scope', $after['scopes']);
					if ($after['type_id'] !== null && ($after['type_id'] <= 1 || $after['type'] === null)) $blockers[] = 'invalid_module_type';
					if ($after['type_id'] === null && !$after['system_tags_all']) $blockers[] = 'empty_module_predicate';
					break;
				case 'system_tag':
					$this->keys(
						$changes,
						[
							'description',
							'scopes'
						],
						$create ? ['description'] : []
					);
					$after ??= [
						'tag' => $name,
						'description' => null,
						'modules' => [],
						'scopes' => []
					];
					if (array_key_exists(
						'description',
						$changes
					)) $after['description'] = $this->description($changes['description']);
					if (array_key_exists(
						'scopes',
						$changes
					)) $after['scopes'] = $create ? $this->listValues($changes['scopes']) : $this->delta(
						$after['scopes'],
						$changes['scopes']
					);
					$this->requireReferences($catalog, 'scope', $after['scopes']);
					break;
				case 'type':
					$this->keys(
						$changes,
						[
							'dbtable',
							'primary'
						],
						$create ? [
							'dbtable',
							'primary'
						] : []
					);
					$after ??= [
						'type' => $name,
						'type_id' => null,
						'dbtable' => '',
						'primary' => '',
						'descriptions' => []
					];
					foreach ([
						'dbtable',
						'primary'
					] as $field) if (array_key_exists(
						$field,
						$changes
					)) $after[$field] = $this->identifier($changes[$field]);
					break;
			}
		}
		if ($kind === 'module') {
			$usage = $this->membership($this->moduleCondition($before), $this->moduleCondition($after));
			$scopeReferences = $this->sortedStrings(
				[
					...($before['scopes'] ?? []),
					...($after['scopes'] ?? [])
				]
			);
			$tagReferences = $this->sortedStrings(
				[
					...($before['system_tags_all'] ?? []),
					...($after['system_tags_all'] ?? [])
				]
			);
			if ($usage['entries_gained'] || $usage['entries_lost']) $warnings[] = 'module_membership_change';
		} elseif ($kind === 'system_tag') {
			$condition = Q::tag($name);
			$usage = $this->membership($condition, $condition);
			$moduleReferences = $before['modules'] ?? [];
			$scopeReferences = $this->sortedStrings(
				[
					...($before['scopes'] ?? []),
					...($after['scopes'] ?? [])
				]
			);
			if ($verb === 'delete' && ($usage['entries_before'] > 0 || $moduleReferences)) $blockers[] = 'system_tag_in_use';
			if ($after !== null && $after['description'] === null && !$after['scopes'] && !$after['modules'] && !$usage['entries_before']) $blockers[] = 'tag_definition_requires_description';
		} elseif ($kind === 'scope') {
			$moduleReferences = $this->sortedStrings(
				[
					...($before['modules'] ?? []),
					...($after['modules'] ?? [])
				]
			);
			$tagReferences = $this->sortedStrings(
				[
					...($before['system_tags'] ?? []),
					...($after['system_tags'] ?? [])
				]
			);
		} else {
			$id = $before['type_id'] ?? null;
			$condition = $id === null ? $emptyCondition : Q::op('=', Q::field(Q::ENTRY, 'type_id'), $id);
			$usage = $this->membership($condition, $condition);
			foreach ($catalog['modules'] as $module) if ($id !== null && $module['type_id'] === $id) $moduleReferences[] = $module['module'];
			if ($id !== null && $id <= 1) $blockers[] = 'reserved_type';
			if ($verb === 'delete' || ($verb === 'update' && $after !== $before)) {
				if ($usage['entries_before'] || $moduleReferences) $blockers[] = 'type_in_use';
			}
			if ($verb === 'create' || ($verb === 'update' && $after !== $before && !$blockers)) $this->validatePreparedType(
				$after,
				$catalog
			);
		}
		foreach ($moduleReferences as $ref) $references['modules'][$ref] = $catalog['modules'][$ref] ?? null;
		foreach ($scopeReferences as $ref) $references['scopes'][$ref] = $catalog['scopes'][$ref] ?? null;
		foreach ($tagReferences as $ref) $references['tags'][$ref] = $this->tagDefinition($catalog, $ref);
		if ($kind === 'module') foreach ([
			$before,
			$after
		] as $def) if ($def && $def['type'] !== null) $references['types'][$def['type']] = $catalog['types'][$def['type']] ?? null;
		$digest = $usage['digest']; unset($usage['digest']);
		$impact = $usage + [
			'modules' => $moduleReferences,
			'scopes' => $scopeReferences,
			'system_tags' => $tagReferences,
			'entry_data_changes' => false,
			'warnings' => array_values(array_unique($warnings))
		];
		$plan = compact(
			'operation',
			'kind',
			'actor',
			'before',
			'after',
			'impact',
			'blockers'
		) + ['identifier' => $name];
		$plan['fingerprint'] = hash(
			'sha256',
			serialize(
				$this->canonical(
					[
						$plan,
						$args,
						$references,
						$digest
					]
				)
			)
		);
		return $plan;
	}

	public function commitStructureMutation(string $operation, array $arguments, string $fingerprint): array {
		$this->administrator();
		return $this->structure->withCatalogueWrite(
			function() use ($operation, $arguments, $fingerprint): array {
			$plan = $this->buildPlan($operation, $arguments);
			if ($plan['blockers'] || !hash_equals(
				$plan['fingerprint'],
				$fingerprint
			)) throw new \DomainException('Structure state changed or a dependency prevents the mutation.');
			$before = $plan['before']; $after = $plan['after'];
			$outcome = $before === null ? 'created' : ($after === null ? 'deleted' : ($before === $after ? 'unchanged' : 'updated'));
			if ($outcome !== 'unchanged') $this->applyStructurePlan($plan);
			$actual = $this->definition($this->catalogue(), $plan['kind'], $plan['identifier']);
			if ($plan['kind'] === 'type' && $before === null && $actual !== null) $after['type_id'] = $actual['type_id'];
			if ($this->canonical($actual) !== $this->canonical($after)) throw new \RuntimeException('Native structure mutation did not reach the approved state.');
			return [
				'operation' => $operation,
				'kind' => $plan['kind'],
				'identifier' => $plan['identifier'],
				'outcome' => $outcome,
				'definition' => $actual,
				'impact' => $plan['impact']
			];
		}
		);
	}

	private function applyAssignments(array $before, array $after, callable $add, callable $remove): void {
		foreach (array_diff($before, $after) as $value) $remove($value);
		foreach (array_diff($after, $before) as $value) $add($value);
	}

	/**
	 * Reuses the existing native primitive mutations under the same enclosing transaction.
	 */
	private function applyStructurePlan(array $plan): void {
		$name = $plan['identifier']; $before = $plan['before']; $after = $plan['after'];
		switch ($plan['kind']) {
			case 'scope':
				if ($after === null) { $this->structure->deleteScopeDefinition($name); break; }
				if ($before === null) $this->structure->createScope(
					[
						'scope' => $name,
						'description' => $after['description']
					]
				);
				elseif ($after !== null && $before['description'] !== $after['description']) $this->structure->updateScopeDescription(
					$name,
					$after['description']
				);
				$this->applyAssignments(
					$before['modules'] ?? [],
					$after['modules'] ?? [],
					fn($module) => $this->structure->assignModuleToScope(
						$module,
						$name
					),
					fn($module) => $this->structure->removeModuleFromScope(
						$module,
						$name
					)
				);
				$this->applyAssignments(
					$before['system_tags'] ?? [],
					$after['system_tags'] ?? [],
					fn($tag) => $this->structure->assignTagToScope(
						$tag,
						$name
					),
					fn($tag) => $this->structure->removeTagFromScope(
						$tag,
						$name
					)
				);
				break;
			case 'module':
				if ($after === null) { $this->structure->deleteModuleDefinition($name); break; }
				if ($before === null) $this->structure->createModule($after);
				elseif ($after !== null) {
					$patch = [];
					foreach ([
						'type_id',
						'single',
						'description'
					] as $field) if ($before[$field] !== $after[$field]) $patch[$field] = $after[$field];
					if ($patch) $this->structure->updateModule($name, $patch);
				}
				$this->applyAssignments(
					$before['system_tags_all'] ?? [],
					$after['system_tags_all'] ?? [],
					fn($tag) => $this->structure->assignTagToModule(
						$tag,
						$name
					),
					fn($tag) => $this->structure->removeTagFromModule(
						$tag,
						$name
					)
				);
				$this->applyAssignments(
					$before['scopes'] ?? [],
					$after['scopes'] ?? [],
					fn($scope) => $this->structure->assignModuleToScope(
						$name,
						$scope
					),
					fn($scope) => $this->structure->removeModuleFromScope(
						$name,
						$scope
					)
				);
				break;
			case 'system_tag':
				if ($after === null) { $this->structure->deleteUnusedSystemTag($name); break; }
				if ($after !== null && ($before === null || $before['description'] !== $after['description'])) $this->structure->describeTag(
					$name,
					$after['description']
				);
				$this->applyAssignments(
					$before['scopes'] ?? [],
					$after['scopes'] ?? [],
					fn($scope) => $this->structure->assignTagToScope(
						$name,
						$scope
					),
					fn($scope) => $this->structure->removeTagFromScope(
						$name,
						$scope
					)
				);
				break;
			case 'type':
				if ($before === null) $this->structure->createType(
					[
						'alias' => $name,
						'dbtable' => $after['dbtable'],
						'primary' => $after['primary']
					]
				);
				elseif ($after === null) $this->structure->deleteUnusedType($before['type_id']);
				elseif ($plan['operation'] === 'type_describe') $this->structure->replaceTypeDescriptions(
					$before['type_id'],
					$after['descriptions']
				); else $this->structure->updateType(
					$before['type_id'],
					[
						'dbtable' => $after['dbtable'],
						'primary' => $after['primary']
					]
				);
				break;
		}
	}

	private function countMatching(array $condition): int {
		$rows = $this->execute(
			[
				'type' => 'select',
				'table' => Q::ENTRY,
				'fields' => [
					[
						'element' => Q::fn(
							'COUNT',
							Q::field(
								Q::ENTRY,
								'id'
							)
						),
						'alias' => 'total'
					]
				],
				'where' => $condition
			]
		)->rows;
		if (!isset($rows[0]['total']) || !is_numeric($rows[0]['total'])) throw new \RuntimeException('Native structural count failed.');
		return (int)$rows[0]['total'];
	}

	private function countUsageOnlyTags(): int {
		$table = 'base3system_systag';
		$field = Q::utf8(Q::field($table, 'tag'));
		$conditions = [];
		foreach ([
			'base3system_systagdesc',
			'base3system_sysmoduletag',
			'base3system_systagscope'
		] as $definition) {
			$conditions[] = Q::op(
				'NOT IN',
				$field,
				[
					'type' => 'subquery',
					'query' => [
						'type' => 'select',
						'table' => $definition,
						'fields' => [['element' => Q::utf8(Q::field($definition, 'tag'))]]
					]
				]
			);
		}
		$rows = $this->execute(
			[
				'type' => 'select',
				'table' => $table,
				'fields' => [
					[
						'element' => Q::fn(
							'COUNT',
							$field
						) + ['distinct' => true],
						'alias' => 'total'
					]
				],
				'where' => Q::combine('AND', $conditions)
			]
		)->rows;
		if (!isset($rows[0]['total']) || !is_numeric($rows[0]['total'])) throw new \RuntimeException('Native tag diagnosis failed.');
		return (int)$rows[0]['total'];
	}

	public function checkStructure(array $options = []): array {
		$this->administrator();
		$this->keys($options, ['area', 'scope', 'include_overlap', 'limit', 'offset']);
		$area = $options['area'] ?? 'all';
		$limit = $options['limit'] ?? 50; $offset = $options['offset'] ?? 0;
		$overlap = $options['include_overlap'] ?? false;
		if (!in_array(
			$area,
			[
				'all',
				'scope',
				'module',
				'system_tag',
				'type'
			],
			true
		) || !is_int($limit) || $limit < 1 || $limit > 100 || !is_int($offset) || $offset < 0 || !is_bool($overlap)) throw new \InvalidArgumentException('Invalid structure diagnostic selection.');
		return $this->dataqueryservice->runInTransaction(
			function() use ($options, $area, $limit, $offset, $overlap): array {
			$this->structure->lockDefinitionsForEntryWrite();
			$this->administrator();
			$catalog = $this->catalogue();
			$scope = isset($options['scope']) ? $this->definition(
				$catalog,
				'scope',
				$this->identifier($options['scope'])
			) : null;
			if (isset($options['scope']) && $scope === null) throw new \InvalidArgumentException('Unknown scope.');
			$issues = [];
			$add = static function(
				string $severity,
				string $code,
				string $kind,
				string $identifier,
				array $references = [],
				?int $count = null
			) use (&$issues): void {
				$issues[] = compact('severity', 'code', 'kind', 'identifier', 'references', 'count');
			};
			$selectedModules = $scope === null ? $catalog['modules'] : array_intersect_key(
				$catalog['modules'],
				array_flip($scope['modules'])
			);
			$selectedTags = $scope === null ? $catalog['system_tags'] : array_intersect_key(
				$catalog['system_tags'],
				array_flip(
					array_merge(
						$scope['system_tags'],
						...array_column(
							$selectedModules,
							'system_tags_all'
						)
					)
				)
			);
			$selectedTypes = $scope === null ? $catalog['types'] : array_intersect_key(
				$catalog['types'],
				array_flip(
					array_filter(
						array_column(
							$selectedModules,
							'type'
						),
						'is_string'
					)
				)
			);
			if (in_array($area, ['all', 'scope'], true)) {
				foreach ($catalog['scopes'] as $row) {
					if ($scope !== null && $row['scope'] !== $scope['scope']) continue;
					foreach ($row['modules'] as $module) if (!isset($catalog['modules'][$module])) $add(
						'error',
						'unknown_scope_module',
						'scope',
						$row['scope'],
						[$module]
					);
					if (!$row['modules'] && !$row['system_tags']) $add(
						'advisory',
						'empty_scope',
						'scope',
						$row['scope']
					);
				}
				foreach ($catalog['scope_modules'] as $name => $modules) if ($scope === null && !isset($catalog['scopes'][$name])) $add(
					'error',
					'unknown_assignment_scope',
					'scope',
					(string)$name,
					$modules
				);
			}
			if (in_array($area, ['all', 'module'], true)) {
				foreach ($selectedModules as $module) {
					if ($module['type_id'] !== null && ($module['type'] === null || $module['type_id'] <= 1)) $add(
						'error',
						'invalid_module_type',
						'module',
						$module['module']
					);
					if ($module['type_id'] === null && !$module['system_tags_all']) $add(
						'error',
						'empty_module_predicate',
						'module',
						$module['module']
					);
					if ($this->countMatching($this->moduleCondition($module)) === 0) $add(
						'advisory',
						'empty_module',
						'module',
						$module['module'],
						[],
						0
					);
				}
				if ($overlap) {
					$modules = array_values($selectedModules);
					for ($i = 0; $i < count($modules); $i++) for ($j = $i + 1; $j < count($modules); $j++) {
						$a = $modules[$i]; $b = $modules[$j];
						if ($a['type_id'] !== null && $b['type_id'] !== null && $a['type_id'] !== $b['type_id']) continue;
						$count = $this->countMatching(
							Q::combine(
								'AND',
								[
									$this->moduleCondition($a),
									$this->moduleCondition($b)
								]
							)
						);
						if ($count > 0) $add(
							'advisory',
							'module_overlap',
							'module',
							$a['module'],
							[$b['module']],
							$count
						);
					}
				}
			}
			if (in_array($area, ['all', 'system_tag'], true)) foreach ($selectedTags as $tag) {
				if ($tag['description'] === null || trim($tag['description']) === '') $add(
					'advisory',
					'missing_tag_description',
					'system_tag',
					$tag['tag']
				);
				foreach ($tag['modules'] as $module) if (!isset($catalog['modules'][$module])) $add(
					'error',
					'unknown_tag_module',
					'system_tag',
					$tag['tag'],
					[$module]
				);
				foreach ($tag['scopes'] as $name) if (!isset($catalog['scopes'][$name])) $add(
					'error',
					'unknown_tag_scope',
					'system_tag',
					$tag['tag'],
					[$name]
				);
				if (!$tag['modules'] && !$tag['scopes'] && $this->countMatching(Q::tag($tag['tag'])) === 0) $add(
					'advisory',
					'unused_tag',
					'system_tag',
					$tag['tag'],
					[],
					0
				);
			}
			if ($scope === null && in_array($area, ['all', 'system_tag'], true)) {
				$count = $this->countUsageOnlyTags();
				if ($count > 0) $add(
					'advisory',
					'usage_only_tags_without_definition',
					'system_tag',
					'*',
					[],
					$count
				);
			}
			if (in_array($area, ['all', 'type'], true)) {
				$languages = $this->languages();
				foreach ($selectedTypes as $type) {
					if ($type['type_id'] <= 1) continue;
					if (!$this->compatibleSchema(
						$type['type'],
						$type['dbtable'],
						$type['primary']
					)) $add(
						'error',
						'incompatible_payload_schema',
						'type',
						$type['type']
					);
					$descriptions = array_column($type['descriptions'], null, 'lang_id');
					foreach ($languages as $language) if (!isset($descriptions[$language['lang_id']]) || trim($descriptions[$language['lang_id']]['name']) === '' || trim($descriptions[$language['lang_id']]['description']) === '') $add(
						'advisory',
						'missing_type_description',
						'type',
						$type['type'],
						[$language['code']]
					);
				}
			}
			$total = count($issues); $items = array_slice(
				$issues,
				$offset,
				$limit
			); $next = $offset + count($items);
			return [
				'items' => $items,
				'total' => $total,
				'limit' => $limit,
				'offset' => $offset,
				'has_more' => $next < $total,
				'next_offset' => $next < $total ? $next : null
			];
		}
		);
	}

}
