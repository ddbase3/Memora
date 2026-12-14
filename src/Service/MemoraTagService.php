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
 * https://base3.de
 * https://github.com/ddbase3/Memora
 **********************************************************************/

namespace Base3\Memora\Service;

use Base3\Memora\Api\IMemoraQueryService;
use Base3\Memora\Api\IMemoraSystemTagCatalog;
use Base3\ResourceFoundation\Api\IEntityDataService;
use Base3\ResourceFoundation\Api\IEntityTagService;

class MemoraTagService extends AbstractMemoraTableService implements IEntityTagService, IMemoraSystemTagCatalog {

	public function getTagScopeAssignments(): array {
		return $this->fetchRows('base3system_systagscope', ['tag', 'scope']);
	}

	public function getSystemTagDefinitions(): array {
		$definitions = [];
		$empty = static fn(string $tag): array => ['tag' => $tag, 'description' => null, 'modules' => [], 'scopes' => []];
		foreach ($this->getTags() as $row) {
			$tag = (string)$row['tag'];
			$definitions[$tag] = array_replace($empty($tag), ['description' => (string)($row['description'] ?? '')]);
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

	public function requireKnownSystemTags(array $tags): void {
		if ($tags === []) return;
		$definitions = $this->getSystemTagDefinitions();
		foreach ($tags as $tag) {
			if (!is_string($tag) || $tag === '' || trim($tag) !== $tag) throw new \InvalidArgumentException('Invalid structural tag.');
			if (isset($definitions[$tag])) continue;
			$rows = $this->entitydataservice->getEntries(['tag' => [$tag], 'archive' => 'all', 'ignoreprofile' => true, 'limitcount' => 1]);
			if (!$rows || !in_array($tag, $this->getEntryTags((int)$rows[0]['id']), true)) throw new \InvalidArgumentException('Unknown structural tag: ' . $tag);
		}
	}

	public function __construct(
		IMemoraQueryService $dataqueryservice,
		private readonly IEntityDataService $entitydataservice
	) {
		parent::__construct($dataqueryservice);
	}

	public function getEntryTags(int|string $entryId): array {
		$entryId = $this->requireId($entryId, 'entry');
		$rows = $this->fetchRows(
			'base3system_systag',
			['entry_id', 'tag'],
			$this->eq('base3system_systag', 'entry_id', $entryId),
			[['element' => $this->fld('base3system_systag', 'tag'), 'direction' => 'ASC']]
		);

		return $this->normalizeStrings(array_column($rows, 'tag'));
	}

	public function addEntryTags(int|string $entryId, array $tags): void {
		$tags = $this->normalizeStrings($tags);
		if (empty($tags)) {
			return;
		}

		$this->entitydataservice->updateEntry($entryId, ['addtags' => $tags]);
	}

	public function removeEntryTags(int|string $entryId, array $tags): void {
		$tags = $this->normalizeStrings($tags);
		if (empty($tags)) {
			return;
		}

		$this->entitydataservice->updateEntry($entryId, ['removetags' => $tags]);
	}

	public function replaceEntryTags(int|string $entryId, array $tags): void {
		$this->entitydataservice->updateEntry($entryId, [
			'replacetags' => $this->normalizeStrings($tags)
		]);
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
		$tag = $this->requireString($tag, 'tag');
		$existing = $this->fetchRow('base3system_systagdesc', ['tag'], $this->eq('base3system_systagdesc', 'tag', $tag));

		if ($existing) {
			$this->updateRows(
				'base3system_systagdesc',
				['description' => $description, 'changed' => $this->now()],
				$this->eq('base3system_systagdesc', 'tag', $tag),
				1
			);
			return;
		}

		$this->insertRow('base3system_systagdesc', [
			'tag' => $tag,
			'description' => $description,
			'created' => $this->now(),
			'changed' => $this->now()
		], true);
	}

	public function assignTagToScope(string $tag, string $scope): void {
		$this->insertRow('base3system_systagscope', [
			'tag' => $this->requireString($tag, 'tag'),
			'scope' => $this->requireString($scope, 'scope')
		], true);
	}

	public function removeTagFromScope(string $tag, string $scope): void {
		$this->deleteRows('base3system_systagscope', $this->and([
			$this->eq('base3system_systagscope', 'tag', $this->requireString($tag, 'tag')),
			$this->eq('base3system_systagscope', 'scope', $this->requireString($scope, 'scope'))
		]));
	}

	public function assignTagToModule(string $tag, string $module): void {
		$this->insertRow('base3system_sysmoduletag', [
			'tag' => $this->requireString($tag, 'tag'),
			'module' => $this->requireString($module, 'module')
		], true);
	}

	public function removeTagFromModule(string $tag, string $module): void {
		$this->deleteRows('base3system_sysmoduletag', $this->and([
			$this->eq('base3system_sysmoduletag', 'tag', $this->requireString($tag, 'tag')),
			$this->eq('base3system_sysmoduletag', 'module', $this->requireString($module, 'module'))
		]));
	}

	private function requireId(int|string $id, string $name): int {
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
