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

/**
 * Server-internal native inventory snapshots for background index maintenance.
 * Unlike interactive entity queries, these fixed read operations are independent
 * of the current user's profile and ACL. They are not an authorization decision,
 * must not be exposed through a request or agent tool, and grant no user rights.
 * The indexing integration must preserve the native ACL and authorize retrieval.
 */
interface IMemoraInventoryReader {

	/**
	 * Lists a complete bounded page of local content entries, including archived entries.
	 * Native XRM reference placeholders (type_id = 1) are excluded before pagination.
	 * @param int $afterId Exclusive nonnegative native ID cursor.
	 * @param int $limit Positive maximum page size.
	 * @param string[]|null $types Native type aliases restricted before the page limit.
	 * Null means all types; an empty list explicitly selects none.
	 * @return array[] Native entry identity and type rows, in ascending ID order.
	 * @throws \Throwable On invalid input or failed query; never return an empty failed page.
	 * @sideEffect Read-only native storage access.
	 */
	public function getInventoryEntries(int $afterId, int $limit, ?array $types = null): array;

	/**
	 * Reads the current native entry, without applying interactive user visibility.
	 * @param int $id Positive native entry ID.
	 * @param bool $withPayload Whether to include the native data and name.
	 * @return array|null Current local content entry, or null if absent or a native
	 * reference placeholder (type_id = 1), which has no local content to index.
	 * @throws \Throwable On invalid input or read failure.
	 * @sideEffect Read-only native storage access.
	 */
	public function getInventoryEntry(int $id, bool $withPayload = false): ?array;

	/**
	 * Resolves existing native entries by exact IDs for relation metadata.
	 * Includes reference placeholders (type_id = 1) to preserve their UUIDs.
	 * @param int[] $ids Positive native IDs; empty list returns an empty result.
	 * @return array[] Native identity and type rows for the requested IDs.
	 * @throws \Throwable On invalid input or read failure.
	 * @sideEffect Read-only native storage access.
	 */
	public function getInventoryEntriesByIds(array $ids): array;
}
