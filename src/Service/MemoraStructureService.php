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

use Base3\Memora\Api\IMemoraQueryService;
use Base3\Memora\Api\IMemoraStructureService;
use Base3\Memora\Query\EntryQueryExpression as Q;

class MemoraStructureService extends AbstractMemoraTableService implements IMemoraStructureService {

	/**
	 * Shared native type-definition locks precede entry locks. Exclusive locks precede catalogue mutations.
	 */
	private function lockDefinitions(bool $exclusive): void {
		$table = 'base3system_systype';
		$this->execute(
			[
				'type' => 'select',
				'table' => $table,
				'fields' => $this->fields($table, ['id']),
				'order_by' => [['element' => $this->fld($table, 'id'), 'direction' => 'ASC']],
				$exclusive ? 'for_update' : 'for_share' => true
			]
		);
	}

	public function lockDefinitionsForEntryWrite(): void {
		$this->lockDefinitions(false);
	}

	public function withCatalogueWrite(callable $operation): mixed {
		return $this->dataqueryservice->runInTransaction(
			function() use ($operation): mixed {
			$this->lockDefinitions(true);
			return $operation();
		}
		);
	}


	public function getTypeDescriptions(): array {
		return $this->fetchRows('base3system_systypedesc', ['type_id', 'lang_id', 'name', 'description']);
	}

	public function getTypes(): array {
		return $this->fetchRows(
			'base3system_systype',
			['id', 'alias', 'dbtable', 'primary'],
			null,
			[['element' => $this->fld('base3system_systype', 'alias'), 'direction' => 'ASC']]
		);
	}

	public function getType(int|string $type): ?array {
		if (is_string($type) && !ctype_digit($type)) {
			$type = trim($type);
			if ($type === '') return null;
			return $this->fetchRow(
				'base3system_systype',
				[
					'id',
					'alias',
					'dbtable',
					'primary'
				],
				$this->eq(
					'base3system_systype',
					'alias',
					$type
				)
			);
		}

		$typeId = $this->normalizeId($type);
		if ($typeId === null) {
			return null;
		}

		return $this->fetchRow(
			'base3system_systype',
			[
				'id',
				'alias',
				'dbtable',
				'primary'
			],
			$this->eq(
				'base3system_systype',
				'id',
				$typeId
			)
		);
	}

	public function createType(array $type): int|string {
		return $this->withCatalogueWrite(
			function() use ($type): int|string {
			$alias = $this->requireString((string)($type['alias'] ?? ''), 'type alias');
			$dbtable = $this->requireString((string)($type['dbtable'] ?? ''), 'type dbtable');
			$primary = $this->requireString((string)($type['primary'] ?? ''), 'type primary');

			$values = [
				'alias' => $alias,
				'dbtable' => $dbtable,
				'primary' => $primary
			];

			if (isset($type['id']) && $this->normalizeId($type['id']) !== null) {
				$values['id'] = $this->normalizeId($type['id']);
			}

			$insertId = $this->insertRow('base3system_systype', $values, true);
			if ($insertId) {
				return $insertId;
			}

			$existing = $this->getType($alias);
			return $existing['id'] ?? 0;
		}
		);
	}

	public function updateType(int|string $typeId, array $patch): void {
		$this->withCatalogueWrite(
			function() use ($typeId, $patch): void {
			$typeId = $this->requireId($typeId, 'type');
			$set = [];

			foreach (['alias', 'dbtable', 'primary'] as $field) {
				if (array_key_exists($field, $patch)) {
					$set[$field] = (string)$patch[$field];
				}
			}

			$this->updateRows(
				'base3system_systype',
				$set,
				$this->eq(
					'base3system_systype',
					'id',
					$typeId
				),
				1
			);
		}
		);
	}

	public function getModules(): array {
		return $this->fetchRows(
			'base3system_sysmodule',
			['module', 'type_id', 'single', 'description', 'created', 'changed'],
			null,
			[['element' => $this->fld('base3system_sysmodule', 'module'), 'direction' => 'ASC']]
		);
	}

	public function getModule(string $module): ?array {
		$module = trim($module);
		if ($module === '') return null;

		return $this->fetchRow(
			'base3system_sysmodule',
			['module', 'type_id', 'single', 'description', 'created', 'changed'],
			$this->eq('base3system_sysmodule', 'module', $module)
		);
	}

	public function createModule(array $module): string {
		return $this->withCatalogueWrite(
			function() use ($module): string {
			$name = $this->requireString((string)($module['module'] ?? ''), 'module');
			$typeId = $this->requireId($module['type_id'] ?? null, 'type');

			$this->insertRow(
				'base3system_sysmodule',
				[
					'module' => $name,
					'type_id' => $typeId,
					'single' => !empty($module['single']) ? 1 : 0,
					'description' => (string)($module['description'] ?? ''),
					'created' => $this->now(),
					'changed' => $this->now()
				],
				true
			);

			return $name;
		}
		);
	}

	public function updateModule(string $module, array $patch): void {
		$this->withCatalogueWrite(
			function() use ($module, $patch): void {
			$module = $this->requireString($module, 'module');
			$set = [];

			if (array_key_exists('type_id', $patch)) {
				$set['type_id'] = $this->requireId($patch['type_id'], 'type');
			}
			if (array_key_exists('single', $patch)) {
				$set['single'] = !empty($patch['single']) ? 1 : 0;
			}
			if (array_key_exists('description', $patch)) {
				$set['description'] = (string)$patch['description'];
			}
			if (!empty($set)) {
				$set['changed'] = $this->now();
			}

			$this->updateRows(
				'base3system_sysmodule',
				$set,
				$this->eq(
					'base3system_sysmodule',
					'module',
					$module
				),
				1
			);
		}
		);
	}

	public function getScopes(): array {
		return $this->fetchRows(
			'base3system_sysscope',
			['scope', 'description', 'created', 'changed'],
			null,
			[['element' => $this->fld('base3system_sysscope', 'scope'), 'direction' => 'ASC']]
		);
	}

	public function getScope(string $scope): ?array {
		$scope = trim($scope);
		if ($scope === '') return null;

		return $this->fetchRow(
			'base3system_sysscope',
			['scope', 'description', 'created', 'changed'],
			$this->eq('base3system_sysscope', 'scope', $scope)
		);
	}

	public function createScope(array $scope): string {
		return $this->withCatalogueWrite(
			function() use ($scope): string {
			$name = $this->requireString((string)($scope['scope'] ?? ''), 'scope');

			$this->insertRow(
				'base3system_sysscope',
				[
					'scope' => $name,
					'description' => (string)($scope['description'] ?? ''),
					'created' => $this->now(),
					'changed' => $this->now()
				],
				true
			);

			return $name;
		}
		);
	}

	public function getScopeModules(?string $scope = null): array {
		$scope = $scope !== null ? trim($scope) : null;
		$where = null;
		if ($scope !== null && $scope !== '') {
			$where = $this->eq('base3system_sysscopemodule', 'scope', $scope);
		}

		return $this->fetchRows(
			'base3system_sysscopemodule',
			['scope', 'module'],
			$where,
			[
				['element' => $this->fld('base3system_sysscopemodule', 'scope'), 'direction' => 'ASC'],
				['element' => $this->fld('base3system_sysscopemodule', 'module'), 'direction' => 'ASC']
			]
		);
	}

	public function getModuleScopes(?string $module = null): array {
		$module = $module !== null ? trim($module) : null;
		$where = null;
		if ($module !== null && $module !== '') {
			$where = $this->eq('base3system_sysscopemodule', 'module', $module);
		}

		return $this->fetchRows(
			'base3system_sysscopemodule',
			['module', 'scope'],
			$where,
			[
				['element' => $this->fld('base3system_sysscopemodule', 'module'), 'direction' => 'ASC'],
				['element' => $this->fld('base3system_sysscopemodule', 'scope'), 'direction' => 'ASC']
			]
		);
	}

	public function assignModuleToScope(string $module, string $scope): void {
		$this->withCatalogueWrite(
			function() use ($module, $scope): void {
			$this->insertRow(
				'base3system_sysscopemodule',
				[
					'module' => $this->requireString($module, 'module'),
					'scope' => $this->requireString($scope, 'scope')
				],
				true
			);
		}
		);
	}

	public function removeModuleFromScope(string $module, string $scope): void {
		$this->withCatalogueWrite(
			function() use ($module, $scope): void {
			$this->deleteRows(
				'base3system_sysscopemodule',
				$this->and(
					[
						$this->eq(
							'base3system_sysscopemodule',
							'module',
							$this->requireString(
								$module,
								'module'
							)
						),
						$this->eq(
							'base3system_sysscopemodule',
							'scope',
							$this->requireString(
								$scope,
								'scope'
							)
						)
					]
				)
			);
		}
		);
	}

	public function getTagScopeAssignments(): array {
		return $this->fetchRows('base3system_systagscope', ['tag', 'scope']);
	}

	public function getSystemTagDefinitions(): array {
		$definitions = [];
		$empty = static fn(string $tag): array => [
			'tag' => $tag,
			'description' => null,
			'modules' => [],
			'scopes' => []
		];
		foreach ($this->getTags() as $row) {
			$tag = (string)$row['tag'];
			$definitions[$tag] = array_replace(
				$empty($tag),
				['description' => (string)($row['description'] ?? '')]
			);
		}
		foreach ($this->getModuleTags() as $row) {
			$tag = (string)$row['tag'];
			$definitions[$tag] ??= $empty($tag);
			$definitions[$tag]['modules'][] = (string)$row['module'];
		}
		foreach ($this->getTagScopeAssignments() as $row) {
			$tag = (string)$row['tag'];
			$definitions[$tag] ??= $empty($tag);
			$definitions[$tag]['scopes'][] = (string)$row['scope'];
		}
		ksort($definitions, SORT_STRING);
		return $definitions;
	}

	public function getTags(?string $scope = null): array {
		$scope = $scope !== null ? trim($scope) : null;

		if ($scope === null || $scope === '') {
			return $this->fetchRows(
				'base3system_systagdesc',
				['tag', 'description', 'created', 'changed'],
				null,
				[['element' => $this->fld('base3system_systagdesc', 'tag'), 'direction' => 'ASC']]
			);
		}

		$rows = $this->fetchRows(
			'base3system_systagscope',
			['tag', 'scope'],
			$this->eq('base3system_systagscope', 'scope', $scope),
			[['element' => $this->fld('base3system_systagscope', 'tag'), 'direction' => 'ASC']]
		);

		$tags = $this->normalizeStrings(array_column($rows, 'tag'));
		if (empty($tags)) {
			return [];
		}

		return $this->fetchRows(
			'base3system_systagdesc',
			['tag', 'description', 'created', 'changed'],
			$this->in('base3system_systagdesc', 'tag', $tags),
			[['element' => $this->fld('base3system_systagdesc', 'tag'), 'direction' => 'ASC']]
		);
	}

	public function getModuleTags(?string $module = null): array {
		$module = $module !== null ? trim($module) : null;
		$where = null;
		if ($module !== null && $module !== '') {
			$where = $this->eq('base3system_sysmoduletag', 'module', $module);
		}

		return $this->fetchRows(
			'base3system_sysmoduletag',
			['module', 'tag'],
			$where,
			[
				['element' => $this->fld('base3system_sysmoduletag', 'module'), 'direction' => 'ASC'],
				['element' => $this->fld('base3system_sysmoduletag', 'tag'), 'direction' => 'ASC']
			]
		);
	}

	public function describeTag(string $tag, string $description): void {
		$this->withCatalogueWrite(
			function() use ($tag, $description): void {
			$tag = $this->requireString($tag, 'tag');
			$existing = $this->fetchRow(
				'base3system_systagdesc',
				['tag'],
				$this->eq(
					'base3system_systagdesc',
					'tag',
					$tag
				)
			);

			if ($existing) {
				$this->updateRows(
					'base3system_systagdesc',
					['description' => $description, 'changed' => $this->now()],
					$this->eq('base3system_systagdesc', 'tag', $tag),
					1
				);
				return;
			}

			$this->insertRow(
				'base3system_systagdesc',
				[
					'tag' => $tag,
					'description' => $description,
					'created' => $this->now(),
					'changed' => $this->now()
				],
				true
			);
		}
		);
	}

	public function assignTagToScope(string $tag, string $scope): void {
		$this->withCatalogueWrite(
			function() use ($tag, $scope): void {
			$this->insertRow(
				'base3system_systagscope',
				[
					'tag' => $this->requireString($tag, 'tag'),
					'scope' => $this->requireString($scope, 'scope')
				],
				true
			);
		}
		);
	}

	public function removeTagFromScope(string $tag, string $scope): void {
		$this->withCatalogueWrite(
			function() use ($tag, $scope): void {
			$this->deleteRows(
				'base3system_systagscope',
				$this->and(
					[
						$this->eq(
							'base3system_systagscope',
							'tag',
							$this->requireString(
								$tag,
								'tag'
							)
						),
						$this->eq(
							'base3system_systagscope',
							'scope',
							$this->requireString(
								$scope,
								'scope'
							)
						)
					]
				)
			);
		}
		);
	}

	public function assignTagToModule(string $tag, string $module): void {
		$this->withCatalogueWrite(
			function() use ($tag, $module): void {
			$this->insertRow(
				'base3system_sysmoduletag',
				[
					'tag' => $this->requireString($tag, 'tag'),
					'module' => $this->requireString($module, 'module')
				],
				true
			);
		}
		);
	}

	public function removeTagFromModule(string $tag, string $module): void {
		$this->withCatalogueWrite(
			function() use ($tag, $module): void {
			$this->deleteRows(
				'base3system_sysmoduletag',
				$this->and(
					[
						$this->eq(
							'base3system_sysmoduletag',
							'tag',
							$this->requireString(
								$tag,
								'tag'
							)
						),
						$this->eq(
							'base3system_sysmoduletag',
							'module',
							$this->requireString(
								$module,
								'module'
							)
						)
					]
				)
			);
		}
		);
	}

	public function updateScopeDescription(string $scope, string $description): void {
		$this->withCatalogueWrite(
			function() use ($scope, $description): void {
			$row = $this->getScope($scope);
			if (!$row || $row['scope'] !== $scope) throw new \InvalidArgumentException('Unknown exact scope.');
			$this->updateRows(
				'base3system_sysscope',
				[
					'description' => $description,
					'changed' => $this->now()
				],
				$this->eq(
					'base3system_sysscope',
					'scope',
					$scope
				),
				1
			);
		}
		);
	}

	public function deleteScopeDefinition(string $scope): void {
		$this->withCatalogueWrite(
			function() use ($scope): void {
			$row = $this->getScope($scope);
			if (!$row || $row['scope'] !== $scope) throw new \InvalidArgumentException('Unknown exact scope.');
			foreach ($this->getScopeModules($scope) as $assignment) $this->removeModuleFromScope(
				$assignment['module'],
				$scope
			);
			foreach ($this->getTagScopeAssignments() as $assignment) if ($assignment['scope'] === $scope) $this->removeTagFromScope(
				$assignment['tag'],
				$scope
			);
			$this->deleteRows(
				'base3system_sysscope',
				$this->eq(
					'base3system_sysscope',
					'scope',
					$scope
				),
				1
			);
		}
		);
	}

	public function deleteModuleDefinition(string $module): void {
		$this->withCatalogueWrite(
			function() use ($module): void {
			$row = $this->getModule($module);
			if (!$row || $row['module'] !== $module) throw new \InvalidArgumentException('Unknown exact module.');
			foreach ($this->getModuleTags($module) as $assignment) $this->removeTagFromModule(
				$assignment['tag'],
				$module
			);
			foreach ($this->getModuleScopes($module) as $assignment) $this->removeModuleFromScope(
				$module,
				$assignment['scope']
			);
			$this->deleteRows(
				'base3system_sysmodule',
				$this->eq(
					'base3system_sysmodule',
					'module',
					$module
				),
				1
			);
		}
		);
	}

	public function deleteUnusedSystemTag(string $tag): void {
		$this->withCatalogueWrite(
			function() use ($tag): void {
			$definition = $this->getSystemTagDefinitions()[$tag] ?? null;
			if (!$definition) throw new \InvalidArgumentException('Unknown exact structural tag.');
			if ($definition['modules'] || $this->fetchRow(
				'base3system_systag',
				['entry_id'],
				$this->eq(
					'base3system_systag',
					'tag',
					$tag
				)
			)) throw new \DomainException('System tag still in use.');
			foreach ($definition['scopes'] as $scope) $this->removeTagFromScope($tag, $scope);
			$this->deleteRows(
				'base3system_systagdesc',
				$this->eq(
					'base3system_systagdesc',
					'tag',
					$tag
				),
				1
			);
		}
		);
	}

	public function deleteUnusedType(int $typeId): void {
		$this->withCatalogueWrite(
			function() use ($typeId): void {
			if ($typeId <= 1 || !$this->getType($typeId)) throw new \InvalidArgumentException('Unknown or reserved native content type.');
			if ($this->fetchRow(
				Q::ENTRY,
				['id'],
				$this->eq(
					Q::ENTRY,
					'type_id',
					$typeId
				)
			) || $this->fetchRow(
				'base3system_sysmodule',
				['module'],
				$this->eq(
					'base3system_sysmodule',
					'type_id',
					$typeId
				)
			)) throw new \DomainException('Native type still in use.');
			$this->deleteRows(
				'base3system_systypedesc',
				$this->eq(
					'base3system_systypedesc',
					'type_id',
					$typeId
				)
			);
			$this->deleteRows('base3system_systype', $this->eq('base3system_systype', 'id', $typeId), 1);
		}
		);
	}

	public function replaceTypeDescriptions(int $typeId, array $descriptions): void {
		$this->withCatalogueWrite(
			function() use ($typeId, $descriptions): void {
			if ($typeId <= 1 || !$this->getType($typeId)) throw new \InvalidArgumentException('Unknown or reserved native content type.');
			$table = 'base3system_systypedesc';
			$old = array_column(
				$this->fetchRows(
					$table,
					[
						'lang_id',
						'name',
						'description'
					],
					$this->eq(
						$table,
						'type_id',
						$typeId
					)
				),
				null,
				'lang_id'
			);
			$new = array_column($descriptions, null, 'lang_id');
			if (count($new) !== count($descriptions)) throw new \InvalidArgumentException('Duplicate localized type description.');
			$languages = array_map(
				'intval',
				array_column(
					$this->fetchRows(
						'base3system_syslang',
						['id']
					),
					'id'
				)
			);
			foreach ($new as $lang => $row) {
				if (!is_int($lang) || $lang <= 0 || !is_string($row['name'] ?? null) || trim($row['name']) === '' || !is_string($row['description'] ?? null)) throw new \InvalidArgumentException('Invalid localized type description.');
				if (!in_array(
					$lang,
					$languages,
					true
				) && (!isset($old[$lang]) || $old[$lang]['name'] !== $row['name'] || $old[$lang]['description'] !== $row['description'])) throw new \InvalidArgumentException('Unknown native language ID.');
			}
			foreach (array_diff_key(
				$old,
				$new
			) as $lang => $row) $this->deleteRows(
				$table,
				$this->and(
					[
						$this->eq(
							$table,
							'type_id',
							$typeId
						),
						$this->eq(
							$table,
							'lang_id',
							$lang
						)
					]
				),
				1
			);
			foreach ($new as $lang => $row) {
				if (!isset($old[$lang])) $this->insertRow(
					$table,
					[
						'type_id' => $typeId,
						'lang_id' => $lang,
						'name' => $row['name'],
						'description' => $row['description']
					]
				);
				elseif ($old[$lang]['name'] !== $row['name'] || $old[$lang]['description'] !== $row['description']) $this->updateRows(
					$table,
					[
						'name' => $row['name'],
						'description' => $row['description']
					],
					$this->and(
						[
							$this->eq(
								$table,
								'type_id',
								$typeId
							),
							$this->eq(
								$table,
								'lang_id',
								$lang
							)
						]
					),
					1
				);
			}
		}
		);
	}

	private function requireId(mixed $id, string $name): int {
		$id = $this->normalizeId($id);
		if ($id === null) {
			throw new \InvalidArgumentException('Invalid ' . $name . ' id.');
		}

		return $id;
	}

	private function requireString(string $value, string $name): string {
		$value = trim($value);
		if ($value === '') {
			throw new \InvalidArgumentException('Missing ' . $name . '.');
		}

		return $value;
	}
}
