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

use Base3\Memora\Api\IMemoraQueryService;
use Base3\Memora\Service\MemoraAccountService;
use Base3\ResourceFoundation\Dto\QueryResult;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class MemoraAccountServiceTest extends TestCase {

	public function testAnonymizationUpdatesOneAccountAndIsIdempotent(): void {
		$row = [
			'id' => 42,
			'name' => 'demo',
			'fullname' => 'Demo User',
			'email' => 'demo@example.test',
			'lang_id' => 1,
			'mode' => 2,
			'email_verified_at' => '2026-01-01 10:00:00',
			'account_security' => 'encrypted-fixture'
		];
		$updates = 0;
		$inTransaction = false;
		$query = $this->createMock(IMemoraQueryService::class);
		$query->expects(self::exactly(2))->method('runInTransaction')->willReturnCallback(
			static function(callable $operation) use (&$inTransaction): mixed {
				$inTransaction = true;
				try {
					return $operation();
				} finally {
					$inTransaction = false;
				}
			}
		);
		$query->method('executeQuery')->willReturnCallback(
			static function(array $request) use (&$row, &$updates, &$inTransaction): QueryResult {
				self::assertTrue($inTransaction);
				self::assertSame('base3system_sysuser', $request['table']);
				if ($request['type'] === 'select') {
					self::assertTrue($request['for_update']);
					$names = array_column($request['fields'], 'alias');
					self::assertNotContains('password', $names);
					if ($names === ['id']) {
						$condition = json_encode($request['where'], JSON_THROW_ON_ERROR);
						if (str_contains($condition, '"password"')) {
							return new QueryResult(
								[],
								($row['password'] ?? null) === str_repeat(
									'!',
									32
								)
								? [['id' => 42]] : []
							);
						}
						return new QueryResult([], []);
					}
					return new QueryResult([], [array_intersect_key($row, array_flip($names))]);
				}
				self::assertSame('update', $request['type']);
				self::assertSame(1, $request['limit']);
				self::assertSame(42, $request['where']['params'][1]);
				self::assertSame(str_repeat('!', 32), $request['set']['password']);
				self::assertSame(
					[
						'name',
						'fullname',
						'email',
						'mode',
						'email_verified_at',
						'account_security',
						'password'
					],
					array_keys($request['set'])
				);
				$row = array_replace($row, $request['set']);
				$updates++;
				return new QueryResult([], [], affectedRows: 1);
			}
		);
		$service = new MemoraAccountService($query);
		$service->anonymize(42);
		$service->anonymize(42);
		self::assertSame(1, $updates);
		self::assertSame(42, $row['id']);
		self::assertSame(1, $row['lang_id']);
		self::assertSame('anon-42', $row['name']);
		self::assertSame('anon-42', $row['fullname']);
		self::assertSame('', $row['email']);
		self::assertSame(3, $row['mode']);
		self::assertNull($row['email_verified_at']);
		self::assertNull($row['account_security']);
	}

	public function testRetiredAccountWithUnverifiedPasswordIsNotSuccessful(): void {
		$query = $this->createMock(IMemoraQueryService::class);
		$query->expects(self::once())->method('runInTransaction')->willReturnCallback(static fn(callable $fn) => $fn());
		$query->expects(self::exactly(2))->method('executeQuery')->willReturnCallback(
			static function(array $request): QueryResult {
			self::assertSame('select', $request['type']);
			self::assertTrue($request['for_update']);
			$names = array_column($request['fields'], 'alias');
			self::assertNotContains('password', $names);
			if ($names === ['id']) return new QueryResult([], []);
			return new QueryResult(
				[],
				[
					[
						'id' => 42,
						'name' => 'anon-42',
						'fullname' => 'anon-42',
						'email' => '',
						'lang_id' => 1,
						'mode' => 3,
						'email_verified_at' => null,
						'account_security' => null
					]
				]
			);
		}
		);
		$this->expectException(RuntimeException::class);
		(new MemoraAccountService($query))->anonymize(42);
	}

	public function testReservedNativeAccountCannotBeChanged(): void {
		$query = $this->createMock(IMemoraQueryService::class);
		$query->expects(self::never())->method('executeQuery');
		$query->expects(self::never())->method('runInTransaction');
		$this->expectException(RuntimeException::class);
		(new MemoraAccountService($query))->anonymize(1);
	}

	public function testFailedUpdateCannotReportAnonymization(): void {
		$query = $this->createMock(IMemoraQueryService::class);
		$query->method('runInTransaction')->willReturnCallback(static fn(callable $fn) => $fn());
		$query->method('executeQuery')->willReturnOnConsecutiveCalls(
			new QueryResult(
				[],
				[
					[
						'id' => 42,
						'name' => 'demo',
						'fullname' => 'Demo',
						'email' => '',
						'lang_id' => 1,
						'mode' => 1,
						'email_verified_at' => null,
						'account_security' => null
					]
				]
			),
			new QueryResult([], []),
			new QueryResult([], [], affectedRows: 0)
		);
		$this->expectException(RuntimeException::class);
		(new MemoraAccountService($query))->anonymize(42);
	}

	public function testRectificationCannotChangeNativeIdentityOrAccountState(): void {
		$query = $this->createMock(IMemoraQueryService::class);
		$query->expects(self::never())->method('executeQuery');
		$query->expects(self::never())->method('runInTransaction');
		$this->expectException(RuntimeException::class);
		(new MemoraAccountService($query))->rectify(42, ['mode' => 2]);
	}
}
