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

namespace Base3\Memora\Query;

use Base3\Memora\Api\IMemoraQueryService;
use Base3\ResourceFoundation\Api\IEntityStructureService;
use Base3\ResourceFoundation\Dto\FieldMetadata;

/**
 * Defines the readable field vocabulary from the installed native schema.
 */
final class EntryReadFields {

	public const TEXT_TYPES = ['string', 'text', 'varchar', 'char'];
	public const NUMERIC_TYPES = ['integer', 'int', 'float', 'double', 'decimal', 'number'];
	public const DATE_TYPES = ['date', 'datetime', 'timestamp', 'time'];

	private array $definitions = [];
	private ?array $typeRows = null;

	public const IDENTITY_FIELDS = ['entry_id', 'entry_uuid', 'type'];
	public const PROJECTION_SECTIONS = ['data', 'metadata', 'system_tags', 'access'];
	public const PROJECTION_FIELDS = [
		...self::IDENTITY_FIELDS,
		'name',
		'archive',
		'dellock',
		'created',
		'changed',
		'etag',
		...self::PROJECTION_SECTIONS
	];

	public function __construct(
		private readonly IMemoraQueryService $queries,
		private readonly IEntityStructureService $structure
	) {}

	/**
	 * @return array{table:string,primary:string,id:int,fields:array<string,FieldMetadata>}
	 */
	public function definition(string $type): array {
		if (isset($this->definitions[$type])) return $this->definitions[$type];
		$row = $this->typeRows === null ? $this->structure->getType($type) : ($this->typeRows[$type] ?? null);
		if (!$row || ($row['alias'] ?? '') !== $type || (int)$row['id'] <= 1) throw new \InvalidArgumentException('Unknown content type: ' . $type);
		$table = (string)($row['dbtable'] ?? '');
		$primary = (string)($row['primary'] ?? '');
		if ($table === '' || $primary === '') throw new \InvalidArgumentException('Type has no local payload schema.');
		$schema = $this->queries->getTable($table);
		$fields = [];
		if ($schema && !$schema->sensitive) {
			foreach ($schema->fields as $field) {
				if (!$field->sensitive && $field->name !== $primary && self::allowed(
					$type,
					$field->name
				)
					&& in_array(
						strtolower($field->type),
						[
							...self::TEXT_TYPES,
							...self::NUMERIC_TYPES,
							...self::DATE_TYPES,
							'boolean',
							'bool',
							'json'
						],
						true
					)) $fields[$field->name] = $field;
			}
		}
		return $this->definitions[$type] = [
			'table' => $table,
			'primary' => $primary,
			'id' => (int)$row['id'],
			'fields' => $fields
		];
	}

	public function types(): array {
		if ($this->typeRows === null) {
			$this->typeRows = [];
			foreach ($this->structure->getTypes() as $row) {
				if ((int)($row['id'] ?? 0) > 1 && (string)($row['alias'] ?? '') !== '') $this->typeRows[(string)$row['alias']] = $row;
			}
		}
		return array_keys($this->typeRows);
	}

	/**
	 * Validate one exact result projection using the installed readable field definitions.
	 * Identity is always present. Requested payload/metadata keys are null if absent on a row.
	 * A whole section and individual fields of that section cannot be selected together.
	 * @param string[] $requested Native record fields or data.FIELD / metadata.KEY.
	 * @param string[] $types Selection type aliases, if known.
	 * @return array{fields:array,include:array,data_keys:?array,data_by_type:?array,metadata_keys:?array}
	 * @throws \InvalidArgumentException Invalid or unavailable projection field.
	 */
	public function projection(array $requested, array $types): array {
		if (!array_is_list($requested) || count($requested) > 50) throw new \InvalidArgumentException('Projection supports up to 50 fields.');
		$fields = self::IDENTITY_FIELDS;
		$keys = ['data' => [], 'metadata' => []];
		foreach ($requested as $field) {
			if (!is_string($field) || $field === '' || strlen($field) > 512 || !preg_match(
				'//u',
				$field
			)) throw new \InvalidArgumentException('Invalid projection field.');
			if (in_array($field, self::PROJECTION_FIELDS, true)) {
				$fields[] = $field;
				continue;
			}
			[$section, $name] = array_pad(explode('.', $field, 2), 2, '');
			if (!isset($keys[$section]) || $name === '' || !self::allowedMetadataKey($name)) throw new \InvalidArgumentException('Unknown or unavailable projection field.');
			$keys[$section][] = $name;
		}
		foreach ($keys as $section => $names) {
			if ($names && in_array(
				$section,
				$fields,
				true
			)) throw new \InvalidArgumentException('Select a whole section or its individual fields, not both.');
			$keys[$section] = array_values(array_unique($names));
			if ($names) $fields[] = $section;
		}
		$dataByType = null;
		if ($keys['data']) {
			$dataByType = [];
			$known = [];
			$registered = $this->types();
			foreach ($types ? array_intersect($registered, $types) : $registered as $type) {
				$definition = $this->definition($type);
				$names = array_values(
					array_intersect(
						$keys['data'],
						array_keys($definition['fields'])
					)
				);
				$dataByType[$type] = $names;
				array_push($known, ...$names);
			}
			if (array_diff(
				$keys['data'],
				$known
			)) throw new \InvalidArgumentException('Unknown or unavailable typed projection field. Discover fields via the native catalog.');
		}
		return [
			'fields' => array_values(array_unique($fields)),
			'include' => array_values(
				array_intersect(
					self::PROJECTION_SECTIONS,
					$fields
				)
			),
			'data_keys' => $keys['data'] ?: null,
			'data_by_type' => $dataByType,
			'metadata_keys' => $keys['metadata'] ?: null
		];
	}

	/**
	 * Do not expose credentials, storage locators or inline binary content through generic reads.
	 */
	public static function allowed(string $type, string $name): bool {
		if (!self::allowedMetadataKey($name)) return false;
		if ($type === 'account' && ($name === 'description' || preg_match(
			'/^data[0-9]+$/iD',
			$name
		))) return false;
		if ($type === 'file' && in_array($name, ['tmpname', 'preview', 'content'], true)) return false;
		return true;
	}

	public static function allowedMetadataKey(string $name): bool {
		return preg_match('/password|passwd|secret|token|private.?key|credential|api.?key/i', $name) !== 1;
	}

	/**
	 * SQL predicate for the same metadata-key policy; used before grouping or comparing metadata.
	 */
	public static function metadataKeyCondition(array $field): array {
		return EntryQueryExpression::op(
			'=',
			EntryQueryExpression::op(
				'REGEXP',
				EntryQueryExpression::fn(
					'LOWER',
					EntryQueryExpression::utf8($field)
				),
				EntryQueryExpression::text('password|passwd|secret|token|private.?key|credential|api.?key')
			),
			0
		);
	}

	public static function normalize(mixed $value, string $type): mixed {
		if ($value === null) return null;
		return match (strtolower($type)) {
			'integer', 'int' => is_numeric($value) ? (int)$value : null,
			'float', 'double', 'decimal', 'number' => is_numeric($value) && is_finite((float)$value) ? (float)$value : null,
			'boolean', 'bool' => (bool)$value,
			'json' => is_string($value) ? self::redactJson(json_decode($value)) : self::redactJson($value),
			default => is_scalar($value) && preg_match('//u', (string)$value) ? (string)$value : null
		};
	}

	public static function redactJson(mixed $value): mixed {
		if (is_object($value) || (is_array($value) && !array_is_list($value))) {
			$out = new \stdClass();
			foreach ((array)$value as $key => $child) if (self::allowedMetadataKey((string)$key)) $out->{(string)$key} = self::redactJson($child);
			return $out;
		}
		if (is_array($value)) return array_map([self::class, 'redactJson'], $value);
		return is_scalar($value) || $value === null ? $value : null;
	}
}
