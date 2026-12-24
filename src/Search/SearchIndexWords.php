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

namespace Base3\Memora\Search;

use Base3\PhpStack\Text\Phonetic\ColognePhonetic;

/**
 * Owns the legacy SQL index's text and numeric storage format, not the algorithm.
 */
final class SearchIndexWords {

	private const SEPARATORS = [
		"\n",
		"\r",
		"\t",
		'0',
		'1',
		'2',
		'3',
		'4',
		'5',
		'6',
		'7',
		'8',
		'9',
		'"',
		"'",
		'?',
		'!',
		'.',
		',',
		':',
		'°',
		'-',
		'(',
		')',
		'+',
		'#',
		'$',
		"\u{0080}",
		'%',
		'&',
		'/',
		'<',
		'>',
		'@'
	];
	private const ACCENTS = [
		'á' => 'a',
		'à' => 'a',
		'â' => 'a',
		'é' => 'e',
		'è' => 'e',
		'ê' => 'e',
		'í' => 'i',
		'ì' => 'i',
		'î' => 'i',
		'ó' => 'o',
		'ò' => 'o',
		'ô' => 'o',
		'ú' => 'u',
		'ù' => 'u',
		'û' => 'u',
		'å' => 'a',
		'ç' => 'c',
		'ñ' => 'n'
	];
	private const STOPWORDS = [
		'am',
		'in',
		'über',
		'auf',
		'unter',
		'bei',
		'seit',
		'seitdem',
		'um',
		'nach',
		'bis',
		'bisher',
		'von',
		'darauf',
		'für',
		'mit',
		'und',
		'oder',
		'aber',
		'weder',
		'noch',
		'als',
		'nachdem',
		'auch',
		'sogar',
		'nur',
		'alle',
		'allen',
		'allem',
		'all',
		'jede',
		'jeder',
		'jeden',
		'jedem',
		'jedenfalls',
		'weil',
		'wegen',
		'weshalb',
		'deshalb',
		'darum',
		'denn',
		'dann',
		'zu',
		'vor',
		'wie',
		'neben',
		'der',
		'die',
		'das',
		'ein',
		'eine',
		'einen',
		'einem',
		'den',
		'dem',
		'denen',
		'einer',
		'eines',
		'des',
		'dessen',
		'ich',
		'du',
		'er',
		'sie',
		'es',
		'wir',
		'ihr',
		'mir',
		'dir',
		'ihm',
		'seine',
		'seinen',
		'ihre',
		'ihrem',
		'uns',
		'unser',
		'unseren',
		'unserem',
		'euch',
		'euer',
		'eure',
		'euren',
		'eurem',
		'sein',
		'bin',
		'bist',
		'ist',
		'sind',
		'seid',
		'wäre',
		'wären',
		'sei',
		'werden',
		'werde',
		'wirst',
		'wird',
		'werdet',
		'haben',
		'habe',
		'hast',
		'hat',
		'habt',
		'hätten',
		'hättet',
		'hatte',
		'müssen',
		'muss',
		'musst',
		'müsst',
		'müsste',
		'müssten',
		'müsse',
		'können',
		'kann',
		'kannst',
		'könnt',
		'könnte',
		'könnten',
		'könne',
		'dürfen',
		'darf',
		'darfst',
		'dürft',
		'dürfte',
		'dürften',
		'dürfe',
		'sollen',
		'soll',
		'sollst',
		'sollt',
		'sollte',
		'sollten',
		'solle'
	];

	/**
	 * @return list<string> Unique decimal strings fitting the existing BIGINT UNSIGNED word column.
	 */
	public static function materialize(string $text): array {
		$text = strtolower(str_replace(self::SEPARATORS, ' ', strip_tags($text)));
		$words = [];
		foreach (explode(' ', $text) as $word) {
			if (strlen($word) < 3) continue;
			$word = strtr($word, self::ACCENTS);
			if (in_array($word, self::STOPWORDS, true)) continue;
			$code = ColognePhonetic::encode($word);
			if ($code === '' || $code === '0') continue;
			// Reversed codes preserve initial vowels; keep the prefix of the spoken word.
			$decimal = substr(strrev($code), -19);
			$words[$decimal] = $decimal;
		}
		return array_values($words);
	}

	/**
	 * No stopword or minimum length filtering: the user may still be typing a prefix.
	 */
	public static function queryCode(string $term): string {
		$term = strtr(strtolower(str_replace(self::SEPARATORS, '', trim($term))), self::ACCENTS);
		return substr(strrev(ColognePhonetic::encode($term)), -19);
	}

	/**
	 * @return list<string> Unquoted words are AND-combined. Quotation marks are separators, not phrase syntax.
	 */
	public static function terms(string $search): array {
		if (strlen($search) > 512) throw new \InvalidArgumentException('specialsearch.length');
		$parts = preg_split('/[\s,"]+/u', trim($search), -1, PREG_SPLIT_NO_EMPTY);
		if ($parts === false || count($parts) > 16) throw new \InvalidArgumentException('specialsearch.terms');
		return array_values(array_unique($parts));
	}
}
