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

use Base3\ResourceFoundation\Api\IEntityDataService;

/**
 * Native entry write transaction and schema capability of the existing entity data service.
 */
interface IMemoraEntryWriteService extends IEntityDataService {

	/**
	 * Acquires shared native type-definition locks, then locks existing entry rows in ascending native ID order and executes the operation in the existing DataHawk transaction.
	 * Nested native writes join the same scope. The caller still needs native authorization for each operation.
	 * @param int[] $entryIds Existing entries participating in the operation; empty for a new independent entry.
	 * @param callable():mixed $operation Synchronous server-side operation, never untrusted program code.
	 * @return mixed Work result; outer callers receive it after commit.
	 * @throws \InvalidArgumentException Invalid IDs.
	 * @throws \RuntimeException Missing entry or failed transaction.
	 */
	public function withWriteTransaction(array $entryIds, callable $operation): mixed;

	/**
	 * Describes the registered, agent-writable typed fields; excludes identities, sensitive and storage-managed fields.
	 * Required/nullable reflect the registered schema, not a second schema registry.
	 * @param string $type Exact registered type alias.
	 * @return array<int,array{field:string,type:string,description:string,nullable:bool,required:bool}>
	 * @throws \InvalidArgumentException Unknown type.
	 */
	public function getWriteFields(string $type): array;
}
