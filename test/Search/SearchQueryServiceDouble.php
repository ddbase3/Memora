<?php declare(strict_types=1);

namespace Base3\Memora\Test\Search;

use Base3\Memora\Api\IMemoraQueryService;
use Base3\ResourceFoundation\Dto\QueryResult;
use Base3\ResourceFoundation\Dto\TableMetadata;

final class SearchQueryServiceDouble implements IMemoraQueryService {

	public function listTables(): array { return []; }
	public function getTable(string $tableName): ?TableMetadata { return null; }
	public function executeQuery(array $queryJson): QueryResult { return new QueryResult([], [['lang_id' => 2]]); }
	public function listDomains(): array { return []; }
	public function listCategories(): array { return []; }
	public function listTags(): array { return []; }
}
