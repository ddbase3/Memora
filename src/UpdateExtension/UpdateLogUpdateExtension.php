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

namespace Base3\Memora\UpdateExtension;

use Base3\CoreFoundation\Usermanager\Api\IUsermanager;
use Base3\CoreFoundation\Api\ISortable;
use Base3\Memora\Api\IMemoraUpdateExtension;

class UpdateLogUpdateExtension implements IMemoraUpdateExtension, ISortable {

	public function __construct(
		private readonly IUsermanager $usermanager
	) {}

	public function isApplicable(array $patch): bool {
		return $this->hasSupportedOperation($patch);
	}

	public function beforeUpdate(array &$patch, array &$context): void {}

	public function update(array $patch, array &$context): void {
		$entryId = (int)($context['entry_id'] ?? 0);
		if ($entryId <= 0) {
			throw new \RuntimeException("Missing context['entry_id'] in update pipeline.");
		}

		$userId = $this->resolveCurrentUserId();
		if ($userId <= 0) {
			return;
		}

		$actions = $this->resolveActions($patch, $context);
		if (empty($actions)) {
			return;
		}

		$datetime = date('Y-m-d H:i:s');
		$values = [];

		foreach ($actions as $action) {
			$values[] = [
				'entry_id' => $entryId,
				'user_id' => $userId,
				'action' => $action,
				'datetime' => $datetime
			];
		}

		$context['transaction_queries'][] = [
			'type' => 'insert',
			'table' => 'base3system_syslog',
			'values' => $values
		];
	}

	public function afterUpdate(array $patch, array &$context): void {}

	private function resolveActions(array $patch, array $context): array {
		$actions = [];
		$currentEntry = $context['current_entry'] ?? [];

		if ($this->isRenamePatch($patch, $currentEntry)) {
			$actions['rename'] = true;
		}

		$archiveAction = $this->resolveArchiveAction($patch, $currentEntry);
		if ($archiveAction !== null) {
			$actions[$archiveAction] = true;
		}

		if ($this->hasSupportedOperation($patch)) {
			$actions['change'] = true;
		}

		return array_keys($actions);
	}

	private function isRenamePatch(array $patch, array $currentEntry): bool {
		if (array_key_exists('setname', $patch)) {
			$newName = trim((string)$patch['setname']);
			$currentName = trim((string)($currentEntry['name'] ?? ''));

			if ($newName !== '' && $newName !== $currentName) {
				return true;
			}
		}

		if (
			isset($patch['setdata'])
			&& is_array($patch['setdata'])
			&& array_key_exists('name', $patch['setdata'])
		) {
			$newTypedName = trim((string)$patch['setdata']['name']);
			$currentTypedName = trim((string)($currentEntry['data']['name'] ?? ''));

			if ($newTypedName !== '' && $newTypedName !== $currentTypedName) {
				return true;
			}
		}

		return false;
	}

	private function resolveArchiveAction(array $patch, array $currentEntry): ?string {
		if (
			!isset($patch['set'])
			|| !is_array($patch['set'])
			|| !array_key_exists('archive', $patch['set'])
		) {
			return null;
		}

		$currentArchive = $this->toBool($currentEntry['archive'] ?? false);
		$newArchive = $this->toBool($patch['set']['archive']);

		if ($currentArchive === $newArchive) {
			return null;
		}

		return $newArchive ? 'archive' : 'unarchive';
	}

	private function hasSupportedOperation(array $patch): bool {
		foreach ([
			'set',
			'setname',
			'setdata',
			'unsetdata',
			'addtags',
			'removetags',
			'replacetags',
			'addallocs',
			'removeallocs',
			'replaceallocs',
			'adduseraccess',
			'removeuseraccess',
			'replaceuseraccess',
			'addgroupaccess',
			'removegroupaccess',
			'replacegroupaccess',
			'setmetadata',
			'unsetmetadata'
		] as $key) {
			if (array_key_exists($key, $patch)) {
				return true;
			}
		}

		return false;
	}

	private function resolveCurrentUserId(): int {
		$user = $this->usermanager->getUser();
		return $user && ctype_digit((string)$user->id) && (int)$user->id > 0 ? (int)$user->id : 0;
	}

	private function toBool(mixed $value): bool {
		if (is_bool($value)) {
			return $value;
		}

		if (is_int($value) || is_float($value)) {
			return (int)$value !== 0;
		}

		if (is_string($value)) {
			$value = strtolower(trim($value));
			return in_array($value, ['1', 'true', 'yes', 'on'], true);
		}

		return !empty($value);
	}

	public function getPriority(): int {
		return 900;
	}
}
