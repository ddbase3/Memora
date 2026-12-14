<?php declare(strict_types=1);

namespace Base3\Memora\Api;

/** Native structural system-tag definitions. Entry objects of type tag are not system tags. */
interface IMemoraSystemTagCatalog {
	/** @return array<int,array{tag:string,scope:string}> All explicit tag-to-scope assignments. No entry contents or grants. */
	public function getTagScopeAssignments(): array;
}
