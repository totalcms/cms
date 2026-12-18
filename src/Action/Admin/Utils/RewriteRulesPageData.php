<?php

declare(strict_types=1);

namespace TotalCMS\Action\Admin\Utils;

use Psr\Http\Message\ServerRequestInterface;
use TotalCMS\Domain\RewriteRules\Service\RewriteRulesForm;
use TotalCMS\Domain\RewriteRules\Service\RewriteRulesInstaller;
use TotalCMS\Domain\Setup\Service\ServerConfigAdvisor;

/** Utilities → Rewrite Rules: the state of the site's .htaccess and the rules to show. */
final readonly class RewriteRulesPageData implements UtilsPageData
{
	public function __construct(
		private RewriteRulesInstaller $installer,
		private RewriteRulesForm $form,
		private ServerConfigAdvisor $advisor,
	) {
	}

	#[\Override]
	public function build(ServerRequestInterface $request, string $page, string $action): array
	{
		return ['rewriteRules' => [
			'status' => $this->installer->status(),
			'notice' => $this->form->notice(),
			'apache' => $this->advisor->apacheRewrite(),
			'nginx'  => $this->advisor->nginxConfig(),
		]];
	}
}
