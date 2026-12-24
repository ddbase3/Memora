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

namespace Base3\Memora\Event;

/**
 * A committed native entry change, including peers whose relations changed.
 */
final class MemoraEntryChangedEvent {

	/**
	 * @var list<int> Positive native IDs, including the primary entry.
	 */
	public readonly array $entryIds;

	/**
	 * @param string $operation created, updated or deleted (primary entry only).
	 * @param int $entryId Primary native entry ID.
	 * @param list<int> $relatedEntryIds Affected relation peers, not their content.
	 * @throws \InvalidArgumentException Invalid operation or native identity.
	 */
	public function __construct(
		public readonly string $operation,
		public readonly int $entryId,
		array $relatedEntryIds = []
	) {
		if (!in_array(
			$operation,
			[
				'created',
				'updated',
				'deleted'
			],
			true
		)) throw new \InvalidArgumentException('Invalid entry event operation.');
		$ids = [$entryId, ...$relatedEntryIds];
		foreach ($ids as $id) {
			if (!is_int($id) || $id <= 0) throw new \InvalidArgumentException('Invalid entry event identity.');
		}
		$this->entryIds = array_values(array_unique($ids));
	}
}
