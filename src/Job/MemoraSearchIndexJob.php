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

namespace Base3\Memora\Job;

use Base3\CoreFoundation\Worker\Api\IJob;
use Base3\CoreFoundation\Logger\Api\ILogger;
use Base3\Memora\Service\MemoraSearchIndexService;

final class MemoraSearchIndexJob implements IJob {

	public function __construct(
		private readonly MemoraSearchIndexService $index,
		private readonly ILogger $logger
	) {}

	public static function getName(): string {
		return 'memorasearchindexjob';
	}

	public function isActive(): bool {
		return true;
	}

	public function getPriority(): int {
		return 1;
	}

	public function go(): string {
		try {
			return json_encode($this->index->runBatch(), JSON_THROW_ON_ERROR);
		} catch (\Throwable $error) {
			// The master worker must be able to run its other jobs after an index failure.
			$message = $error->getMessage();
			$reason = preg_match(
				'/^memora\.searchindex\.[a-z0-9_.]+$/D',
				$message
			) ? $message : 'memora.searchindex.failed';
			$this->logger->error(
				$reason,
				[
					'scope' => static::getName(),
					'exception_type' => get_class($error),
					'code' => $error->getCode()
				]
			);
			return json_encode(['error' => $reason], JSON_THROW_ON_ERROR);
		}
	}
}
