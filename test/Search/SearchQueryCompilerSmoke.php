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

use Base3\Memora\Extension\{BaseFieldsExtension, FilterByArchiveExtension, FilterBySpecialSearchExtension, AccessExtension, LoadTypeExtension, LoadNameExtension, DefaultGroupingExtension, LimitExtension, OrderExtension};
use Base3\Core\Authorization\No\NoAuthorizationService;
use Base3\Memora\Query\MemoraQuerySchemaProvider;
use Base3\DataHawk\Compiler\MysqlReportQueryCompiler;
use Base3\Memora\Test\Search\{SearchQueryServiceDouble, SearchUsersDouble, SearchRolesDouble};

$root = dirname(__DIR__, 4);
if (!defined('DIR_PLUGIN')) define('DIR_PLUGIN', $root . '/plugin/');
require_once $root . '/bootstrap/Autoloader.php';
Base3\Bootstrap\Autoloader::register();
$users = new SearchUsersDouble();
$access = new AccessExtension($users, new SearchRolesDouble(), new NoAuthorizationService());
$search = $argv[1] ?? 'Müler Nacht';
$options = [
	'specialsearch' => $search,
	'loadname' => true,
	'loadtype' => true,
	'archive' => 'none',
	'limitcount' => 10,
	'orderfield' => 'id',
	'orderdir' => 'ASC'
];
$query = ['type' => 'select', 'fields' => [], 'where' => [], 'table' => null];
$extensions = [
	new BaseFieldsExtension(),
	new FilterByArchiveExtension(),
	new FilterBySpecialSearchExtension(
		$users,
		$access
	),
	$access,
	new LoadTypeExtension(),
	new LoadNameExtension(
		$users,
		new SearchQueryServiceDouble()
	),
	new DefaultGroupingExtension(),
	new LimitExtension(),
	new OrderExtension()
];
foreach ($extensions as $extension) if ($extension->isApplicable($options)) $query = $extension->applyToQuery(
	$query,
	$options
);
$query['where'] = ['type' => 'op', 'operator' => 'AND', 'params' => $query['where']];
$sql = (new MysqlReportQueryCompiler(new MemoraQuerySchemaProvider()))->compile($query)->sql;
$fragments = [
	'LEFT JOIN `base3system_sysname` AS `suggest_name_current`',
	'LEFT JOIN `base3system_sysname` AS `suggest_name_default`',
	'`base3system_sysuseraccess`.`user_id` = 42',
	'`base3system_sysgroupaccess`.`group_id` IN (1, 3)',
	'LIMIT 10'
];
if ($search === 'Müler Nacht') array_push($fragments, "LIKE '%756'", "LIKE '%246'");
if ($search === 'emma') $fragments[] = "LIKE '%60'";
foreach ($fragments as $fragment) {
	if (!str_contains($sql, $fragment)) throw new RuntimeException('Missing compiled SQL fragment: ' . $fragment);
}
// Every literal text branch must cast both operands, even for an ASCII term.
foreach (Base3\Memora\Search\SearchIndexWords::terms($search) as $term) {
	$needle = 'CAST(CHAR(' . implode(', ', unpack('C*', $term)) . ') AS CHAR CHARACTER SET UTF8MB4)';
	foreach ([
		'`base3system_systag`.`tag`',
		'`base3system_systypedesc`.`name`',
		'`base3system_entrytag`.`tag`'
	] as $field) {
		$fragment = 'LOCATE(' . $needle . ', CAST(' . $field . ' AS CHAR CHARACTER SET UTF8MB4))';
		if (!str_contains(
			$sql,
			$fragment
		)) throw new RuntimeException('Missing collation-safe predicate: ' . $fragment);
	}
}
echo $sql, "\n";
