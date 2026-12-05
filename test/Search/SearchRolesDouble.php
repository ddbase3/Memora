<?php declare(strict_types=1);

namespace Base3\Memora\Test\Search;

use Base3\Memora\Service\MemoraRoleResolver;

final class SearchRolesDouble extends MemoraRoleResolver {

	public function __construct() {}
	public function getCurrentGroupIds(bool $includeDefault = true): array { return [1, 3]; }
}
