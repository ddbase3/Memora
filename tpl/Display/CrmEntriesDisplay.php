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

$this->loadBricks('CrmEntries');
$text = $this->_['bricks']['crm_entries'];
$resolve = $this->_['resolve'];
$id = $this->_['instanceId'];
$e = static fn($value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$json = static function($value): string {
	$encoded = json_encode($value, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
	return preg_replace_callback('/\{(\s*[A-Za-z0-9_.-]+\s*)\}/', static fn(array $match): string => '\u007b' . $match[1] . '\u007d', $encoded);
};
$config = [
	'text' => $text,
	'endpoint' => $this->_['endpoint'],
	'exportEndpoint' => $this->_['exportEndpoint'],
	'exportOptions' => $this->_['exportOptions'],
	'gridUrl' => $resolve('plugin/ClientStack/assets/modulargrid/index.js'),
	'dialogUrl' => $resolve('plugin/ClientStack/assets/modulardialog/index.js')
];
?>
<link rel="stylesheet" href="<?php echo $e($resolve('plugin/ClientStack/assets/modulargrid/styles/modulargrid.css')); ?>">
<link rel="stylesheet" href="<?php echo $e($resolve('plugin/ClientStack/assets/modulardialog/styles/modulardialog.css')); ?>">
<link rel="stylesheet" href="<?php echo $e($resolve('plugin/Memora/assets/crm/entries.css')); ?>">
<div id="<?php echo $e($id); ?>" class="memora-crm-entries" data-crm-entries>
	<h3><?php echo $e($text['title']); ?></h3>
	<p><?php echo $e($text['description']); ?></p>
	<div data-grid></div>
	<div data-status role="status" aria-live="polite"></div>
</div>
<script>
(async () => {
	const root = document.getElementById(<?php echo $json($id); ?>);
	if (!root?.isConnected) return;
	try {
		const module = await import(new URL(<?php echo $json($resolve('plugin/Memora/assets/crm/entries.js')); ?>, document.baseURI).href);
		if (root.isConnected) await module.initCrmEntries(root, <?php echo $json($config); ?>);
	} catch (error) {
		if (root.isConnected) root.querySelector('[data-status]').textContent = <?php echo $json($text['request_failed']); ?>;
	}
})();
</script>
