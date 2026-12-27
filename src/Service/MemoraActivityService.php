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
use Base3\Memora\Query\EntryQueryExpression as Q;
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

	/**
	 * Read native entry logs only for the current actor with entry/view.
	 * @param int|string $entryId Native entry identifier.
	 * @param array<string,mixed> $options Existing query options; loadfullname=true includes the nullable stored author name.
	 * @return array<int,array<string,mixed>> Matching activity rows.
	 * @throws AccessDeniedException No explicit native view permission.
	 * @throws \InvalidArgumentException Invalid entry identifier.
	 * @throws \RuntimeException Query execution failure.
	 */
	public function getLogs(int|string $entryId, array $options = []): array {
		$entryId = $this->requireId($entryId, 'entry');
		$this->requireEntryView($entryId);
		return $this->readActivityRows(
			'base3system_syslog',
			['id', 'entry_id', 'user_id', 'action', 'datetime'],
			$this->eq('base3system_syslog', 'entry_id', $entryId),
			$options
		);
	}

	public function getActivitySummary(int|string $entryId): array {
		$id = $this->requireId($entryId, 'entry');
		$this->requireEntryView($id);
		$table = 'base3system_syslog';
		$entry = $this->eq($table, 'entry_id', $id);
		$options = ['limit' => 1, 'loadfullname' => true];
		$created = $this->readActivityRows(
			$table,
			['datetime'],
			$this->and([$entry, $this->eq($table, 'action', 'new')]),
			$options
		);
		$lastchanged = $this->readActivityRows(
			$table,
			['datetime'],
			$this->and([$entry, Q::op('!=', Q::utf8($this->fld($table, 'action')), Q::text('read'))]),
			$options + ['reverse' => true]
		);
		$comments = 'base3system_syscomment';
		$count = $this->execute([
			'type' => 'select',
			'table' => $comments,
			'fields' => [['element' => Q::fn('COUNT', $this->fld($comments, 'id')), 'alias' => 'total']],
			'where' => $this->eq($comments, 'entry_id', $id)
		])->rows;
		$total = $count[0]['total'] ?? null;
		if (count($count) !== 1 || (!is_int($total) && !is_string($total))
			|| !preg_match('/^(0|[1-9][0-9]*)$/D', (string)$total)
			|| (string)(int)$total !== (string)$total) {
			throw new \RuntimeException('Activity count query returned no valid total.');
		}
		return [
			'entry_id' => $entryId,
			'comment_count' => (int)$total,
			'created' => $this->summaryLog($created),
			'lastchanged' => $this->summaryLog($lastchanged)
		];
	}

	/**
	 * Validate the single projected native row, or confirm that no row exists.
	 * @return ?array{datetime:string,fullname:?string}
	 * @throws \RuntimeException If the native projection was not confirmed.
	 */
	private function summaryLog(array $rows): ?array {
		if ($rows === []) return null;
		$row = $rows[0] ?? null;
		if (count($rows) !== 1 || !is_array($row) || !is_string($row['datetime'] ?? null)
			|| $row['datetime'] === '' || !array_key_exists('fullname', $row)
			|| ($row['fullname'] !== null && !is_string($row['fullname']))) {
			throw new \RuntimeException('Activity summary log projection was not confirmed.');
		}
		return ['datetime' => $row['datetime'], 'fullname' => $row['fullname']];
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

	/**
	 * Read native entry comments only for the current actor with entry/view.
	 * @param int|string $entryId Native entry identifier.
	 * @param array<string,mixed> $options Existing query options; loadfullname=true includes the nullable stored author name.
	 * @return array<int,array<string,mixed>> Matching activity rows.
	 * @throws AccessDeniedException No explicit native view permission.
	 * @throws \InvalidArgumentException Invalid entry identifier.
	 * @throws \RuntimeException Query execution failure.
	 */
	public function getComments(int|string $entryId, array $options = []): array {
		$entryId = $this->requireId($entryId, 'entry');
		$this->requireEntryView($entryId);
		$where = [$this->eq('base3system_syscomment', 'entry_id', $entryId)];

		if (array_key_exists('parent_id', $options)) {
			$parentId = $this->normalizeId($options['parent_id']);
			if ($parentId !== null) {
				$where[] = $this->eq('base3system_syscomment', 'parent_id', $parentId);
			}
		}

		return $this->readActivityRows(
			'base3system_syscomment',
			['id', 'parent_id', 'entry_id', 'comment', 'user_id', 'datetime'],
			$this->and($where),
			$options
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

	/**
	 * Read already authorized activity rows using the declared native schema.
	 * The optional author projection is a LEFT JOIN: historical rows survive
	 * missing accounts and only the stored fullname is projected.
	 * @param string $table Native activity table.
	 * @param string[] $fields Existing activity fields.
	 * @param array $where Existing entry/parent predicate.
	 * @param array $options Existing activity read options.
	 * @return array<int,array<string,mixed>> Activity rows, with optional nullable fullname.
	 */
	private function readActivityRows(string $table, array $fields, array $where, array $options): array {
		$direction = !empty($options['reverse']) ? 'DESC' : 'ASC';
		$query = [
			'type' => 'select',
			'table' => $table,
			'fields' => $this->fields($table, $fields),
			'where' => $where,
			'order_by' => [
				['element' => $this->fld($table, 'datetime'), 'direction' => $direction],
				['element' => $this->fld($table, 'id'), 'direction' => $direction]
			]
		];
		if (isset($options['limit'])) $query['limit'] = max(1, (int)$options['limit']);
		if (($options['loadfullname'] ?? false) === true) {
			$query['fields'][] = [
				'element' => [
					'type' => 'fld',
					'table' => 'base3system_sysuser',
					'field' => 'fullname',
					'variant' => 'optional'
				],
				'alias' => 'fullname'
			];
		}
		return $this->execute($query)->rows;
	}

	/** Require an explicit decision at the native entry resource boundary. */
	private function requireEntryView(int $entryId): void {
		$decision = $this->authorization->decide(
			new AuthorizationRequest(
				'xrm',
				Permission::for('entry', 'view'),
				new ResourceReference('xrm', 'entry', $entryId)
			)
		);
		if (!$decision->isAllowed()) throw new AccessDeniedException('Entry activity read denied.');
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
