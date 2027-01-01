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

namespace Base3\Memora\Display;

use Base3\Memora\SettingsTab\CrmentriesSettingsTab;
use Base3\ClientStack\Service\RecordExport;
use Base3\CoreFoundation\Api\IAssetResolver;
use Base3\CoreFoundation\Api\IClassMap;
use Base3\CoreFoundation\Api\IDisplay;
use Base3\CoreFoundation\Api\IMvcView;
use Base3\CoreFoundation\Api\IRequest;
use Base3\CoreFoundation\Authorization\Api\IAuthorizationService;
use Base3\CoreFoundation\Authorization\Dto\AuthorizationRequest;
use Base3\CoreFoundation\Authorization\Dto\ResourceReference;
use Base3\CoreFoundation\LinkTarget\Api\ILinkTargetService;
use Base3\CoreFoundation\Translation\Api\ITranslation;
use Base3\CoreFoundation\Usermanager\Permission;
use Base3\ResourceFoundation\Api\IEntityActivityService;
use Base3\ResourceFoundation\Api\IEntityDataService;
use Base3\ResourceFoundation\Api\IEntityFileService;
use Base3\ResourceFoundation\Api\IEntityReadService;
use Base3\ResourceFoundation\Api\IEntityRelationService;
use Base3\ResourceFoundation\Api\IEntityStructureService;
use Base3\ResourceFoundation\Api\IEntityTransactionalWriteService;
use Base3\ResourceFoundation\Exception\AccessDeniedException;
use Base3\ResourceFoundation\Model\EntityFieldPolicy;
use InvalidArgumentException;
use Throwable;

/**
 * XRM settings presentation boundary. Native entity services own queries,
 * permissions, transactions and persistence.
 */
final class CrmEntriesDisplay implements IDisplay {

	private const PAGE_SIZE = 50;
	private const EXPORT_LIMIT = 1000;
	private const EXPORT_FIELDS = [
		'id' => 'id', 'uuid' => 'uuid', 'name' => 'name', 'type' => 'type',
		'typename' => 'typename', 'archive' => 'archive', 'dellock' => 'dellock',
		'connections' => 'connections', 'created' => 'created', 'changed' => 'changed',
		'tags' => 'tags'
	];
	private const LOAD = [
		'loadname' => true, 'name_lang_id' => 1, 'loadtype' => true,
		'loadtypename' => true, 'loadaccess' => true, 'loadtags' => true
	];

	public function __construct(
		private readonly IRequest $request,
		private readonly IMvcView $view,
		private readonly IAssetResolver $assets,
		private readonly ILinkTargetService $links,
		private readonly IClassMap $classMap,
		private readonly ITranslation $translation,
		private readonly IAuthorizationService $authorization,
		private readonly IEntityDataService $entries,
		private readonly IEntityReadService $read,
		private readonly IEntityTransactionalWriteService $write,
		private readonly IEntityStructureService $structure,
		private readonly IEntityActivityService $activity,
		private readonly IEntityRelationService $relations,
		private readonly IEntityFileService $files
	) {}

	public static function getName(): string {
		return 'crmentriesdisplay';
	}

	public function setData($data) {}

	public function getHelp(): string {
		return $this->text('description');
	}

	private function text(string $key): string {
		return $this->translation->translate('CrmEntries', 'crm_entries', $key);
	}

	private function allowed(string $operation, ?int $id = null): bool {
		return $this->authorization->decide(new AuthorizationRequest(
			'xrm',
			Permission::for('entry', $operation),
			$id === null ? null : new ResourceReference('xrm', 'entry', $id)
		))->isAllowed();
	}

	private function requireAllowed(string $operation, ?int $id = null): void {
		if (!$this->allowed($operation, $id)) throw new AccessDeniedException('Entry operation denied.');
	}

	public function getOutput(string $out = 'html', bool $final = false): string {
		try {
			$authorized = $this->authorization->decide(new AuthorizationRequest(
				$this->authorization->getDefaultAuthority(),
				Permission::for('feature', CrmentriesSettingsTab::getName())
			))->isAllowed();
			if (!$authorized) throw new AccessDeniedException('Feature denied.');
			if ($out === 'html') {
				$this->view->setPath(dirname(__DIR__, 2));
				$this->view->setTemplate('Display/CrmEntriesDisplay.php');
				$this->view->assign('instanceId', 'crm-entries-' . bin2hex(random_bytes(8)));
				$this->view->assign('endpoint', $this->links->getLink(['name' => self::getName(), 'out' => 'json']));
				$this->view->assign('exportEndpoint', $this->links->getLink(['name' => self::getName(), 'out' => 'export']));
				$this->view->assign('exportOptions', $this->exporter()->getOptions(self::EXPORT_FIELDS));
				$this->view->assign('resolve', fn(string $path): string => $this->assets->resolve($path));
				return $this->view->loadTemplate();
			}
			if (!in_array($out, ['json', 'export'], true)) throw new InvalidArgumentException('Invalid output.');
			if (!RecordExport::isSameOriginPost($this->request)) throw new AccessDeniedException('Request origin denied.');
			$body = $this->request->getJsonBody();
			if ($out === 'export') return $this->export($body, $final);
			return $this->json(['status' => 'ok', 'data' => $this->dispatch($body)]);
		} catch (Throwable $e) {
			$status = $e instanceof AccessDeniedException ? 403 : ($e instanceof InvalidArgumentException ? 400 : 500);
			http_response_code($status);
			$key = match ($status) { 403 => 'denied', 400 => 'invalid_request', default => 'request_failed' };
			return $out === 'json' ? $this->json(['status' => 'error', 'message' => $this->text($key)]) : '';
		}
	}

	private function json(array $data): string {
		if (!headers_sent()) {
			header('Content-Type: application/json; charset=utf-8');
			header('Cache-Control: private, no-store');
		}
		return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
	}

	private function id(mixed $value): int {
		if ((!is_int($value) && !is_string($value)) || !ctype_digit((string)$value)
			|| (int)$value <= 0 || (string)(int)$value !== (string)$value) throw new InvalidArgumentException('Invalid ID.');
		return (int)$value;
	}

	private function ids(mixed $values, int $max): array {
		if (!is_array($values) || !array_is_list($values) || !$values || count($values) > $max) throw new InvalidArgumentException('Invalid selection.');
		return array_values(array_unique(array_map(fn($id): int => $this->id($id), $values)));
	}

	private function string(mixed $value, int $max = 512, bool $required = false): string {
		if (!is_string($value) || strlen($value) > $max || !preg_match('//u', $value)) throw new InvalidArgumentException('Invalid text.');
		$value = trim($value);
		if ($required && $value === '') throw new InvalidArgumentException('Missing text.');
		return $value;
	}

	private function types(): array {
		$types = [];
		foreach ($this->structure->getTypes() as $row) {
			if ((int)$row['id'] > 1 && (string)$row['alias'] !== '') $types[] = (string)$row['alias'];
		}
		return $types;
	}

	/**
	 * Convert only grid-owned filters and displayed sort keys to native options.
	 * No caller-supplied query expressions, profiles, access flags or load flags.
	 */
	private function options(array $request, array $types): array {
		$filters = $request['filters'] ?? [];
		if (!is_array($filters) || array_diff(array_keys($filters), ['type', 'archive', 'tag', 'module'])) throw new InvalidArgumentException('Invalid filters.');
		$archive = $this->string($filters['archive'] ?? '');
		if (!in_array($archive, ['', 'none', 'archived'], true)) throw new InvalidArgumentException('Invalid archive filter.');
		$type = $this->string($filters['type'] ?? '');
		if ($type !== '' && !in_array($type, $types, true)) throw new InvalidArgumentException('Invalid type filter.');
		$options = self::LOAD + ['archive' => $archive === '' ? 'all' : $archive, 'type' => $type === '' ? $types : [$type]];
		foreach (['tag', 'module'] as $key) {
			$value = $this->string($filters[$key] ?? '');
			if ($value !== '') $options[$key] = $value;
		}
		$search = $this->string($request['search'] ?? '');
		if ($search !== '') $options['specialsearch'] = $search;
		$sort = $request['sort'] ?? 'id';
		$direction = $request['direction'] ?? 'desc';
		if (!in_array($sort, ['id', 'name', 'type', 'typename', 'archive', 'dellock', 'connections', 'created', 'changed'], true)
			|| !in_array($direction, ['asc', 'desc'], true)) throw new InvalidArgumentException('Invalid sort.');
		// Native readorder supports aliases of the selected name and type projections.
		if (in_array($sort, ['name', 'type', 'typename'], true)) {
			$options['readorder'] = [['element' => ['type' => 'fld', 'field' => $sort], 'direction' => strtoupper($direction)]];
		} else {
			$options['orderfield'] = $sort;
			$options['orderdir'] = strtoupper($direction);
		}
		return $options;
	}

	private function row(array $row): array {
		$result = array_intersect_key($row, self::EXPORT_FIELDS);
		$result['id'] = (string)$this->id($row['id']);
		foreach (['archive', 'dellock'] as $key) $result[$key] = (bool)(int)($row[$key] ?? 0);
		$result['connections'] = (int)($row['connections'] ?? 0);
		$result['tags'] = array_values(array_map('strval', $row['tags'] ?? []));
		$result['editable'] = ($row['access'] ?? 'none') === 'edit' && !$result['dellock'];
		return $result;
	}

	private function page(array $options, int $offset, int $limit = self::PAGE_SIZE): array {
		return $this->entries->getEntriesPage($options + ['limitoffset' => $offset, 'limitcount' => $limit]);
	}

	private function list(array $body): array {
		$types = $this->types();
		$options = $this->options($body, $types);
		$page = $body['page'] ?? 1;
		if (!is_int($page) || $page < 1 || $page > 200001 || ($body['pageSize'] ?? self::PAGE_SIZE) !== self::PAGE_SIZE) throw new InvalidArgumentException('Invalid page.');
		$result = $types === [] ? ['items' => [], 'total' => 0] : $this->page($options, ($page - 1) * self::PAGE_SIZE);
		return ['rows' => array_map($this->row(...), $result['items']), 'total' => $result['total']];
	}

	private function entry(int $id): array {
		$this->requireAllowed('view', $id);
		$row = $this->entries->getEntry($id, self::LOAD + ['archive' => 'all']);
		if (!$row) throw new AccessDeniedException('Entry unavailable.');
		$type = $this->structure->getType((string)($row['type'] ?? ''));
		if (!$type || (int)$type['id'] <= 1) throw new AccessDeniedException('Entry is not CRM content.');
		return $row;
	}

	private function fields(string $type): array {
		// Read and write catalogs already exclude schema-protected fields.
		$readable = array_column($this->read->getReadFields($type), null, 'field');
		return array_values(array_filter($this->write->getWriteFields($type), static fn(array $field): bool =>
			isset($readable['data.' . $field['field']]) && $field['type'] !== 'json'
		));
	}

	private function typedData(int $id): array {
		$result = $this->read->searchReadEntries(['entry_ids' => [$id]], ['data'], [], 1, 0);
		if (count($result['items']) !== 1 || (int)$result['items'][0]['entry_id'] !== $id) throw new AccessDeniedException('Entry unavailable.');
		return (array)$result['items'][0]['data'];
	}

	private function detail(int $id): array {
		$row = $this->entry($id);
		return ['entry' => $this->row($row), 'data' => $this->typedData($id), 'activity' => $this->activity->getActivitySummary($id)];
	}

	private function editor(array $body): array {
		$id = isset($body['id']) ? $this->id($body['id']) : null;
		$copy = ($body['copy'] ?? false) === true;
		if ($id === null || $copy) $this->requireAllowed('create');
		if ($id !== null && !$copy) $this->requireAllowed('edit', $id);
		$row = $id === null ? null : $this->entry($id);
		$type = $row === null ? $this->string($body['type'] ?? '', 512, true) : (string)$row['type'];
		if (!in_array($type, $this->types(), true) || (($copy || $id === null) && $type === 'file')) throw new InvalidArgumentException('Unsupported type.');
		$fields = $this->fields($type);
		return ['fields' => $fields, 'data' => $row === null ? [] : array_intersect_key($this->typedData($id), array_column($fields, null, 'field')),
			'name' => $row['name'] ?? '', 'type' => $type];
	}

	private function values(string $type, mixed $data, bool $create): array {
		if (!is_array($data)) throw new InvalidArgumentException('Invalid data.');
		$fields = array_column($this->fields($type), null, 'field');
		foreach ($data as $key => $value) {
			$field = $fields[$key] ?? null;
			if (!$field) throw new InvalidArgumentException('Unknown field.');
			if ($value === null) {
				if (!$field['nullable']) throw new InvalidArgumentException('Required field.');
				continue;
			}
			$kind = $field['type'];
			if (in_array($kind, EntityFieldPolicy::TEXT_TYPES, true)) {
				if (!is_string($value) || strlen($value) > 65536 || !preg_match('//u', $value)) throw new InvalidArgumentException('Invalid field text.');
			} elseif (in_array($kind, ['int', 'integer'], true)) {
				if (!is_int($value)) throw new InvalidArgumentException('Invalid integer.');
			} elseif (in_array($kind, EntityFieldPolicy::NUMERIC_TYPES, true)) {
				if ((!is_int($value) && !is_float($value)) || !is_finite((float)$value)) throw new InvalidArgumentException('Invalid number.');
			} elseif (in_array($kind, ['bool', 'boolean'], true)) {
				if (!is_bool($value)) throw new InvalidArgumentException('Invalid boolean.');
			} elseif (in_array($kind, EntityFieldPolicy::DATE_TYPES, true)) {
				$format = match ($kind) { 'date' => 'Y-m-d', 'time' => 'H:i:s', default => 'Y-m-d H:i:s' };
				$date = is_string($value) ? \DateTimeImmutable::createFromFormat('!' . $format, $value) : false;
				if (!$date || $date->format($format) !== $value) throw new InvalidArgumentException('Invalid date.');
			} else {
				throw new InvalidArgumentException('Unsupported field.');
			}
		}
		if ($create) foreach ($fields as $key => $field) {
			if ($field['required'] && !isset($data[$key])) throw new InvalidArgumentException('Missing required field.');
		}
		return $data;
	}

	private function save(array $body): array {
		$id = isset($body['id']) ? $this->id($body['id']) : null;
		$name = $this->string($body['name'] ?? '', 512, true);
		return $this->write->withWriteTransaction($id === null ? [] : [$id], function() use ($id, $name, $body): array {
			$this->requireAllowed($id === null ? 'create' : 'edit', $id);
			$type = $id === null ? $this->string($body['type'] ?? '', 512, true) : (string)$this->entry($id)['type'];
			if (!in_array($type, $this->types(), true) || ($id === null && $type === 'file')) throw new InvalidArgumentException('Unsupported type.');
			$data = $this->values($type, $body['data'] ?? [], $id === null);
			if ($id === null) {
				$id = $this->entries->createEntry(['type' => $type, 'name' => $name, 'data' => $data]);
			} else {
				$patch = ['setname' => $name];
				if ($data !== []) $patch['setdata'] = $data;
				$this->entries->updateEntry($id, $patch);
			}
			return ['id' => (string)$id];
		});
	}

	private function archive(array $body): array {
		$ids = $this->ids($body['ids'] ?? null, 100);
		$archived = $body['archive'] ?? null;
		if (!is_bool($archived)) throw new InvalidArgumentException('Invalid archive mode.');
		return $this->write->withWriteTransaction($ids, function() use ($ids, $archived): array {
			foreach ($ids as $id) {
				$this->requireAllowed('edit', $id);
				$this->entry($id);
			}
			foreach ($ids as $id) $this->entries->updateEntry($id, ['set' => ['archive' => (int)$archived]]);
			return ['count' => count($ids)];
		});
	}

	private function delete(int $id): array {
		$this->requireAllowed('edit', $id);
		$row = $this->entry($id);
		$deleted = $row['type'] === 'file' ? $this->files->deleteFile($id) : $this->entries->deleteEntry($id);
		if (!$deleted) throw new \RuntimeException('Deletion failed.');
		return ['id' => (string)$id];
	}

	private function relationPage(int $id): array {
		$this->entry($id);
		$types = $this->types();
		$result = $types === [] ? ['items' => [], 'total' => 0] : $this->page(self::LOAD + ['archive' => 'all', 'alloc' => $id, 'ignoreprofile' => true, 'type' => $types], 0);
		return ['rows' => array_map($this->row(...), $result['items']), 'total' => $result['total']];
	}

	private function connect(array $body, bool $remove): array {
		$id = $this->id($body['id'] ?? null);
		$peer = $this->id($body['peer'] ?? null);
		if ($id === $peer) throw new InvalidArgumentException('Self relation.');
		return $this->write->withWriteTransaction([$id, $peer], function() use ($id, $peer, $remove): array {
			$this->requireAllowed('edit', $id);
			$this->entry($id);
			$this->entry($peer);
			if ($remove) $this->relations->removeRelations($id, [$peer]);
			else $this->relations->addRelations($id, [$peer]);
			return ['id' => (string)$id];
		});
	}

	private function comments(int $id): array {
		$this->entry($id);
		return ['items' => $this->activity->getComments($id, ['limit' => 100, 'reverse' => true, 'loadfullname' => true]),
			'count' => $this->activity->getActivitySummary($id)['comment_count']];
	}

	private function comment(array $body): array {
		$id = $this->id($body['id'] ?? null);
		$this->requireAllowed('edit', $id);
		$this->entry($id);
		$comment = $this->string($body['comment'] ?? '', 16000, true);
		return ['id' => (string)$this->activity->addComment($id, $comment)];
	}

	private function dispatch(array $body): array {
		return match ($body['action'] ?? '') {
			'catalog' => ['types' => $this->types(), 'canCreate' => $this->allowed('create')],
			'list' => $this->list($body),
			'detail' => $this->detail($this->id($body['id'] ?? null)),
			'editor' => $this->editor($body),
			'save' => $this->save($body),
			'archive' => $this->archive($body),
			'delete' => $this->delete($this->id($body['id'] ?? null)),
			'relations' => $this->relationPage($this->id($body['id'] ?? null)),
			'connect' => $this->connect($body, false),
			'disconnect' => $this->connect($body, true),
			'comments' => $this->comments($this->id($body['id'] ?? null)),
			'comment' => $this->comment($body),
			default => throw new InvalidArgumentException('Unknown action.')
		};
	}

	private function exporter(): RecordExport {
		return new RecordExport($this->classMap, $this->text(...), fn(string $id): bool => ctype_digit($id) && (int)$id > 0 && (string)(int)$id === $id);
	}

	private function export(array $body, bool $final): string {
		return $this->exporter()->render(
			$body, self::EXPORT_FIELDS, 'id', 'crm-entries',
			function(string $scope, array $request) use ($body): array {
				$types = $this->types();
				if ($scope !== 'filtered') unset($request['search'], $request['filters']);
				$options = $this->options($request, $types);
				$rows = [];
				$bytes = 0;
				$append = static function(array $items) use (&$rows, &$bytes): void {
					foreach ($items as $item) {
						$bytes += strlen(json_encode($item, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
						if ($bytes > 5 * 1024 * 1024) throw new \LengthException('Too many bytes.');
						$rows[] = $item;
					}
				};
				if ($scope === 'selected') {
					if ($types === []) throw new InvalidArgumentException('Selection unavailable.');
					$ids = $this->ids($body['selectedRowIds'] ?? null, self::EXPORT_LIMIT);
					foreach (array_chunk($ids, self::PAGE_SIZE) as $chunk) {
						$page = $this->page($options + ['entry' => $chunk], 0);
						$append($page['items']);
					}
					$byId = array_column($rows, null, 'id');
					$rows = [];
					foreach ($ids as $id) {
						if (!isset($byId[$id])) throw new InvalidArgumentException('Selection no longer available.');
						$rows[] = $byId[$id];
					}
				} elseif ($types !== []) {
					$offset = 0;
					$total = null;
					do {
						$page = $this->page($options, $offset);
						if ($page['total'] > self::EXPORT_LIMIT) throw new \LengthException('Too many rows.');
						if ($total !== null && $total !== $page['total']) throw new \RuntimeException('Selection changed.');
						$total = $page['total'];
						$append($page['items']);
						$offset += count($page['items']);
					} while ($offset < $total && $page['items'] !== []);
					if (count($rows) !== $total || count(array_unique(array_column($rows, 'id'))) !== $total) throw new \RuntimeException('Incomplete export.');
				}
				return array_map($this->row(...), $rows);
			},
			static function(array $row, array $fields): array {
				$out = [];
				foreach ($fields as $key) $out[$key] = $row[$key] ?? null;
				return $out;
			},
			$final, 5 * 1024 * 1024
		);
	}
}
