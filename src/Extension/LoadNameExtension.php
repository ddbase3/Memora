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

namespace Base3\Memora\Extension;

use Base3\CoreFoundation\Api\ISortable;
use Base3\CoreFoundation\Usermanager\Api\IUsermanager;
use Base3\Memora\Api\IMemoraQueryService;
use Base3\Memora\Search\SearchQueryLanguage;
use Base3\Memora\Api\IMemoraQueryExtension;

class LoadNameExtension implements IMemoraQueryExtension, ISortable {

	public function __construct(
		private readonly IUsermanager $usermanager,
		private readonly IMemoraQueryService $dataqueryservice
	) {}

	// Implementation of IMemoraQueryExtension

	public function isApplicable(array $options): bool {
		return !empty($options['loadname']);
	}

	public function applyToQuery(array $query, array $options): array {
		$name = [
			'type' => 'fld',
			'table' => 'base3system_sysname',
			'field' => 'name',
			'variant' => 'optional'
		];
		if (isset($options['name_lang_id'])) {
			$lang = $options['name_lang_id'];
			if (!is_int($lang) || $lang < 1) throw new \InvalidArgumentException('Invalid native name language.');
			$name = $this->nameForLanguage($name, $lang, 'native_name_language');
		} elseif (array_key_exists('specialsearch', $options) || !empty($options['localizedname'])) {
			// Suggest uses the historic current-language/default-language precedence.
			$userId = (int)($this->usermanager->getUser()?->id ?? 0);
			$lang = SearchQueryLanguage::DEFAULT_ID;
			if ($userId > 0) {
				$table = 'base3system_sysuser';
				$result = $this->dataqueryservice->executeQuery(
					[
						'type' => 'select',
						'table' => $table,
						'fields' => [
							[
								'element' => [
									'type' => 'fld',
									'table' => $table,
									'field' => 'lang_id'
								],
								'alias' => 'lang_id'
							]
						],
						'where' => [
							'type' => 'op',
							'operator' => '=',
							'params' => [
								['type' => 'fld', 'table' => $table, 'field' => 'id'],
								$userId
							]
						]
					]
				);
				$lang = (int)($result->rows[0]['lang_id'] ?? SearchQueryLanguage::DEFAULT_ID);
			}
			$name = [
				'type' => 'fn',
				'function' => 'COALESCE',
				'params' => [
					$this->nameForLanguage($name, $lang, 'suggest_name_current'),
					$this->nameForLanguage(
						$name,
						SearchQueryLanguage::DEFAULT_ID,
						'suggest_name_default'
					)
				]
			];
		}
		$query['fields'][] = ['element' => $name, 'alias' => 'name'];
		return $query;
	}

	public function processResult(array $rows, array $options): array {
		// No postprocessing required for name loading
		return $rows;
	}

	private function nameForLanguage(array $name, int $lang, string $alias): array {
		$name['tablealias'] = $alias;
		$name['joinOn'] = ['lang_id' => $lang];
		return ['type' => 'fn', 'function' => 'MAX', 'params' => [$name]];
	}

	// Implementation of ISortable

	public function getPriority(): int {
		// Execute late, before grouping and after filters
		return 810;
	}
}
