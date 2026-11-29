<?php

declare(strict_types=1);

namespace TotalCMS\Action\Export;

readonly class ExportJsonAction extends ExportDownloadAction
{
	#[\Override]
	protected function format(): string
	{
		return 'JSON';
	}

	#[\Override]
	protected function contentType(): string
	{
		return 'application/json';
	}

	#[\Override]
	protected function export(string $collection, array $params, bool $filtered): array
	{
		return $filtered
			? $this->objectExporter->exportFilteredObjectsForJson($collection, $params)
			: $this->objectExporter->exportAllObjectsForJson($collection);
	}

	#[\Override]
	protected function encode(array $objects): ?string
	{
		$json = json_encode($objects);

		return $json === false ? null : $json;
	}
}
