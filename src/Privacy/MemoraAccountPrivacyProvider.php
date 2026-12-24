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

namespace Base3\Memora\Privacy;

use Base3\Core\Usermanager\Base3System\Base3SystemUsermanager;
use Base3\CoreFoundation\Authorization\Api\IAuthorizationService;
use Base3\CoreFoundation\Configuration\Api\IConfiguration;
use Base3\CoreFoundation\Privacy\Base\AbstractPrivacyProvider;
use Base3\CoreFoundation\Privacy\Dto\PrivacyOperation;
use Base3\CoreFoundation\Privacy\Dto\PrivacyOutcome;
use Base3\CoreFoundation\Privacy\Dto\PrivacyProcessingInformation;
use Base3\CoreFoundation\Privacy\Dto\PrivacyProviderRequest;
use Base3\CoreFoundation\Privacy\Dto\PrivacyProviderResult;
use Base3\CoreFoundation\Privacy\Dto\PrivacySubject;
use Base3\CoreFoundation\Translation\Api\ITranslation;
use Base3\CoreFoundation\Usermanager\Api\IUsermanager;
use Base3\Memora\Service\MemoraAccountService;
use RuntimeException;

/**
 * Native account owner participation, not a claim of full XRM data coverage.
 */
final class MemoraAccountPrivacyProvider extends AbstractPrivacyProvider {

	public function __construct(
		private readonly MemoraAccountService $accounts,
		private readonly IUsermanager $users,
		private readonly IAuthorizationService $authorization,
		private readonly IConfiguration $configuration,
		private readonly ITranslation $translation
	) {}

	public static function getName(): string {
		return 'memoraaccountprivacyprovider';
	}

	private function account(PrivacySubject $subject): ?int {
		$instance = $this->configuration->getString('privacydesk', 'instance_id');
		if ($instance === '' || $subject->instance !== $instance
			|| $subject->authority !== $this->authorization->getDefaultAuthority()) {
			throw new RuntimeException('Privacy subject is outside this installation.');
		}
		if (!$this->users instanceof Base3SystemUsermanager || $subject->account === null) return null;
		$value = (string)$subject->account->id;
		if (!ctype_digit($value) || (int)$value <= 1 || (string)(int)$value !== $value) return null;
		return (int)$value;
	}

	public function describe(PrivacySubject $subject): array {
		if ($this->account($subject) === null) return [];
		return [
			new PrivacyProcessingInformation(
				'native_xrm_account',
				$this->translation->translate('MemoraPrivacy', 'processing', 'purpose'),
				[
					'native_account',
					'login',
					'display_name',
					'email',
					'language',
					'account_mode',
					'native_references'
				],
				['native_account', 'account_administration'],
				['authorized_account', 'authorized_operators'],
				$this->translation->translate('MemoraPrivacy', 'processing', 'retention')
			)
		];
	}

	public function getCapabilities(PrivacySubject $subject): array {
		if ($this->account($subject) === null) return [];
		return [
			PrivacyOperation::INFORMATION,
			PrivacyOperation::ACCESS,
			PrivacyOperation::PORTABILITY,
			PrivacyOperation::RECTIFICATION,
			PrivacyOperation::ACCOUNT_ANONYMIZATION
		];
	}

	public function execute(PrivacyProviderRequest $request): PrivacyProviderResult {
		$id = $this->account($request->request->subject);
		if ($id === null || $request->cursor !== null) {
			return new PrivacyProviderResult(PrivacyOutcome::UNAVAILABLE, 'native_account_unavailable');
		}
		$operation = $request->request->operation;
		$scope = $request->request->parameters['Memora'] ?? [];
		if ($operation === PrivacyOperation::ACCOUNT_ANONYMIZATION) {
			// The existing workflow authorizes the reviewer and originating actor.
			// Do not accept self-execution, external IDs, other owner scopes, or raw changes.
			$actor = $request->request->actor;
			if ($actor->authority !== $request->request->subject->authority || $actor->kind !== 'user'
				|| (string)$actor->id === (string)$id
				|| array_diff(array_keys($request->request->parameters), ['note'])) {
				return new PrivacyProviderResult(PrivacyOutcome::UNSUPPORTED, 'owner_review_required');
			}
			$this->accounts->anonymize($id);
			return new PrivacyProviderResult(
				PrivacyOutcome::COMPLETE,
				'native_account_anonymized_records_retained'
			);
		}
		if ($operation === PrivacyOperation::INFORMATION) {
			return new PrivacyProviderResult(
				PrivacyOutcome::COMPLETE,
				'',
				array_map(
					static fn(PrivacyProcessingInformation $activity): array => get_object_vars($activity),
					$this->describe($request->request->subject)
				)
			);
		}
		if (!is_array($scope)) return new PrivacyProviderResult(
			PrivacyOutcome::UNSUPPORTED,
			'owner_review_required'
		);
		if (in_array($operation, [PrivacyOperation::ACCESS, PrivacyOperation::PORTABILITY], true)
			&& $scope === ['scope' => 'native_account']) {
			$row = $this->accounts->account($id);
			if ($row === null) return new PrivacyProviderResult(
				PrivacyOutcome::UNAVAILABLE,
				'native_account_unavailable'
			);
			if ($operation === PrivacyOperation::PORTABILITY) unset($row['mode']);
			return new PrivacyProviderResult(PrivacyOutcome::COMPLETE, 'native_account_projection', [$row]);
		}
		if ($operation === PrivacyOperation::RECTIFICATION && ($scope['scope'] ?? null) === 'native_account'
			&& array_diff(
				array_keys($scope),
				[
					'scope',
					'values'
				]
			) === [] && is_array($scope['values'] ?? null)) {
			$this->accounts->rectify($id, $scope['values']);
			return new PrivacyProviderResult(PrivacyOutcome::COMPLETE, 'native_account_corrected');
		}
		return new PrivacyProviderResult(PrivacyOutcome::UNSUPPORTED, 'owner_review_required');
	}
}
