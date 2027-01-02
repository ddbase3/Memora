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

namespace Base3\Memora;

use Base3\CoreFoundation\Api\ICheck;
use Base3\CoreFoundation\Api\IClassMap;
use Base3\CoreFoundation\Api\IContainer;
use Base3\CoreFoundation\Api\IPlugin;
use Base3\CoreFoundation\Database\Api\IDatabase;
use Base3\CoreFoundation\Event\Api\IEventManager;
use Base3\CoreFoundation\State\Api\IStateStore;
use Base3\Memora\Service\MemoraSearchIndexService;
use Base3\Memora\Extension\AccessExtension;
use Base3\CoreFoundation\Configuration\Api\IConfiguration;
use Base3\CoreFoundation\Usermanager\Api\IUsermanager;
use Base3\DataHawk\Compiler\MysqlReportQueryCompiler;
use Base3\DataHawk\Service\DefaultReportQueryService;
use Base3\FileBridge\Local\LocalFileStorage;
use Base3\Memora\Api\IMemoraQueryCompiler;
use Base3\Memora\Api\IMemoraQuerySchemaProvider;
use Base3\Memora\Api\IMemoraQueryService;
use Base3\Memora\Api\IMemoraInventoryReader;
use Base3\ResourceFoundation\Api\IEntityInventoryReader;
use Base3\Memora\Api\IMemoraEntryReadService;
use Base3\ResourceFoundation\Api\IEntityReadService;
use Base3\Memora\Api\IMemoraEntryWriteService;
use Base3\ResourceFoundation\Api\IEntityTransactionalWriteService;
use Base3\Memora\Api\IMemoraTypeCatalog;
use Base3\ResourceFoundation\Api\IEntityTypeCatalog;
use Base3\Memora\Api\IMemoraStructureService;
use Base3\Memora\Api\IMemoraStructureAdministrationService;
use Base3\ResourceFoundation\Api\IEntityStructureAdministrationService;
use Base3\Memora\Api\IMemoraSystemTagCatalog;
use Base3\ResourceFoundation\Api\IEntitySystemTagCatalog;
use Base3\Memora\Api\IMemoraInventoryGrantReader;
use Base3\ResourceFoundation\Api\IEntityInventoryGrantReader;
use Base3\Memora\Api\IMemoraRoleResolver;
use Base3\ResourceFoundation\Api\IEntityReaderIdentity;
use Base3\Memora\Query\MemoraQuerySchemaProvider;
use Base3\Memora\Service\MemoraAuthorizationCatalogService;
use Base3\Memora\Service\MemoraEntryAuthorizationAdministrationService;
use Base3\Memora\Service\MemoraResourceAuthorizationService;
use Base3\CoreFoundation\Authorization\Api\IAuthorizationCatalogService;
use Base3\CoreFoundation\Authorization\Api\IAuthorizationService;
use Base3\Memora\Service\MemoraActivityService;
use Base3\Memora\Service\MemoraEntityDataService;
use Base3\Memora\Service\MemoraEntityFileService;
use Base3\Memora\Service\MemoraMetadataService;
use Base3\Memora\Service\MetadataTypeCatalog;
use Base3\Memora\Api\IMemoraMetadataTypes;
use Base3\Memora\Service\MemoraProfileService;
use Base3\Memora\Service\MemoraQueryServiceAdapter;
use Base3\Memora\Service\MemoraAccountService;
use Base3\Memora\Service\MemoraRelationService;
use Base3\Memora\Service\MemoraRoleResolver;
use Base3\Memora\Service\MemoraStructureService;
use Base3\Memora\Service\MemoraStructureAdministrationService;
use Base3\Memora\Service\MemoraTagService;
use Base3\Memora\Service\MemoraUserDataService;
use Base3\ResourceFoundation\Api\IEntityActivityService;
use Base3\ResourceFoundation\Api\IEntityDataService;
use Base3\ResourceFoundation\Api\IEntityFileService;
use Base3\ResourceFoundation\Api\IEntityMetadataService;
use Base3\ResourceFoundation\Api\IEntityProfileService;
use Base3\ResourceFoundation\Api\IEntityRelationService;
use Base3\ResourceFoundation\Api\IEntityStructureService;
use Base3\ResourceFoundation\Api\IEntityTagService;
use Base3\ResourceFoundation\Api\IEntityUserDataService;
use Base3\ResourceFoundation\Api\IFileStorage;

class MemoraPlugin implements IPlugin, ICheck {

	public function __construct(private readonly IContainer $container) {}

	public static function getName(): string {
		return "memoraplugin";
	}

	public function init() {
		$this->container

			->set(self::getName(), $this, IContainer::SHARED)

			->set(
				MemoraSearchIndexService::class,
				fn($c) => new MemoraSearchIndexService(
					$c->get(IDatabase::class),
					$c->get(IStateStore::class)
				),
				IContainer::SHARED | IContainer::NOOVERWRITE
			)

			->set(
				AccessExtension::class,
				fn($c) => new AccessExtension(
					$c->get(IUsermanager::class),
					$c->get(IMemoraRoleResolver::class),
					$c->get(IAuthorizationService::class)
				),
				IContainer::SHARED | IContainer::NOOVERWRITE
			)

			->set(
				IMemoraQuerySchemaProvider::class,
				fn($c) => new MemoraQuerySchemaProvider,
				IContainer::SHARED
			)

			->set(
				IMemoraQueryCompiler::class,
				fn($c) => new MysqlReportQueryCompiler(
					$c->get(IMemoraQuerySchemaProvider::class)
				),
				IContainer::SHARED
			)

			->set(
				IMemoraQueryService::class,
				fn($c) => new MemoraQueryServiceAdapter(
					new DefaultReportQueryService(
						$c->get(IMemoraQuerySchemaProvider::class),
						$c->get(IMemoraQueryCompiler::class),
						$c
					)
				),
				IContainer::SHARED
			)

			->set(
				MemoraAccountService::class,
				fn($c) => new MemoraAccountService($c->get(IMemoraQueryService::class)),
				IContainer::SHARED | IContainer::NOOVERWRITE
			)

			->set(
				IMemoraRoleResolver::class,
				fn($c) => new MemoraRoleResolver(
					$c->get(IMemoraQueryService::class),
					$c->get(IUsermanager::class)
				),
				IContainer::SHARED | IContainer::NOOVERWRITE
			)
			->set(
				IEntityReaderIdentity::class,
				IMemoraRoleResolver::class,
				IContainer::ALIAS | IContainer::NOOVERWRITE
			)

			->set(
				IEntityProfileService::class,
				fn($c) => new MemoraProfileService(
					$c->get(IMemoraQueryService::class),
					$c->get(IUsermanager::class)
				),
				IContainer::SHARED | IContainer::NOOVERWRITE
			)

			->set(
				IEntityDataService::class,
				fn($c) => new MemoraEntityDataService(
					$c->get(IMemoraQueryService::class),
					$c->get(IClassMap::class),
					$c->get(IEntityProfileService::class),
					$c->get(IEventManager::class),
					$c->get(IMemoraStructureService::class)
				),
				IContainer::SHARED | IContainer::NOOVERWRITE
			)

			->set(
				IMemoraInventoryReader::class,
				IEntityDataService::class,
				IContainer::ALIAS | IContainer::NOOVERWRITE
			)
			->set(
				IEntityInventoryReader::class,
				IEntityDataService::class,
				IContainer::ALIAS | IContainer::NOOVERWRITE
			)
			->set(
				IMemoraEntryReadService::class,
				IEntityDataService::class,
				IContainer::ALIAS | IContainer::NOOVERWRITE
			)
			->set(
				IEntityReadService::class,
				IEntityDataService::class,
				IContainer::ALIAS | IContainer::NOOVERWRITE
			)
			->set(
				IMemoraEntryWriteService::class,
				IEntityDataService::class,
				IContainer::ALIAS | IContainer::NOOVERWRITE
			)
			->set(
				IEntityTransactionalWriteService::class,
				IEntityDataService::class,
				IContainer::ALIAS | IContainer::NOOVERWRITE
			)

			->set(
				IEntityFileService::class,
				fn($c) => new MemoraEntityFileService(
					$c->get(IMemoraEntryWriteService::class),
					$c->get(IFileStorage::class),
					$c->get(IMemoraQueryService::class)
				),
				IContainer::SHARED | IContainer::NOOVERWRITE
			)

			->set(
				IAuthorizationCatalogService::class,
				fn($c) => new MemoraAuthorizationCatalogService(
					$c->get(IMemoraQueryService::class),
					$c->get(IMemoraRoleResolver::class),
					$c->get(IAuthorizationService::class)
				),
				IContainer::SHARED | IContainer::NOOVERWRITE
			)

			->set(
				MemoraResourceAuthorizationService::class,
				fn($c) => new MemoraResourceAuthorizationService(
					$c->get(IEntityDataService::class),
					$c->get(IUsermanager::class)
				),
				IContainer::SHARED
			)

			->set(
				MemoraEntryAuthorizationAdministrationService::class,
				fn($c) => new MemoraEntryAuthorizationAdministrationService(
					$c->get(IMemoraQueryService::class),
					$c->get(IMemoraEntryWriteService::class)
				),
				IContainer::SHARED
			)

			->set(
				IMemoraInventoryGrantReader::class,
				MemoraEntryAuthorizationAdministrationService::class,
				IContainer::ALIAS | IContainer::NOOVERWRITE
			)
			->set(
				IEntityInventoryGrantReader::class,
				MemoraEntryAuthorizationAdministrationService::class,
				IContainer::ALIAS | IContainer::NOOVERWRITE
			)

			->set(
				IEntityRelationService::class,
				fn($c) => new MemoraRelationService(
					$c->get(IMemoraQueryService::class),
					$c->get(IEntityDataService::class)
				),
				IContainer::SHARED | IContainer::NOOVERWRITE
			)

			->set(
				IMemoraMetadataTypes::class,
				fn($c) => new MetadataTypeCatalog($c->get(IClassMap::class)),
				IContainer::SHARED | IContainer::NOOVERWRITE
			)

			->set(
				IEntityMetadataService::class,
				fn($c) => new MemoraMetadataService(
					$c->get(IMemoraQueryService::class),
					$c->get(IEntityDataService::class),
					$c->get(IMemoraMetadataTypes::class),
					$c->get(IAuthorizationService::class)
				),
				IContainer::SHARED | IContainer::NOOVERWRITE
			)

			->set(
				IEntityTagService::class,
				fn($c) => new MemoraTagService(
					$c->get(IMemoraQueryService::class),
					$c->get(IEntityDataService::class),
					$c->get(IMemoraStructureService::class)
				),
				IContainer::SHARED | IContainer::NOOVERWRITE
			)

			->set(
				IEntityStructureService::class,
				fn($c) => new MemoraStructureService(
					$c->get(IMemoraQueryService::class)
				),
				IContainer::SHARED | IContainer::NOOVERWRITE
			)

			->set(
				IMemoraStructureService::class,
				IEntityStructureService::class,
				IContainer::ALIAS | IContainer::NOOVERWRITE
			)
			->set(
				IMemoraStructureAdministrationService::class,
				fn($c) => new MemoraStructureAdministrationService(
					$c->get(IMemoraQueryService::class),
					$c->get(IMemoraStructureService::class),
					$c->get(IAuthorizationService::class),
					$c->get(IUsermanager::class)
				),
				IContainer::SHARED | IContainer::NOOVERWRITE
			)
			->set(
				IEntityStructureAdministrationService::class,
				IMemoraStructureAdministrationService::class,
				IContainer::ALIAS | IContainer::NOOVERWRITE
			)
			->set(
				IMemoraTypeCatalog::class,
				IEntityStructureService::class,
				IContainer::ALIAS | IContainer::NOOVERWRITE
			)
			->set(
				IEntityTypeCatalog::class,
				IEntityStructureService::class,
				IContainer::ALIAS | IContainer::NOOVERWRITE
			)
			->set(
				IMemoraSystemTagCatalog::class,
				IEntityTagService::class,
				IContainer::ALIAS | IContainer::NOOVERWRITE
			)
			->set(
				IEntitySystemTagCatalog::class,
				IEntityTagService::class,
				IContainer::ALIAS | IContainer::NOOVERWRITE
			)

			->set(
				IEntityActivityService::class,
				fn($c) => new MemoraActivityService(
					$c->get(IMemoraQueryService::class),
					$c->get(IUsermanager::class),
					$c->get(IMemoraEntryWriteService::class),
					$c->get(IAuthorizationService::class)
				),
				IContainer::SHARED | IContainer::NOOVERWRITE
			)

			->set(
				IEntityUserDataService::class,
				fn($c) => new MemoraUserDataService(
					$c->get(IMemoraQueryService::class),
					$c->get(IUsermanager::class),
					$c->get(IMemoraEntryWriteService::class)
				),
				IContainer::SHARED | IContainer::NOOVERWRITE
			)

			->set(
				IFileStorage::class,
				fn($c) => new LocalFileStorage(
					$c->get(IConfiguration::class)
				),
				IContainer::SHARED | IContainer::NOOVERWRITE
			);
	}

	public function checkDependencies() {
		return array(
			'resourcefoundationplugin_installed' => $this->container->get('resourcefoundationplugin') ? 'Ok' : 'resourcefoundationplugin not installed',
			'datahawkplugin_installed' => $this->container->get('datahawkplugin') ? 'Ok' : 'datahawkplugin not installed'
		);
	}
}
