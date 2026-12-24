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
		$inner->method('executeQuery')->willReturn(
			new QueryResult(
				[],
				[],
				"SELECT 1\n\n❌ DB Error: fixture failure"
			)
		);
		$this->expectExceptionMessage('Memora database query failed.');
		(new MemoraQueryServiceAdapter($inner))->executeQuery(['type' => 'select']);
	}
}
