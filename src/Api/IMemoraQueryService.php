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

namespace Base3\Memora\Api;

use Base3\DataHawk\Api\ITransactionalQueryService;

use Base3\ResourceFoundation\Dto\QueryResult;

interface IMemoraQueryService extends ITransactionalQueryService {

	/**
	 * Executes the existing Memora query. An empty result is a successful empty query.
	 * @param array $queryJson Structured query definition.
	 * @return QueryResult Successful query result.
	 * @throws \RuntimeException On database execution failure.
	 * @throws \Base3\ResourceFoundation\Exception\AccessDeniedException
	 * @throws \Base3\ResourceFoundation\Exception\QueryValidationException
	 */
	public function executeQuery(array $queryJson): QueryResult;
}
