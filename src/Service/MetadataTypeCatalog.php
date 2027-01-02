<?php declare(strict_types=1);

namespace Base3\Memora\Service;

use Base3\CoreFoundation\Api\IClassMap;
use Base3\CoreFoundation\Util\Schema\JsonSchemaValidator;
use Base3\Memora\Api\IMemoraMetadataTypes;
use Base3\ResourceFoundation\Api\IEntityMetadataType;
use Base3\ResourceFoundation\Model\EntityFieldPolicy;

/** One catalog and validation policy for discovery and both native write extensions. */
final class MetadataTypeCatalog implements IMemoraMetadataTypes {

	/** @var array<string,IEntityMetadataType>|null */
	private ?array $types = null;

	public function __construct(private readonly IClassMap $classmap) {}

	private function types(): array {
		if ($this->types !== null) return $this->types;
		$types = [];
		foreach ($this->classmap->getInstancesByInterface(IEntityMetadataType::class) as $type) {
			$key = $type->getKey();
			if (!preg_match('/^[a-z][a-z0-9_]*$/D', $key) || !EntityFieldPolicy::allowedMetadataKey($key) || isset($types[$key])) {
				throw new \RuntimeException('Invalid or duplicate metadata type key.');
			}
			$types[$key] = $type;
		}
		ksort($types, SORT_STRING);
		return $this->types = $types;
	}

	public function describe(array $entry, string $language = ''): array {
		$definitions = [];
		foreach ($this->types() as $key => $type) {
			$definitions[$key] = [
				'schema' => $type->getEditorSchema($language),
				'applicable' => $type->isApplicable($entry)
			];
		}
		return $definitions;
	}

	public function isRegistered(string $name): bool {
		return isset($this->types()[$name]);
	}

	public function encode(string $name, mixed $value, array $entry): string {
		$type = $this->types()[$name] ?? null;
		if ($type === null && is_string($value)) return $value;
		if ($type !== null) {
			if (!$type->isApplicable($entry)) throw new \InvalidArgumentException('Metadata type is not applicable.');
			$schema = $type->getSchema();
			// PHP associative decoding cannot distinguish an empty object from an empty list.
			// Preserve the explicitly declared root object shape at the storage boundary.
			$value = $this->restoreJsonShape($value, $schema);
			if (!(new JsonSchemaValidator())->validate($value, $schema)['valid']) {
				throw new \InvalidArgumentException('Metadata value does not match its schema.');
			}
		}
		if (is_string($value) && ($type?->getSchema()['type'] ?? null) === 'string') return $value;
		return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	}

	private function restoreJsonShape(mixed $value, array $schema): mixed {
		// Native microservice parameters arrive as associative arrays. Recover only explicitly
		// declared object shapes, including nested empty objects; leave lists and scalars intact.
		if (($schema['type'] ?? null) === 'object' && ($value === [] || is_object($value) || (is_array($value) && !array_is_list($value)))) {
			$result = new \stdClass();
			foreach ((array)$value as $key => $child) {
				$spec = $schema['properties'][$key] ?? $schema['additionalProperties'] ?? [];
				$result->{(string)$key} = $this->restoreJsonShape($child, is_array($spec) ? $spec : []);
			}
			return $result;
		}
		if (($schema['type'] ?? null) === 'array' && is_array($value) && array_is_list($value) && is_array($schema['items'] ?? null)) {
			return array_map(fn($child) => $this->restoreJsonShape($child, $schema['items']), $value);
		}
		return $value;
	}

	public function decode(string $name, string $raw): mixed {
		$type = $this->types()[$name] ?? null;
		// Native string fields are stored as plain text, including numeric identifiers.
		if ($type !== null && ($type->getSchema()['type'] ?? null) === 'string') return $raw;
		$decoded = json_decode($raw);
		return json_last_error() === JSON_ERROR_NONE ? $decoded : $raw;
	}
}
