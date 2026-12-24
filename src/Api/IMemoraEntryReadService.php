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
 * Bounded, actor-scoped entry queries on the native Memora data service.
 * These operations accept domain criteria, not DataHawk expressions or SQL.
 * They use the ordinary native access extensions, never the inventory reader.
 * See README.md for the criteria, projection and result contracts.
 */
interface IMemoraEntryReadService {

	/**
	 * @param array $criteria Validated domain criteria (including nested related criteria).
	 * @param array $include Requested sections: data, system_tags, metadata, access.
	 * @param array $order Ordered field/direction pairs.
	 * @param int $limit Page size, 1..100.
	 * @param int $offset Nonnegative offset in the stable ordering.
	 * @param bool $includeCount Include the count before pagination.
	 * @param string[]|null $fields Exact result projection, or null for the existing full record shape with include sections. When provided, include must be empty. entry_id, entry_uuid and type are always present; other fields are present only if selected. data.FIELD and metadata.KEY select only those keys (null when absent or unavailable for a particular row). Whole sections and individual fields of the same section cannot be combined.
	 * @return array{items:array,total:?int,limit:int,offset:int,has_more:bool,next_offset:?int}
	 * @throws \InvalidArgumentException Unsupported or invalid criteria/projection/order.
	 * @throws \RuntimeException Database or result failure; never report failure as no matches.
	 * No writes, persistent state or profile changes.
	 */
	public function searchReadEntries(
		array $criteria,
		array $include,
		array $order,
		int $limit,
		int $offset,
		bool $includeCount = false,
		?array $fields = null
	): array;

	/**
	 * @param array $criteria Same criteria as search. @return int Distinct readable entries before pagination. @throws \InvalidArgumentException Invalid criteria.
	 */
	public function countReadEntries(array $criteria): int;

	/**
	 * @param array $criteria Same criteria as search.
	 * @param array $groupBy Up to two fields; system_tag or metadata_key may be the sole grouping.
	 * @param string $operation count, sum, min, max or avg.
	 * @param string|null $field Numeric field for operations other than count.
	 * @param int $limit Group page size, 1..100.
	 * @param int $offset Group page offset.
	 * @return array{items:array,limit:int,offset:int,has_more:bool,next_offset:?int}
	 * @throws \InvalidArgumentException Invalid fields or operation. No hidden entries contribute.
	 */
	public function aggregateReadEntries(
		array $criteria,
		array $groupBy,
		string $operation,
		?string $field,
		int $limit,
		int $offset
	): array;

	/**
	 * @param string $type Registered type alias. @return array Field descriptors for the permitted typed payload. @throws \InvalidArgumentException Unknown type.
	 */
	public function getReadFields(string $type): array;
}
