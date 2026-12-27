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

namespace Base3\Memora\Test\Service;

use Base3\CoreFoundation\Authorization\Api\IAuthorizationService;
use Base3\CoreFoundation\Authorization\Dto\AuthorizationDecision;
use Base3\CoreFoundation\Authorization\Dto\AuthorizationRequest;
use Base3\CoreFoundation\Usermanager\Api\IUsermanager;
use Base3\Memora\Api\IMemoraEntryWriteService;
use Base3\Memora\Api\IMemoraQueryService;
use Base3\Memora\Service\MemoraActivityService;
use Base3\ResourceFoundation\Dto\QueryResult;
use Base3\ResourceFoundation\Exception\AccessDeniedException;
use PHPUnit\Framework\TestCase;

final class MemoraActivityServiceTest extends TestCase {

	public function testOnlyNativeViewPermissionAllowsActivityReads(): void {
		foreach (['getLogs' => 'base3system_syslog', 'getComments' => 'base3system_syscomment'] as $method => $table) {
			$query = $this->createMock(IMemoraQueryService::class);
			$rows = [['id' => 6, 'entry_id' => 22, 'user_id' => 42]];
			$query->expects(self::once())->method('executeQuery')->with(self::callback(
				static fn(array $request): bool => $request['type'] === 'select'
					&& $request['table'] === $table && $request['limit'] === 4
			))->willReturn(new QueryResult([], $rows));
			$authorization = $this->createMock(IAuthorizationService::class);
			$authorization->expects(self::exactly(2))->method('decide')->with(self::callback(
				static fn(AuthorizationRequest $request): bool => $request->authority === 'xrm'
					&& $request->permission->scope === 'entry'
					&& $request->permission->permission === 'view'
					&& $request->resource?->authority === 'xrm'
					&& $request->resource?->type === 'entry'
					&& $request->resource?->id === 22
					&& $request->subject === null && $request->onBehalfOf === null
			))->willReturnOnConsecutiveCalls(AuthorizationDecision::allow(), AuthorizationDecision::deny());
			$service = new MemoraActivityService(
				$query, $this->createStub(IUsermanager::class),
				$this->createStub(IMemoraEntryWriteService::class), $authorization
			);

			self::assertSame($rows, $service->$method('22', ['limit' => 4]));
			try {
				$service->$method(22, ['loadfullname' => true]);
				self::fail('Revoked activity permission was accepted.');
			} catch (AccessDeniedException $exception) {
				self::assertSame('Entry activity read denied.', $exception->getMessage());
			}
		}
	}

	public function testDeniedAndIndeterminateActivityReadNeverQueriesActivityTable(): void {
		foreach (['getLogs', 'getComments'] as $method) {
			foreach ([AuthorizationDecision::deny(), AuthorizationDecision::indeterminate()] as $decision) {
				$query = $this->createMock(IMemoraQueryService::class);
				$query->expects(self::never())->method('executeQuery');
				$authorization = $this->createMock(IAuthorizationService::class);
				$authorization->expects(self::once())->method('decide')->willReturn($decision);
				$service = new MemoraActivityService(
					$query, $this->createStub(IUsermanager::class),
					$this->createStub(IMemoraEntryWriteService::class), $authorization
				);
				try {
					$service->$method(22);
					self::fail('Unconfirmed activity authorization was accepted.');
				} catch (AccessDeniedException $exception) {
					self::assertSame('Entry activity read denied.', $exception->getMessage());
				}
			}
		}
	}

	public function testAuthorProjectionIsOptionalAndPreservesNativeQueryOptions(): void {
		foreach (['getLogs' => 'base3system_syslog', 'getComments' => 'base3system_syscomment'] as $method => $table) {
			$queries = [];
			$rows = [['id' => 6, 'user_id' => 42, 'fullname' => 'Synthetic author'],
				['id' => 7, 'user_id' => 999, 'fullname' => null]];
			$query = $this->createMock(IMemoraQueryService::class);
			$query->expects(self::exactly(2))->method('executeQuery')->willReturnCallback(
				static function(array $request) use (&$queries, $rows): QueryResult {
					$queries[] = $request;
					return new QueryResult([], count($queries) === 1 ? $rows : []);
				}
			);
			$authorization = $this->createStub(IAuthorizationService::class);
			$authorization->method('decide')->willReturn(AuthorizationDecision::allow());
			$service = new MemoraActivityService(
				$query, $this->createStub(IUsermanager::class),
				$this->createStub(IMemoraEntryWriteService::class), $authorization
			);

			$options = ['limit' => 2, 'reverse' => true];
			if ($method === 'getComments') $options['parent_id'] = 5;
			self::assertSame($rows, $service->$method(22, $options + ['loadfullname' => true]));
			self::assertSame([], $service->$method(22, $options));
			$projected = $queries[0];
			$base = $queries[1];
			self::assertSame($table, $projected['table']);
			self::assertSame(2, $projected['limit']);
			self::assertSame(
				[
					['element' => ['type' => 'fld', 'table' => $table, 'field' => 'datetime'], 'direction' => 'DESC'],
					['element' => ['type' => 'fld', 'table' => $table, 'field' => 'id'], 'direction' => 'DESC']
				],
				$projected['order_by']
			);
			self::assertSame(
				[
					'element' => ['type' => 'fld', 'table' => 'base3system_sysuser', 'field' => 'fullname', 'variant' => 'optional'],
					'alias' => 'fullname'
				],
				array_pop($projected['fields'])
			);
			self::assertSame(
				$method === 'getLogs' ? ['id', 'entry_id', 'user_id', 'action', 'datetime']
					: ['id', 'parent_id', 'entry_id', 'comment', 'user_id', 'datetime'],
				array_column($base['fields'], 'alias')
			);
			if ($method === 'getComments') {
				self::assertSame('AND', $base['where']['operator']);
				self::assertSame('parent_id', $base['where']['params'][1]['params'][0]['field']);
				self::assertSame(5, $base['where']['params'][1]['params'][1]);
			}
			self::assertSame($base, $projected);
		}
	}

	public function testAllowedEmptyActivityReadRemainsAnEmptyResult(): void {
		foreach (['getLogs', 'getComments'] as $method) {
			$query = $this->createMock(IMemoraQueryService::class);
			$query->expects(self::once())->method('executeQuery')->willReturn(new QueryResult([], []));
			$authorization = $this->createStub(IAuthorizationService::class);
			$authorization->method('decide')->willReturn(AuthorizationDecision::allow());
			$service = new MemoraActivityService(
				$query, $this->createStub(IUsermanager::class),
				$this->createStub(IMemoraEntryWriteService::class), $authorization
			);
			self::assertSame([], $service->$method(22));
		}
	}

	public function testAllowedDatabaseFailureIsNotAnEmptyActivityResult(): void {
		foreach (['getLogs', 'getComments'] as $method) {
			$query = $this->createMock(IMemoraQueryService::class);
			$query->expects(self::once())->method('executeQuery')->willThrowException(new \RuntimeException('Test database failure.'));
			$authorization = $this->createStub(IAuthorizationService::class);
			$authorization->method('decide')->willReturn(AuthorizationDecision::allow());
			$service = new MemoraActivityService(
				$query, $this->createStub(IUsermanager::class),
				$this->createStub(IMemoraEntryWriteService::class), $authorization
			);
			try {
				$service->$method(22);
				self::fail('Database failure was reported as an empty result.');
			} catch (\RuntimeException $exception) {
				self::assertSame('Test database failure.', $exception->getMessage());
			}
		}
	}
}
