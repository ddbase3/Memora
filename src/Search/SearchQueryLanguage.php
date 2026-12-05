<?php declare(strict_types=1);

namespace Base3\Memora\Search;

/** Builds a language predicate using the trusted native user's XRM language ID. */
final class SearchQueryLanguage {

	public const DEFAULT_ID = 1;

	public static function condition(string $table, int $userId, bool $includeDefault = true): array {
		$field = ['type' => 'fld', 'table' => $table, 'field' => 'lang_id'];
		$default = ['type' => 'op', 'operator' => '=', 'params' => [$field, self::DEFAULT_ID]];
		if ($userId <= 0) return $default;
		$current = ['type' => 'op', 'operator' => 'IN', 'params' => [$field, [
			'type' => 'subquery', 'query' => [
				'type' => 'select', 'table' => 'base3system_sysuser',
				'fields' => [['element' => ['type' => 'fld', 'table' => 'base3system_sysuser', 'field' => 'lang_id']]],
				'where' => ['type' => 'op', 'operator' => '=', 'params' => [
					['type' => 'fld', 'table' => 'base3system_sysuser', 'field' => 'id'], $userId
				]]
			]
		]]];
		return $includeDefault ? ['type' => 'op', 'operator' => 'OR', 'params' => [$default, $current]] : $current;
	}
}
