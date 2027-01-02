<?php declare(strict_types=1);

namespace Base3\Memora\Api;

/** Internal shared policy for schema-backed metadata in the native read/write pipeline. */
interface IMemoraMetadataTypes {

	/** @return array<string,array{schema:array,applicable:bool}> Definitions for the native descriptor. */
	public function describe(array $entry, string $language = ''): array;

	/** @return bool Whether the storage key is registered by a code-owned type. */
	public function isRegistered(string $name): bool;

	/**
	 * @return string Native storage encoding; registered values are JSON, legacy strings remain raw.
	 * @throws \InvalidArgumentException If a registered value violates its schema or entry scope.
	 */
	public function encode(string $name, mixed $value, array $entry): string;

	/**
	 * Decodes registered JSON values without scalar coercion; callers retain their established
	 * legacy decoding for unregistered keys. Invalid historical data stays visible.
	 * @return mixed The decoded value, or the stored value if it is not valid JSON.
	 */
	public function decode(string $name, string $raw): mixed;
}
