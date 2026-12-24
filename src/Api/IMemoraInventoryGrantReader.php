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

namespace Base3\Memora\Api;

use Base3\CoreFoundation\Authorization\Dto\AuthorizationGrant;

/**
 * Internal read-only snapshot of the native direct entry ACL for index maintenance.
 */
interface IMemoraInventoryGrantReader {

	/**
	 * Reads native user and group grants without changing them. This is a storage
	 * snapshot for the background inventory, not a caller authorization decision.
	 * Do not expose it as an interactive ACL administration or agent operation.
	 * @param int $entryId Positive native entry ID.
	 * @return AuthorizationGrant[] Native direct grants, not editable by this API.
	 * @throws \Throwable On invalid identity or failed native grant read.
	 * @sideEffect Read-only native storage access.
	 */
	public function getInventoryGrants(int $entryId): array;
}
