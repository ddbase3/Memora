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
use Base3\CoreFoundation\Usermanager\Permission;
use Base3\CoreFoundation\Authorization\Api\IAuthorizationService;
use Base3\CoreFoundation\Authorization\Dto\AuthorizationRequest;
use Base3\Memora\Api\IMemoraRoleResolver;
use Base3\Memora\Api\IMemoraQueryExtension;
use Base3\Memora\Dto\VerifiedResourceQuery;
use Base3\Memora\Query\EntryQueryExpression as Q;

class AccessExtension implements IMemoraQueryExtension, ISortable {

	private const DEFAULT_USER_ID = 1;

	public function __construct(
		private readonly IUsermanager $usermanager,
		private readonly IMemoraRoleResolver $roles,
		private readonly IAuthorizationService $authorization
	) {}

	public function isApplicable(array $options): bool {
		return !$this->isVerifiedTechnicalQuery($options) && !self::hasEntryAdminPermission($this->authorization);
	}

	public function applyToQuery(array $query, array $options): array {
		$query['where'][] = self::grantCondition($this->usermanager, $this->roles, false);
		return $query;
	}

	/**
	 * Native grant predicate, also used for the access projection of the same entries.
	 * Each grant is tested independently, so a group grant requires no user-grant row.
	 * @param IUsermanager $users Trusted current native actor.
	 * @param IMemoraRoleResolver $roles Existing native group membership resolver.
	 * @param bool $edit Whether a write-capable grant is required.
	 * @return array Structured predicate on the native entry ID.
	 */
	public static function grantCondition(IUsermanager $users, IMemoraRoleResolver $roles, bool $edit): array {
		$userTable = 'base3system_sysuseraccess';
		$groupTable = 'base3system_sysgroupaccess';
		$userId = (int)($users->getUser()?->id ?? 0);
		$publicModes = $edit ? ['moderator'] : ['visitor', 'moderator'];
		$ownModes = $edit ? ['moderator', 'owner'] : ['visitor', 'moderator', 'owner'];
		$conditions = [
			Q::entryIn(
				$userTable,
				'entry_id',
				Q::op(
					'AND',
					Q::op('=', Q::field($userTable, 'user_id'), self::DEFAULT_USER_ID),
					Q::op('IN', Q::field($userTable, 'mode'), ...$publicModes)
				)
			)
		];
		if ($userId > self::DEFAULT_USER_ID) $conditions[] = Q::entryIn(
			$userTable,
			'entry_id',
			Q::op(
				'AND',
				Q::op('=', Q::field($userTable, 'user_id'), $userId),
				Q::op('IN', Q::field($userTable, 'mode'), ...$ownModes)
			)
		);
		$groups = array_values(
			array_filter(
				array_map(
					'intval',
					$roles->getCurrentGroupIds()
				),
				static fn(int $id): bool => $id > 0
			)
		);
		if ($groups !== []) $conditions[] = Q::entryIn(
			$groupTable,
			'entry_id',
			Q::op(
				'AND',
				Q::op('IN', Q::field($groupTable, 'group_id'), ...$groups),
				Q::op(
					'IN',
					Q::field(
						$groupTable,
						'mode'
					),
					...($edit ? ['moderator'] : [
						'visitor',
						'moderator',
						'owner'
					])
				)
			)
		);
		return Q::combine('OR', $conditions);
	}

	public static function hasEntryAdminPermission(IAuthorizationService $authorization): bool {
		return $authorization->decide(
			new AuthorizationRequest(
				'base3',
				Permission::for('entry', 'admin')
			)
		)->isAllowed();
	}

	private function isVerifiedTechnicalQuery(array $options): bool {
		$marker = $options['__memora_verified_resource_query'] ?? null;
		return $marker instanceof VerifiedResourceQuery && is_array($options['filter'] ?? null) && $marker->matches($options['filter']);
	}

	public function processResult(array $rows, array $options): array { return $rows; }
	public function getPriority(): int { return 780; }
}
