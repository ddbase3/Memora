<?php declare(strict_types=1);

namespace Base3\Memora\Api;

/** Registered native type descriptions, not an alternative type registry. */
interface IMemoraTypeCatalog {
	/** @return array<int,array{type_id:int|string,lang_id:int|string,name:string,description:string|null}> Installed localized type descriptions. No writes. */
	public function getTypeDescriptions(): array;
}
