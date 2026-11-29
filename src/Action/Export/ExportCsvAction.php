<?php

declare(strict_types=1);

namespace TotalCMS\Action\Export;

use League\Csv\Writer;

readonly class ExportCsvAction extends ExportDownloadAction
{
	#[\Override]
	protected function format(): string
	{
		return 'CSV';
	}

	#[\Override]
	protected function contentType(): string
	{
		return 'text/csv';
	}

	#[\Override]
	protected function export(string $collection, array $params, bool $filtered): array
	{
		return $filtered
			? $this->objectExporter->exportFilteredObjectsForCsv($collection, $params)
			: $this->objectExporter->exportAllObjectsForCSv($collection);
	}

	#[\Override]
	protected function encode(array $objects): ?string
	{
		$csv = Writer::fromString('');
		$csv->insertAll($objects);

		return $csv->toString();
	}
}
