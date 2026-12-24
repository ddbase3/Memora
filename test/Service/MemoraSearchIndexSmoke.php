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

use Base3\Memora\Service\MemoraSearchIndexService;
use Base3\Memora\Search\SearchIndexWords;
use Base3\Memora\Test\Service\SearchIndexDatabaseDouble;
use Base3\Memora\Test\Service\SearchIndexStateDouble;

$root = dirname(__DIR__, 4);
if (!defined('DIR_PLUGIN')) define('DIR_PLUGIN', $root . '/plugin/');
require_once $root . '/bootstrap/Autoloader.php';
Base3\Bootstrap\Autoloader::register();

function check(bool $condition, string $message): void {
	if (!$condition) throw new RuntimeException($message);
}

$db = new SearchIndexDatabaseDouble();
$state = new SearchIndexStateDouble();
$service = new MemoraSearchIndexService($db, $state);
$key = MemoraSearchIndexService::STATE_KEY;
$db->entries[2] = ['id' => 2, 'type_id' => 2, 'changed' => '2001-01-01 00:00:00'];
$db->names[2] = [['lang_id' => 1, 'name' => 'Müller'], ['lang_id' => 2, 'name' => 'Aachen']];
$db->index = [2 => [1 => ['999']], 9 => [1 => ['111']]];
$db->locked = true;
check($service->runBatch() === ['locked' => true] && $state->values === [], 'Concurrent job did not skip');
$db->locked = false;
$db->engine = 'MyISAM';
try { $service->runBatch(); throw new LogicException('Expected engine rejection'); }
catch (RuntimeException $e) { check(
	$e->getMessage() === 'memora.searchindex.transactional_table_required',
	'Wrong engine error'
); }
$db->engine = 'InnoDB';
$db->failInsert = true;
try { $service->runBatch(); throw new LogicException('Expected insertion failure'); }
catch (RuntimeException $e) { check($e->getMessage() === 'Test insert failure', 'Wrong simulated exception'); }
check(
	$db->index[2][1] === ['999'] && $state->values[$key]['id'] === 0 && $db->rollbacks === 1,
	'Failed entry changed index or cursor'
);
$db->failInsert = false;
$result = $service->runBatch();
check(
	$result['phase'] === 'incremental' && $result['indexed'] === 1 && $result['removed'] === 1,
	'Initial recovery or orphan removal failed'
);
check(
	in_array(
		'756',
		$db->index[2][1],
		true
	) && in_array(
		'640',
		$db->index[2][2],
		true
	),
	'Name/language indexing failed'
);
check(!in_array(SearchIndexWords::queryCode('Vertraulich'), $db->index[2][1], true), 'Secret field indexed');
check(!isset($db->index[9]), 'Orphan remains');
$state->values[$key] = [
	'phase' => 'incremental',
	'from' => '2000-01-01 00:00:00',
	'until' => '2002-01-01 00:00:00',
	'changed' => '2000-01-01 00:00:00',
	'id' => 0
];
$db->names[2] = [['lang_id' => 1, 'name' => 'Schmidt']];
$result = $service->runBatch();
check(
	$result['indexed'] === 1 && in_array(
		'268',
		$db->index[2][1],
		true
	) && !in_array(
		'756',
		$db->index[2][1],
		true
	) && !isset($db->index[2][2]),
	'Incremental replacement failed'
);
unset($db->entries[2]);
$service->runBatch();
check($db->index === [], 'Deleted entry not cleared');
check(SearchIndexWords::queryCode('Mül') === '56', 'Prefix encoding failed');
check(SearchIndexWords::queryCode('123') === '', 'Empty-code input must not match all');
echo "Memora index smoke: OK (lock, engine guard, rollback, resume, languages, secrets, update, removal)\n";
