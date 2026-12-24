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
 * Registered native type descriptions, not an alternative type registry.
 */
interface IMemoraTypeCatalog {
	/**
	 * @return array<int,array{type_id:int|string,lang_id:int|string,name:string,description:string|null}> Installed localized type descriptions. No writes.
	 */
	public function getTypeDescriptions(): array;
}
