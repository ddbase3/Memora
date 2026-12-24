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
use Base3\CoreFoundation\Authorization\Api\IAuthorizationService;
use Base3\Memora\Api\IMemoraRoleResolver;
use Base3\Memora\Api\IMemoraQueryExtension;
use Base3\Memora\Dto\VerifiedResourceQuery;

class LoadAccessExtension implements IMemoraQueryExtension, ISortable {

	public function __construct(
		private readonly IUsermanager $usermanager,
		private readonly IMemoraRoleResolver $roles,
		private readonly IAuthorizationService $authorization
	) {}

	public function isApplicable(array $options): bool {
		return !empty($options['loadaccess']) && !($options['__memora_verified_resource_query'] ?? null) instanceof VerifiedResourceQuery;
	}

	public function applyToQuery(array $query, array $options): array {
		$element = AccessExtension::hasEntryAdminPermission($this->authorization) ? 'edit' : [
			'type' => 'case',
			'cases' => [
				[
					'when' => AccessExtension::grantCondition(
						$this->usermanager,
						$this->roles,
						true
					),
					'then' => 'edit'
				],
				[
					'when' => AccessExtension::grantCondition(
						$this->usermanager,
						$this->roles,
						false
					),
					'then' => 'view'
				]
			],
			'else' => 'none'
		];
		$query['fields'][] = ['element' => $element, 'alias' => 'access'];
		return $query;
	}

	public function processResult(array $rows, array $options): array { return $rows; }
	public function getPriority(): int { return 970; }
}
