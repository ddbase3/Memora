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

namespace Base3\Memora\Service;

use Base3\Core\Usermanager\Base3System\Base3SystemUsermanager;
use RuntimeException;

/**
 * Native XRM account projection and in-place privacy changes through DataHawk.
 */
final class MemoraAccountService extends AbstractMemoraTableService {

	private const TABLE = 'base3system_sysuser';
	private const FIELDS = ['id', 'name', 'fullname', 'email', 'lang_id', 'mode', 'email_verified_at'];
	private const INVALID_PASSWORD = '!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!';

	/**
	 * Read one verified native account, never its credential material.
	 */
	public function account(int $id): ?array {
		$this->requireAccountId($id);
		$row = $this->fetchRow(self::TABLE, self::FIELDS, $this->eq(self::TABLE, 'id', $id));
		if ($row === null) return null;
		$this->verifyAccount($row, $id);
		return array_intersect_key($row, array_flip(self::FIELDS));
	}

	/**
	 * Replace identifying profile fields and disable authentication in place.
	 * No account, relation or other XRM row is removed.
	 * @param int $id Verified native account ID, greater than the reserved public ID.
	 * @return void
	 * @throws RuntimeException Missing account, alias collision or unverified write.
	 */
	public function anonymize(int $id): void {
		$this->requireAccountId($id);
		$this->dataqueryservice->runInTransaction(
			function() use ($id): void {
			$row = $this->lockAccount($id);
			$alias = 'anon-' . $id;
			$mode = Base3SystemUsermanager::MODE_ANONYMIZED;
			$values = ['name' => $alias, 'fullname' => $alias, 'email' => '', 'mode' => $mode, 'email_verified_at' => null, 'account_security' => null];
			// A repeated operation must identify the same retired row and never overwrite
			// a different account. The password cannot match any hexadecimal MD5 digest.
			if ((int)$row['mode'] === $mode) {
				$this->verifyValues($row, $values);
				$this->verifyInvalidatedPassword($id);
				return;
			}
			if (!in_array((int)$row['mode'], [0, 1, 2, Base3SystemUsermanager::MODE_PENDING], true)) {
				throw new RuntimeException('Unknown native account mode.');
			}
			$collision = $this->execute(
				[
					'type' => 'select',
					'table' => self::TABLE,
					'fields' => $this->fields(self::TABLE, ['id']),
					'where' => $this->and(
						[
							$this->eq(self::TABLE, 'name', $alias),
							$this->neq(self::TABLE, 'id', $id)
						]
					),
					'for_update' => true
				]
			);
			if ($collision->rows) throw new RuntimeException('Native anonymization alias already in use.');
			$this->write($id, $values + ['password' => self::INVALID_PASSWORD]);
			$this->verifyValues($this->lockAccount($id), $values);
			$this->verifyInvalidatedPassword($id);
		}
		);
	}

	/**
	 * Update only explicitly selected profile metadata, never login, ID or grants.
	 * @param int $id Verified native account ID.
	 * @param array $values Validated fullname and/or email.
	 * @return void
	 * @throws RuntimeException Retired or missing account; failed verification.
	 */
	public function rectify(int $id, array $values): void {
		$this->requireAccountId($id);
		if (!$values || array_diff(array_keys($values), ['fullname', 'email'])) {
			throw new RuntimeException('Invalid native account correction fields.');
		}
		foreach ($values as $key => $value) {
			if (!is_string($value) || strlen($value) > 255 || ($key === 'fullname' && trim($value) === '')
				|| ($key === 'email' && $value !== '' && !filter_var($value, FILTER_VALIDATE_EMAIL))) {
				throw new RuntimeException('Invalid native account correction value.');
			}
		}
		$this->dataqueryservice->runInTransaction(
			function() use ($id, $values): void {
			$row = $this->lockAccount($id);
			if (!in_array(
				(int)$row['mode'],
				[
					0,
					1,
					2
				],
				true
			)) throw new RuntimeException('Account unavailable.');
			$changed = array_filter(
				$values,
				static fn(
					$value,
					$key
				) => $value !== (string)$row[$key],
				ARRAY_FILTER_USE_BOTH
			);
			if (array_key_exists('email', $changed)) $changed['email_verified_at'] = null;
			if ($changed) $this->write($id, $changed);
			$this->verifyValues($this->lockAccount($id), $values + (array_key_exists('email', $changed) ? ['email_verified_at'=>null] : []));
		}
		);
	}

	private function requireAccountId(int $id): void {
		if ($id <= 1) throw new RuntimeException('Protected or invalid native account.');
	}

	private function lockAccount(int $id): array {
		$result = $this->execute(
			[
				'type' => 'select',
				'table' => self::TABLE,
				'fields' => $this->fields(self::TABLE, [...self::FIELDS, 'account_security']),
				'where' => $this->eq(self::TABLE, 'id', $id),
				'for_update' => true
			]
		);
		if (count($result->rows) !== 1) throw new RuntimeException('Native account unavailable.');
		$this->verifyAccount($result->rows[0], $id);
		return $result->rows[0];
	}

	private function verifyAccount(array $row, int $id): void {
		if ((string)($row['id'] ?? '') !== (string)$id || array_diff(self::FIELDS, array_keys($row))) {
			throw new RuntimeException('Native account projection incomplete.');
		}
	}

	/**
	 * Verify only the fixed invalidation marker under the existing row lock.
	 */
	private function verifyInvalidatedPassword(int $id): void {
		$result = $this->execute(
			[
				'type' => 'select',
				'table' => self::TABLE,
				'fields' => $this->fields(self::TABLE, ['id']),
				'where' => $this->and(
					[
						$this->eq(self::TABLE, 'id', $id),
						$this->eq(self::TABLE, 'password', self::INVALID_PASSWORD)
					]
				),
				'for_update' => true
			]
		);
		if (count($result->rows) !== 1 || (string)($result->rows[0]['id'] ?? '') !== (string)$id) {
			throw new RuntimeException('Native password invalidation not verified.');
		}
	}

	private function write(int $id, array $values): void {
		$result = $this->execute(
			[
				'type' => 'update',
				'table' => self::TABLE,
				'set' => $values,
				'where' => $this->eq(self::TABLE, 'id', $id),
				'limit' => 1
			]
		);
		if ($result->affectedRows !== 1) throw new RuntimeException('Native account update not verified.');
	}

	private function verifyValues(array $row, array $values): void {
		foreach ($values as $name => $value) {
			if (!array_key_exists($name, $row) || (string)$row[$name] !== (string)$value) {
				throw new RuntimeException('Native account update not verified.');
			}
		}
	}
}
