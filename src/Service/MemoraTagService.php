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
use Base3\Memora\Api\IMemoraSystemTagCatalog;
use Base3\ResourceFoundation\Api\IEntityDataService;
use Base3\ResourceFoundation\Api\IEntityTagService;

class MemoraTagService extends AbstractMemoraTableService implements IEntityTagService, IMemoraSystemTagCatalog {

	public function getTagScopeAssignments(): array {
		return $this->structure->getTagScopeAssignments();
	}

	public function getSystemTagDefinitions(): array {
		return $this->structure->getSystemTagDefinitions();
	}

	public function requireKnownSystemTags(array $tags): void {
		if ($tags === []) return;
		$definitions = $this->getSystemTagDefinitions();
		foreach ($tags as $tag) {
			if (!is_string($tag) || $tag === '' || trim($tag) !== $tag) throw new \InvalidArgumentException('Invalid structural tag.');
			if (isset($definitions[$tag])) continue;
			$rows = $this->entitydataservice->getEntries(
				[
					'tag' => [$tag],
					'archive' => 'all',
					'ignoreprofile' => true,
					'limitcount' => 1
				]
			);
			if (!$rows || !in_array(
				$tag,
				$this->getEntryTags((int)$rows[0]['id']),
				true
			)) throw new \InvalidArgumentException('Unknown structural tag: ' . $tag);
		}
	}

	public function __construct(
		IMemoraQueryService $dataqueryservice,
		private readonly IEntityDataService $entitydataservice,
		private readonly IMemoraStructureService $structure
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
		$this->entitydataservice->updateEntry(
			$entryId,
			[
				'replacetags' => $this->normalizeStrings($tags)
			]
		);
	}

	public function getTags(?string $scope = null): array {
		return $this->structure->getTags($scope);
	}

	public function getModuleTags(?string $module = null): array {
		return $this->structure->getModuleTags($module);
	}

	public function describeTag(string $tag, string $description): void {
		$this->structure->describeTag($tag, $description);
	}

	public function assignTagToScope(string $tag, string $scope): void {
		$this->structure->assignTagToScope($tag, $scope);
	}

	public function removeTagFromScope(string $tag, string $scope): void {
		$this->structure->removeTagFromScope($tag, $scope);
	}

	public function assignTagToModule(string $tag, string $module): void {
		$this->structure->assignTagToModule($tag, $module);
	}

	public function removeTagFromModule(string $tag, string $module): void {
		$this->structure->removeTagFromModule($tag, $module);
	}

	private function requireId(int|string $id, string $name): int {
		$id = $this->normalizeId($id);
		if ($id === null) {
			throw new \InvalidArgumentException('Invalid ' . $name . ' id.');
		}

		return $id;
	}

}
