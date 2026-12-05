<?php declare(strict_types=1);

namespace Base3\Memora\Test\Search;

use Base3\Core\Usermanager\No\NoUsermanager;

final class SearchUsersDouble extends NoUsermanager {

	public function getUser() { return (object)['id' => 42]; }
}
