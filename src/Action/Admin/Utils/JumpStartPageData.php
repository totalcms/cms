<?php

declare(strict_types=1);

namespace TotalCMS\Action\Admin\Utils;

use Psr\Http\Message\ServerRequestInterface;
use TotalCMS\Domain\Collection\Data\CollectionData;
use TotalCMS\Domain\Collection\Service\CollectionLister;
use TotalCMS\Domain\Package\Export\Service\PackageSharer;
use TotalCMS\Domain\Schema\Service\SchemaLister;
use TotalCMS\Domain\Template\Service\TemplateLister;

/** The JumpStart export/import utility's pickers. */
final readonly class JumpStartPageData implements UtilsPageData
{
	/** A collection up to this size offers its objects one by one. */
	public const int PICK_LIMIT = 200;

	public function __construct(
		private SchemaLister $schemaLister,
		private CollectionLister $collectionLister,
		private PackageSharer $sharer,
		private TemplateLister $templateLister,
	) {
	}

	#[\Override]
	public function build(ServerRequestInterface $request, string $page, string $action): array
	{
		// The picker shows collection names, so sort by name: the lister's
		// order is by id, which reads as random once names and ids diverge.
		// Case-folded before comparing — strnatcasecmp folds via LC_CTYPE and
		// orders non-ASCII names differently per machine.
		$collections = $this->collectionLister->listAllCollections();
		usort($collections, static fn (CollectionData $a, CollectionData $b): int => strnatcmp(mb_strtolower($a->name), mb_strtolower($b->name)));

		return [
			'jumpstartData' => [
				// Only custom schema *definitions* are exported (exportCustomSchemas),
				// so the picker lists custom schemas only — reserved/extension schemas
				// would be non-functional choices. Collections list all (reserved
				// collections' objects DO export).
				'schemas'     => $this->schemaLister->listCustomSchemas(),
				'collections' => $collections,
			],
			// The export form: every collection with its size and, when it can
			// never go into a share, why; and the Site Builder templates.
			'candidates' => $this->sharer->candidates(),
			'templates'  => $this->templateLister->listBuilderTemplates(null, true),
			'pickLimit'  => self::PICK_LIMIT,
		];
	}
}
