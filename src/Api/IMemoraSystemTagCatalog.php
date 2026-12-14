<?php declare(strict_types=1);

namespace Base3\Memora\Api;

/** Native structural system-tag definitions. Entry objects of type tag are not system tags. */
interface IMemoraSystemTagCatalog {
	/** @return array<int,array{tag:string,scope:string}> All explicit tag-to-scope assignments. No entry contents or grants. */
	public function getTagScopeAssignments(): array;
	/**
	 * Returns definitions and explicit structural assignments, including tags without descriptions.
	 * @return array<string,array{tag:string,description:?string,modules:array,scopes:array}>
	 */
	public function getSystemTagDefinitions(): array;

	/**
	 * Validates exact existing structural tags, including undescribed tags on readable entries.
	 * @param string[] $tags Exact native tag names.
	 * @return void
	 * @throws \InvalidArgumentException For an unknown tag.
	 */
	public function requireKnownSystemTags(array $tags): void;
}
