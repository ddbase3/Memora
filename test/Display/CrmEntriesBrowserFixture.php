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

namespace Base3\Memora\Test\Display;

if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) return;

/** Exercises actual Memora and ClientStack templates; no runtime route. */
final class CrmEntriesBrowserFixture {

	public array $_;

	public function __construct(private readonly string $language) {}

	public function loadBricks(string $set): void {
		$this->_['bricks'] = parse_ini_file(dirname(__DIR__, 2) . '/lang/' . $set . '/' . $this->language . '.ini', true);
	}

	public function fragment(bool $development): void {
		$this->_ = [
			'instanceId' => 'crm-' . bin2hex(random_bytes(6)),
			'endpoint' => '/fixture/entries',
			'exportEndpoint' => '/fixture/export',
			'exportOptions' => [
				'exporters' => [['name' => 'jsonreportexporter', 'label' => 'JSON'], ['name' => 'csvreportexporter', 'label' => 'CSV']],
				'defaultExporter' => 'jsonreportexporter',
				'fields' => [['key' => 'id', 'label' => 'ID'], ['key' => 'name', 'label' => 'Name']],
				'defaultFields' => ['id', 'name']
			],
			'resolve' => static fn(string $path): string => '/' . ($development ? str_replace('assets/modulargrid/', 'dev/ModularGrid/src/', $path) : $path)
		];
		require dirname(__DIR__, 2) . '/tpl/Display/CrmEntriesDisplay.php';
	}

	public function shell(bool $initialAjax, string $content): void {
		$target = static fn(string $name, string $label): array => [
			'name' => $name, 'label' => $label, 'href' => '#tab-' . $name, 'url' => '/tabs/' . $name
		];
		$this->_ = [
			'controlId' => 'crm-test-control', 'translations' => [
				'primary_navigation' => 'Settings', 'secondary_navigation' => 'Sections',
				'more_tabs' => 'More', 'loading' => 'Loading', 'load_failed' => 'Tab failed'
			],
			'tabs' => [
				['name' => 'provider', 'label' => 'Provider', 'displays' => [$target('llm', 'LLMs')]],
				['name' => 'crm', 'label' => 'CRM', 'displays' => [$target('entries', 'Entries')]]
			],
			'activeTab' => 'crm', 'activeDisplay' => 'entries', 'defaultDisplay' => 'entries', 'activeUrl' => '/tabs/entries',
			'initialLoadViaAjax' => $initialAjax, 'content' => $content, 'emptyMessage' => 'Empty'
		];
		require dirname(__DIR__, 3) . '/ClientStack/tpl/Display/TabControlDisplay.php';
	}
}

$fixture = new CrmEntriesBrowserFixture($argv[1]);
if ($argv[2] === 'fragment') $fixture->fragment($argv[3] === 'dev');
else $fixture->shell($argv[3] === 'ajax', stream_get_contents(STDIN));
