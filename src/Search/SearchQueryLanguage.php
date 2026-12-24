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

namespace Base3\Memora\Search;

/**
 * Builds a language predicate using the trusted native user's XRM language ID.
 */
final class SearchQueryLanguage {

	public const DEFAULT_ID = 1;

	public static function condition(string $table, int $userId, bool $includeDefault = true): array {
		$field = ['type' => 'fld', 'table' => $table, 'field' => 'lang_id'];
		$default = ['type' => 'op', 'operator' => '=', 'params' => [$field, self::DEFAULT_ID]];
		if ($userId <= 0) return $default;
		$current = [
			'type' => 'op',
			'operator' => 'IN',
			'params' => [
				$field,
				[
					'type' => 'subquery',
					'query' => [
						'type' => 'select',
						'table' => 'base3system_sysuser',
						'fields' => [
							[
								'element' => [
									'type' => 'fld',
									'table' => 'base3system_sysuser',
									'field' => 'lang_id'
								]
							]
						],
						'where' => [
							'type' => 'op',
							'operator' => '=',
							'params' => [
								[
									'type' => 'fld',
									'table' => 'base3system_sysuser',
									'field' => 'id'
								],
								$userId
							]
						]
					]
				]
			]
		];
		return $includeDefault ? [
			'type' => 'op',
			'operator' => 'OR',
			'params' => [
				$default,
				$current
			]
		] : $current;
	}
}
