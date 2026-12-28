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

use Base3\ResourceFoundation\Event\EntryChangedEvent;

/**
 * @deprecated Subscribe to the shared entry change contract for new integrations.
 * Retains the native concrete event identity for existing subscribers.
 */
final class MemoraEntryChangedEvent extends EntryChangedEvent {

	public function __construct(string $operation, int $entryId, array $relatedEntryIds = []) {
		parent::__construct('xrm', $operation, $entryId, $relatedEntryIds);
	}
}
