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

namespace Base3\Memora\Test\Display;

use Base3\CoreFoundation\Api\IAssetResolver;
use Base3\CoreFoundation\Api\IClassMap;
use Base3\CoreFoundation\Api\IMvcView;
use Base3\CoreFoundation\Api\IRequest;
use Base3\CoreFoundation\Authorization\Api\IAuthorizationService;
use Base3\CoreFoundation\Authorization\Dto\AuthorizationDecision;
use Base3\CoreFoundation\Authorization\Dto\AuthorizationRequest;
use Base3\CoreFoundation\LinkTarget\Api\ILinkTargetService;
use Base3\CoreFoundation\Translation\Api\ITranslation;
use Base3\Memora\Display\CrmEntriesDisplay;
use Base3\Memora\SettingsTab\CrmentriesSettingsTab;
use Base3\ResourceFoundation\Api\IEntityActivityService;
use Base3\ResourceFoundation\Api\IEntityDataService;
use Base3\ResourceFoundation\Api\IEntityFileService;
use Base3\ResourceFoundation\Api\IEntityReadService;
use Base3\ResourceFoundation\Api\IEntityRelationService;
use Base3\ResourceFoundation\Api\IEntityStructureService;
use Base3\ResourceFoundation\Api\IEntityTransactionalWriteService;
use PHPUnit\Framework\TestCase;

final class CrmEntriesDisplayTest extends TestCase {

	private array $body;
	private bool $feature = true;
	private bool $allowNative = true;
	private array $deniedIds = [];
	private bool $sameOrigin = true;
	private IEntityDataService $entries;
	private IEntityReadService $read;
	private IEntityTransactionalWriteService $write;
	private IEntityRelationService $relations;
	private IEntityActivityService $activity;
	private IEntityFileService $files;
	private CrmEntriesDisplay $display;

	protected function setUp(): void {
		$request = $this->createMock(IRequest::class);
		$request->method('getJsonBody')->willReturnCallback(fn(): array => $this->body);
		$request->method('server')->willReturnCallback(fn($key, $default = null) => match ($key) {
			'REQUEST_METHOD' => 'POST', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
			'HTTP_SEC_FETCH_SITE' => $this->sameOrigin ? 'same-origin' : 'cross-site', default => $default
		});
		$auth = $this->createMock(IAuthorizationService::class);
		$auth->method('getDefaultAuthority')->willReturn('base3');
		$auth->method('decide')->willReturnCallback(function(AuthorizationRequest $request): AuthorizationDecision {
			if ($request->permission->scope === 'feature') {
				self::assertSame(CrmentriesSettingsTab::getName(), $request->permission->permission);
				return $this->feature ? AuthorizationDecision::allow() : AuthorizationDecision::deny();
			}
			self::assertSame('xrm', $request->authority);
			return $this->allowNative && !in_array((int)($request->resource?->id ?? 0), $this->deniedIds, true)
				? AuthorizationDecision::allow() : AuthorizationDecision::deny();
		});
		$translation = $this->createMock(ITranslation::class);
		$translation->method('translate')->willReturnCallback(static fn($set, $section, $key) => $key);
		$this->entries = $this->createMock(IEntityDataService::class);
		$this->read = $this->createMock(IEntityReadService::class);
		$this->write = $this->createMock(IEntityTransactionalWriteService::class);
		$this->write->method('withWriteTransaction')->willReturnCallback(static fn(array $ids, callable $operation) => $operation());
		$this->relations = $this->createMock(IEntityRelationService::class);
		$this->activity = $this->createMock(IEntityActivityService::class);
		$this->files = $this->createMock(IEntityFileService::class);
		$structure = $this->createMock(IEntityStructureService::class);
		$structure->method('getTypes')->willReturn([['id' => 1, 'alias' => 'reference'], ['id' => 2, 'alias' => 'project'], ['id' => 3, 'alias' => 'file']]);
		$structure->method('getType')->willReturnCallback(static fn($type) => ['id' => $type === 'reference' ? 1 : 2, 'alias' => $type]);
		$this->display = new CrmEntriesDisplay(
			$request, $this->createMock(IMvcView::class), $this->createMock(IAssetResolver::class),
			$this->createMock(ILinkTargetService::class), $this->createMock(IClassMap::class), $translation, $auth,
			$this->entries, $this->read, $this->write, $structure, $this->activity, $this->relations, $this->files
		);
	}

	private function call(array $body): array {
		$this->body = $body;
		http_response_code(200);
		return json_decode($this->display->getOutput('json'), true, 512, JSON_THROW_ON_ERROR);
	}

	private function row(int $id = 42, string $type = 'project'): array {
		return ['id' => $id, 'name' => 'Demo', 'type' => $type, 'typename' => 'Project', 'archive' => '0',
			'dellock' => '0', 'connections' => 2, 'access' => 'edit', 'tags' => ['x'], 'unrequested_private_field' => 'not projected'];
	}

	public function testPageUsesExistingNativeQueryAndProjection(): void {
		$this->entries->expects(self::once())->method('getEntriesPage')->willReturnCallback(function(array $options): array {
			self::assertSame(50, $options['limitcount']);
			self::assertSame(100, $options['limitoffset']);
			self::assertSame(['project'], $options['type']);
			self::assertSame('archived', $options['archive']);
			self::assertSame('exact-tag', $options['tag']);
			self::assertSame('Demo', $options['specialsearch']);
			self::assertSame([['element' => ['type' => 'fld', 'field' => 'name'], 'direction' => 'ASC']], $options['readorder']);
			self::assertArrayNotHasKey('ignoreprofile', $options);
			self::assertArrayNotHasKey('filter', $options);
			return ['items' => [$this->row()], 'total' => 101];
		});
		$response = $this->call(['action' => 'list', 'page' => 3, 'pageSize' => 50, 'sort' => 'name', 'direction' => 'asc',
			'search' => 'Demo', 'filters' => ['type' => 'project', 'archive' => 'archived', 'tag' => 'exact-tag']]);
		self::assertSame('ok', $response['status']);
		self::assertSame(101, $response['data']['total']);
		self::assertSame('42', $response['data']['rows'][0]['id']);
		self::assertTrue($response['data']['rows'][0]['editable']);
		self::assertArrayNotHasKey('unrequested_private_field', $response['data']['rows'][0]);
	}

	public function testUnauthorizedAndInvalidRequestsNeverQuery(): void {
		$this->entries->expects(self::never())->method('getEntriesPage');
		$this->feature = false;
		self::assertSame('denied', $this->call(['action' => 'list'])['message']);
		self::assertSame(403, http_response_code());
		$this->feature = true;
		$this->sameOrigin = false;
		self::assertSame('denied', $this->call(['action' => 'list'])['message']);
		$this->sameOrigin = true;
		self::assertSame('invalid_request', $this->call(['action' => 'list', 'sort' => 'user_supplied_sql'])['message']);
		self::assertSame(400, http_response_code());
	}

	public function testRevokedEntryMutationIsDeniedBeforeWrite(): void {
		$this->entries->expects(self::never())->method('updateEntry');
		$this->entries->expects(self::never())->method('deleteEntry');
		$this->activity->expects(self::never())->method('addComment');
		$this->allowNative = false;
		foreach (['save', 'delete', 'comment'] as $action) {
			self::assertSame('denied', $this->call(['action' => $action, 'id' => '42', 'name' => 'Changed', 'comment' => 'Text'])['message']);
		}
	}

	public function testCreateUsesOnlyRegisteredWritableScalarFields(): void {
		$this->read->method('getReadFields')->willReturn([['field' => 'data.description', 'type' => 'text']]);
		$this->write->method('getWriteFields')->willReturn([
			['field' => 'description', 'type' => 'text', 'nullable' => true, 'required' => false],
			['field' => 'password', 'type' => 'text', 'nullable' => true, 'required' => false]
		]);
		$this->entries->expects(self::once())->method('createEntry')->with([
			'type' => 'project', 'name' => 'New', 'data' => ['description' => 'Test']
		])->willReturn(99);
		self::assertSame('invalid_request', $this->call(['action' => 'save', 'type' => 'project', 'name' => 'New', 'data' => ['password' => 'bad']])['message']);
		self::assertSame('99', $this->call(['action' => 'save', 'type' => 'project', 'name' => 'New', 'data' => ['description' => 'Test'], 'useraccess' => [['user_id' => 1]]])['data']['id']);
	}

	public function testBulkArchivePrechecksEveryEntryBeforeMutation(): void {
		$this->entries->method('getEntry')->willReturn($this->row());
		$this->entries->expects(self::never())->method('updateEntry');
		$this->deniedIds = [43];
		self::assertSame('denied', $this->call(['action' => 'archive', 'ids' => ['42', '43'], 'archive' => true])['message']);
	}

	public function testFileDeletionUsesNativeFileService(): void {
		$this->entries->method('getEntry')->willReturn($this->row(42, 'file'));
		$this->entries->expects(self::never())->method('deleteEntry');
		$this->files->expects(self::once())->method('deleteFile')->with(42)->willReturn(true);
		self::assertSame('42', $this->call(['action' => 'delete', 'id' => '42'])['data']['id']);
	}

	public function testConnectionRequiresReadablePeer(): void {
		$this->entries->method('getEntry')->willReturn($this->row());
		$this->deniedIds = [43];
		$this->relations->expects(self::never())->method('addRelations');
		self::assertSame('denied', $this->call(['action' => 'connect', 'id' => '42', 'peer' => '43'])['message']);
	}
}
