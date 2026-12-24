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

/**
 * Structured DataHawk expressions shared by the native entry query extensions.
 */
final class EntryQueryExpression {

	public const ENTRY = 'base3system_sysentry';

	public static function field(string $table, string $field): array {
		return ['type' => 'fld', 'table' => $table, 'field' => $field];
	}

	public static function op(string $operator, mixed ...$params): array {
		return ['type' => 'op', 'operator' => $operator, 'params' => $params];
	}

	public static function fn(string $name, mixed ...$params): array {
		return ['type' => 'fn', 'function' => $name, 'params' => $params];
	}

	/**
	 * User text is a UTF-8 literal, never a SQL identifier, function or fragment.
	 */
	public static function text(string $value): array {
		if ($value === '') return self::fn('CAST', '', 'CHAR CHARACTER SET utf8mb4');
		return self::fn(
			'CAST',
			self::fn(
				'CHAR',
				...array_values(
					unpack(
						'C*',
						$value
					)
				)
			),
			'CHAR CHARACTER SET utf8mb4'
		);
	}

	public static function utf8(array $field): array {
		return self::fn('CAST', $field, 'CHAR CHARACTER SET utf8mb4');
	}

	/**
	 * Compare native text identifiers without mixing implicit column and literal collations.
	 */
	public static function textEquals(array $field, string $value): array {
		return self::op('=', self::utf8($field), self::text($value));
	}

	/**
	 * @param string[] $values Nonempty list of native text identifiers.
	 */
	public static function textIn(array $field, array $values): array {
		if ($values === []) throw new \InvalidArgumentException('Text selection must not be empty.');
		return self::op('IN', self::utf8($field), ...array_map([self::class, 'text'], $values));
	}

	public static function contains(array $field, string $value): array {
		return self::op('>', self::fn('LOCATE', self::text($value), self::utf8($field)), 0);
	}

	public static function combine(string $operator, array $conditions): array {
		if ($conditions === []) return self::op('=', 1, $operator === 'AND' ? 1 : 0);
		return count($conditions) === 1 ? $conditions[0] : self::op($operator, ...$conditions);
	}

	public static function subquery(string $table, string $field, array $where): array {
		return [
			'type' => 'subquery',
			'query' => [
				'type' => 'select',
				'table' => $table,
				'fields' => [['element' => self::field($table, $field)]],
				'where' => $where
			]
		];
	}

	public static function entryIn(string $table, string $field, array $where, bool $negate = false): array {
		return self::op(
			$negate ? 'NOT IN' : 'IN',
			self::field(
				self::ENTRY,
				'id'
			),
			self::subquery(
				$table,
				$field,
				$where
			)
		);
	}

	public static function tag(string $tag): array {
		$table = 'base3system_systag';
		return self::entryIn($table, 'entry_id', self::textEquals(self::field($table, 'tag'), $tag));
	}

	/**
	 * Native module membership: type (when specified) AND every required system tag. Additional tags never exclude an entry.
	 */
	public static function moduleCondition(?int $typeId, array $tags): array {
		$conditions = $typeId === null ? [] : [self::op('=', self::field(self::ENTRY, 'type_id'), $typeId)];
		foreach ($tags as $tag) $conditions[] = self::tag($tag);
		return self::combine($conditions === [] ? 'OR' : 'AND', $conditions);
	}
}
