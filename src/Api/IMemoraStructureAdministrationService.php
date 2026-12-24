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
 * Authorized, combined native structure administration; no independent storage or ACL.
 */
interface IMemoraStructureAdministrationService {

	public const MUTATIONS = [
		'scope_create',
		'scope_update',
		'scope_delete',
		'module_create',
		'module_update',
		'module_delete',
		'system_tag_create',
		'system_tag_update',
		'system_tag_delete',
		'type_create',
		'type_update',
		'type_describe',
		'type_delete'
	];

	/**
	 * Lists native language identities and unregistered compatible payload schema
	 * definitions, without exposing arbitrary tables or editing a physical schema.
	 * @return array{languages:array,prepared_types:array}
	 * @throws \DomainException If the current actor is not authorized.
	 * @throws \Throwable If catalogue retrieval fails.
	 */
	public function getStructureOptions(): array;

	/**
	 * Read-only bounded structural diagnosis. Reports exact native inconsistencies
	 * and advisory findings separately; no entry details or ACL data are returned.
	 * @param array $options area, optional scope, include_overlap, limit and offset.
	 * @return array{items:array,total:int,limit:int,offset:int,has_more:bool,next_offset:?int}
	 * @throws \DomainException If the current actor is not authorized.
	 * @throws \InvalidArgumentException For an invalid selection.
	 * @throws \Throwable On incomplete or failed native reads.
	 */
	public function checkStructure(array $options = []): array;

	/**
	 * Validates and prepares one native combined mutation without changing data.
	 * All impact counts cover native entries including archived and private entries;
	 * only an authorized administrator receives aggregate counts, never entry IDs.
	 * The fingerprint binds the actor, arguments, native definitions and actual
	 * membership sets; it is not a persisted revision. Blockers prevent execution.
	 * @param string $operation One of MUTATIONS.
	 * @param array $arguments Exact operation fields (see MissionBayXrm contracts).
	 * @return array{operation:string,kind:string,identifier:string,actor:array,before:?array,after:?array,impact:array,blockers:array,fingerprint:string}
	 * @throws \DomainException If the current actor is not authorized.
	 * @throws \InvalidArgumentException For malformed arguments or references.
	 * @throws \Throwable On failed native analysis.
	 */
	public function prepareStructureMutation(string $operation, array $arguments): array;

	/**
	 * Rechecks native authorization and the exact prepared mutation inside the
	 * existing exclusive catalogue transaction, executes through native methods,
	 * and verifies the intended definitions before committing. Never edits entry
	 * contents or drops tables. No automatic retry of stale/failed commits.
	 * @param string $operation One of MUTATIONS.
	 * @param array $arguments The approved arguments, unchanged.
	 * @param string $fingerprint Fingerprint returned by prepareStructureMutation.
	 * @return array{operation:string,kind:string,identifier:string,outcome:string,definition:?array,impact:array}
	 * @throws \DomainException On a denied or stale operation or a dependency blocker.
	 * @throws \InvalidArgumentException For invalid arguments.
	 * @throws \Throwable On mutation failure; the native transaction rolls back.
	 */
	public function commitStructureMutation(string $operation, array $arguments, string $fingerprint): array;
}
