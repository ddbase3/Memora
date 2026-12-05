<?php declare(strict_types=1);

namespace Base3\Memora\Test\Service;

use Base3\CoreFoundation\State\Base\AbstractStateStore;

final class SearchIndexStateDouble extends AbstractStateStore {

	public array $values = [];

	public function get(string $key, mixed $default = null): mixed {
		return $this->values[$key] ?? $default;
	}

	public function set(string $key, mixed $value, ?int $ttlSeconds = null): void {
		$this->values[$key] = $value;
	}
}
