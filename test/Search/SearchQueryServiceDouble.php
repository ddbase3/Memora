<?php declare(strict_types=1);

namespace Base3\Memora\Test\Search;

use Base3\Memora\Api\IMemoraQueryService;
use Base3\ResourceFoundation\Dto\QueryResult;
use Base3\ResourceFoundation\Dto\TableMetadata;

final class SearchQueryServiceDouble implements IMemoraQueryService {

	public function runInTransaction(callable $operation): mixed { throw new \LogicException('Read-only fixture'); }
	public function afterCommit(callable $operation): void { throw new \LogicException('Read-only fixture'); }
	public function afterRollback(callable $operation): void { throw new \LogicException('Read-only fixture'); }
	public function listTables(): array { return []; }
	public function getTable(string $tableName): ?TableMetadata { return null; }
	public function executeQuery(array $queryJson): QueryResult { return new QueryResult([], [['lang_id' => 2]]); }
	public function listDomains(): array { return []; }
	public function listCategories(): array { return []; }
	public function listTags(): array { return []; }
}
