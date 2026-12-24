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

use Base3\CoreFoundation\Usermanager\Api\IUsermanager;
use Base3\CoreFoundation\Authorization\Api\IAuthorizationService;
use Base3\CoreFoundation\Authorization\Dto\AuthorizationRequest;
use Base3\CoreFoundation\Authorization\Dto\ResourceReference;
use Base3\CoreFoundation\Usermanager\Permission;
use Base3\Memora\Api\IMemoraEntryWriteService;
use Base3\ResourceFoundation\Exception\AccessDeniedException;
use Base3\Memora\Api\IMemoraQueryService;
use Base3\ResourceFoundation\Api\IEntityActivityService;

class MemoraActivityService extends AbstractMemoraTableService implements IEntityActivityService {

	public function __construct(
		IMemoraQueryService $dataqueryservice,
		private readonly IUsermanager $usermanager,
		private readonly IMemoraEntryWriteService $entries,
		private readonly IAuthorizationService $authorization
	) {
		parent::__construct($dataqueryservice);
	}

	public function getLogs(int|string $entryId, array $options = []): array {
		$entryId = $this->requireId($entryId, 'entry');
		$limit = isset($options['limit']) ? max(1, (int)$options['limit']) : null;
		$direction = !empty($options['reverse']) ? 'DESC' : 'ASC';

		return $this->fetchRows(
			'base3system_syslog',
			['id', 'entry_id', 'user_id', 'action', 'datetime'],
			$this->eq('base3system_syslog', 'entry_id', $entryId),
			[['element' => $this->fld('base3system_syslog', 'datetime'), 'direction' => $direction]],
			$limit
		);
	}

	public function addLog(int|string $entryId, string $action, ?int $userId = null): void {
		$entryId = $this->requireId($entryId, 'entry');
		$action = trim($action);
		if ($action === '') {
			throw new \InvalidArgumentException('addLog requires a non-empty action.');
		}

		$this->insertRow(
			'base3system_syslog',
			[
				'entry_id' => $entryId,
				'user_id' => $this->resolveUserId($userId),
				'action' => $action,
				'datetime' => $this->now()
			]
		);
	}

	public function getComments(int|string $entryId, array $options = []): array {
		$entryId = $this->requireId($entryId, 'entry');
		$where = [$this->eq('base3system_syscomment', 'entry_id', $entryId)];

		if (array_key_exists('parent_id', $options)) {
			$parentId = $this->normalizeId($options['parent_id']);
			if ($parentId !== null) {
				$where[] = $this->eq('base3system_syscomment', 'parent_id', $parentId);
			}
		}

		$limit = isset($options['limit']) ? max(1, (int)$options['limit']) : null;
		$direction = !empty($options['reverse']) ? 'DESC' : 'ASC';

		return $this->fetchRows(
			'base3system_syscomment',
			['id', 'parent_id', 'entry_id', 'comment', 'user_id', 'datetime'],
			$this->and($where),
			[['element' => $this->fld('base3system_syscomment', 'datetime'), 'direction' => $direction]],
			$limit
		);
	}

	public function addComment(int|string $entryId, string $comment, ?int $parentId = null): int|string {
		$entryId = $this->requireId($entryId, 'entry');
		$comment = trim($comment);
		if ($comment === '') throw new \InvalidArgumentException('addComment requires a non-empty comment.');
		return $this->entries->withWriteTransaction(
			[$entryId],
			function() use ($entryId, $comment, $parentId): int|string {
			$userId = $this->requireCommentActor($entryId);
			if ($parentId !== null) {
				$parent = $this->readComment($this->requireId($parentId, 'parent comment'));
				if ((int)$parent['entry_id'] !== $entryId) throw new \InvalidArgumentException('Parent comment belongs to a different entry.');
			}
			$id = $this->insertRow(
				'base3system_syscomment',
				[
					'parent_id' => $parentId,
					'entry_id' => $entryId,
					'comment' => $comment,
					'user_id' => $userId,
					'datetime' => $this->now()
				]
			);
			if ($id === null || (int)$id <= 0) throw new \RuntimeException('Comment insertion did not return an ID.');
			return $id;
		}
		);
	}

	public function updateComment(int|string $commentId, string $comment): void {
		$commentId = $this->requireId($commentId, 'comment');
		$comment = trim($comment);
		if ($comment === '') throw new \InvalidArgumentException('updateComment requires a non-empty comment.');
		$this->mutateComment(
			$commentId,
			function(array $row) use ($commentId, $comment): void {
			$this->updateRows(
				'base3system_syscomment',
				['comment' => $comment],
				$this->eq(
					'base3system_syscomment',
					'id',
					$commentId
				),
				1
			);
		}
		);
	}

	public function deleteComment(int|string $commentId): void {
		$commentId = $this->requireId($commentId, 'comment');
		$this->mutateComment(
			$commentId,
			function(array $row) use ($commentId): void {
			if ($this->fetchRow(
				'base3system_syscomment',
				['id'],
				$this->eq(
					'base3system_syscomment',
					'parent_id',
					$commentId
				)
			)) throw new \RuntimeException('Remove replies before deleting their parent comment.');
			$this->deleteRows(
				'base3system_syscomment',
				$this->eq(
					'base3system_syscomment',
					'id',
					$commentId
				),
				1
			);
		}
		);
	}

	private function mutateComment(int $commentId, callable $operation): void {
		$row = $this->readComment($commentId);
		$entryId = (int)$row['entry_id'];
		$this->entries->withWriteTransaction(
			[$entryId],
			function() use ($commentId, $entryId, $operation): void {
			$this->requireCommentActor($entryId);
			$row = $this->readComment($commentId);
			if ((int)$row['entry_id'] !== $entryId) throw new \RuntimeException('Comment entry changed.');
			$operation($row);
		}
		);
	}

	private function readComment(int $commentId): array {
		$row = $this->fetchRow(
			'base3system_syscomment',
			[
				'id',
				'parent_id',
				'entry_id',
				'comment',
				'user_id',
				'datetime'
			],
			$this->eq(
				'base3system_syscomment',
				'id',
				$commentId
			)
		);
		if (!$row) throw new \RuntimeException('Comment not available.');
		return $row;
	}

	private function requireCommentActor(int $entryId): int {
		$user = $this->usermanager->getUser();
		$id = $this->normalizeId($user?->id ?? null);
		if ($id === null || $id <= 1 || !$this->authorization->decide(
			new AuthorizationRequest(
				'xrm',
				Permission::for('entry', 'edit'),
				new ResourceReference(
					'xrm',
					'entry',
					$entryId
				)
			)
		)->isAllowed()) throw new AccessDeniedException('Comment mutation denied.');
		return $id;
	}

	private function resolveUserId(?int $userId): int {
		if ($userId !== null) {
			$id = $this->normalizeId($userId);
			if ($id !== null) return $id;
		}

		$user = $this->usermanager->getUser();
		return $user && !empty($user->id) ? (int)$user->id : 1;
	}

	private function requireId(int|string $id, string $name): int {
		$id = $this->normalizeId($id);
		if ($id === null) {
			throw new \InvalidArgumentException('Invalid ' . $name . ' id.');
		}

		return $id;
	}
}
