<?php declare(strict_types=1);

/***********************************************************************
 * This file is part of Memora for BASE3 Framework.
 * Licensed under GPL-3.0-or-later
 * https://www.gnu.org/licenses/gpl-3.0.en.html
 * https://base3.de
 ***********************************************************************/

namespace Base3\Memora\Test\Service;

use Base3\Memora\Service\MemoraQueryServiceAdapter;
use Base3\DataHawk\Api\ITransactionalQueryService;
use Base3\ResourceFoundation\Dto\QueryResult;
use PHPUnit\Framework\TestCase;

final class MemoraQueryServiceAdapterTest extends TestCase {

	public function testEmptySuccessfulResultIsPreserved(): void {
		$inner = $this->createStub(ITransactionalQueryService::class);
		$result = new QueryResult([], [], 'SELECT 1 WHERE 0');
		$inner->method('executeQuery')->willReturn($result);
		self::assertSame($result, (new MemoraQueryServiceAdapter($inner))->executeQuery(['type' => 'select']));
	}

	public function testDatabaseErrorIsNotAnEmptyInventory(): void {
		$inner = $this->createStub(ITransactionalQueryService::class);
		$inner->method('executeQuery')->willReturn(new QueryResult([], [], "SELECT 1\n\n❌ DB Error: fixture failure"));
		$this->expectExceptionMessage('Memora database query failed.');
		(new MemoraQueryServiceAdapter($inner))->executeQuery(['type' => 'select']);
	}
}
