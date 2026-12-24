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

namespace Base3\Memora\CreateExtension;

use Base3\CoreFoundation\Api\ISortable;
use Base3\Memora\Api\IMemoraCreateExtension;
use Base3\Memora\Api\IMemoraQueryService;
use Base3\Memora\Api\IMemoraSystemTagCatalog;
use Base3\Memora\Query\EntryQueryExpression as Q;

class CreateTagsCreateExtension implements IMemoraCreateExtension, ISortable {

	public function __construct(
		private readonly IMemoraQueryService $dataqueryservice,
		private readonly IMemoraSystemTagCatalog $tagCatalog
	) {}

	public function isApplicable(array $entry): bool {
		return !empty($entry['tags']) && is_array($entry['tags']);
	}

	public function beforeCreate(array &$entry, array &$context): void {
		if (!isset($entry['tags']) || !is_array($entry['tags'])) return;

		$tags = [];
		foreach ($entry['tags'] as $tag) {
			if (!is_string($tag)) continue;
			$tag = trim($tag);
			if ($tag === '') continue;
			$tags[$tag] = true;
		}

		$entry['tags'] = array_keys($tags);
		if (!empty($entry['existing_tags_only'])) $this->tagCatalog->requireKnownSystemTags($entry['tags']);
	}

	public function create(array $entry, array &$context): void {
		if (empty($context['entry_id'])) {
			throw new \RuntimeException("Missing context['entry_id']. Ensure CreateBaseEntryCreateExtension ran first.");
		}

		$tags = $entry['tags'] ?? [];
		if (!is_array($tags) || empty($tags)) return;

		$missingTags = !empty($entry['existing_tags_only']) ? [] : array_values(
			array_diff(
				$tags,
				$this->loadExistingTagDescriptions($tags)
			)
		);

		if (!empty($missingTags)) {
			$now = date('Y-m-d H:i:s');
			$tagdescValues = [];

			foreach ($missingTags as $tag) {
				$tagdescValues[] = [
					'tag' => $tag,
					'description' => $tag,
					'created' => $now,
					'changed' => $now
				];
			}

			$context['transaction_queries'][] = [
				'type' => 'insert',
				'table' => 'base3system_systagdesc',
				'values' => $tagdescValues
			];
		}

		$tagValues = [];
		foreach ($tags as $tag) {
			if (!is_string($tag) || $tag === '') continue;
			$tagValues[] = [
				'entry_id' => (int)$context['entry_id'],
				'tag' => $tag
			];
		}

		if (empty($tagValues)) return;

		$context['transaction_queries'][] = [
			'type' => 'insert',
			'table' => 'base3system_systag',
			'values' => $tagValues
		];
	}

	public function afterCreate(array $entry, array &$context): void {}

	public function getPriority(): int {
		return 400;
	}

	private function loadExistingTagDescriptions(array $tags): array {
		$tags = array_values(
			array_unique(
				array_filter(
					array_map(
						static fn($tag): string => trim((string)$tag),
						$tags
					),
					static fn(string $tag): bool => $tag !== ''
				)
			)
		);

		if (empty($tags)) {
			return [];
		}

		$result = $this->dataqueryservice->executeQuery(
			[
				'type' => 'select',
				'table' => 'base3system_systagdesc',
				'fields' => [
					[
						'element' => [
							'type' => 'fld',
							'table' => 'base3system_systagdesc',
							'field' => 'tag'
						],
						'alias' => 'tag'
					]
				],
				'where' => Q::textIn(Q::field('base3system_systagdesc', 'tag'), $tags)
			]
		);

		$existing = [];
		foreach (($result->rows ?? []) as $row) {
			if (empty($row['tag'])) continue;
			$existing[(string)$row['tag']] = true;
		}

		return array_keys($existing);
	}
}
