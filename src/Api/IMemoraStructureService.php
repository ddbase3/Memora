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

use Base3\ResourceFoundation\Api\IEntityStructureService;

/**
 * Native structure primitives of the existing Memora structure owner.
 * Entry-specific tags remain IEntityTagService responsibilities. Its structural
 * methods delegate to this owner. As with the existing ResourceFoundation
 * primitives, callers must have established the appropriate operation authority.
 * The combined user-facing administration boundary is IMemoraStructureAdministrationService;
 * these additional primitives are not exposed by the legacy microservices.
 */
interface IMemoraStructureService extends IEntityStructureService, IMemoraTypeCatalog {


	/**
	 * Acquires shared native definition-row locks before entry writes, within the
	 * existing DataHawk transaction. No new lock records or revision store.
	 * @return void
	 * @throws \Throwable On a missing transaction or failed query.
	 */
	public function lockDefinitionsForEntryWrite(): void;

	/**
	 * @return array<int,array{tag:string,scope:string}> Existing structural assignments.
	 */
	public function getTagScopeAssignments(): array;

	/**
	 * @return array<string,array{tag:string,description:?string,modules:array,scopes:array}> Existing tag definitions and structural assignments.
	 */
	public function getSystemTagDefinitions(): array;

	/**
	 * @param ?string $scope Exact scope, or null for all descriptions. @return array Native description rows.
	 */
	public function getTags(?string $scope = null): array;

	/**
	 * @param ?string $module Exact module, or null for all assignments. @return array Native module/tag rows.
	 */
	public function getModuleTags(?string $module = null): array;

	/**
	 * @param string $tag Native tag name. @param string $description Meaning. @return void Creates or updates the existing definition.
	 */
	public function describeTag(string $tag, string $description): void;

	/**
	 * @param string $tag Native tag. @param string $scope Native scope. @return void Adds the existing structural assignment.
	 */
	public function assignTagToScope(string $tag, string $scope): void;

	/**
	 * @param string $tag Native tag. @param string $scope Native scope. @return void Removes the existing structural assignment.
	 */
	public function removeTagFromScope(string $tag, string $scope): void;

	/**
	 * @param string $tag Native tag. @param string $module Native module. @return void Adds a required module tag, not an entry tag.
	 */
	public function assignTagToModule(string $tag, string $module): void;

	/**
	 * @param string $tag Native tag. @param string $module Native module. @return void Removes the required module tag.
	 */
	public function removeTagFromModule(string $tag, string $module): void;

	/**
	 * Native exclusive definition transaction, shared by existing structure
	 * mutation callers and the authorized administrative capability.
	 * @param callable():mixed $operation Trusted synchronous native operation.
	 * @return mixed The result after commit (or inside the enclosing native transaction).
	 * @throws \Throwable On any failed native operation or transaction.
	 */
	public function withCatalogueWrite(callable $operation): mixed;

	/**
	 * @param string $scope Exact existing scope. @param string $description New meaning. @return void @throws \InvalidArgumentException Unknown scope.
	 */
	public function updateScopeDescription(string $scope, string $description): void;

	/**
	 * @param string $scope Exact existing scope. @return void Deletes only scope definition and assignments. @throws \InvalidArgumentException Unknown scope.
	 */
	public function deleteScopeDefinition(string $scope): void;

	/**
	 * @param string $module Exact existing module. @return void Deletes only module definition and assignments. @throws \InvalidArgumentException Unknown module.
	 */
	public function deleteModuleDefinition(string $module): void;

	/**
	 * @param string $tag Exact structural tag. @return void Deletes unused definition and scope assignments. @throws \DomainException If used by entries or modules.
	 */
	public function deleteUnusedSystemTag(string $tag): void;

	/**
	 * @param int $typeId Existing non-reserved type. @return void Deregisters only the unused type and descriptions, never its physical table. @throws \DomainException If referenced.
	 */
	public function deleteUnusedType(int $typeId): void;

	/**
	 * @param int $typeId Native non-reserved content type. @param array $descriptions Complete desired native language/name/description list. @return void Atomic replacement of descriptions only. @throws \InvalidArgumentException Invalid language or type.
	 */
	public function replaceTypeDescriptions(int $typeId, array $descriptions): void;
}
