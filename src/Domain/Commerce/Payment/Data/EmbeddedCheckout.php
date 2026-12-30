<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Commerce\Payment\Data;

/**
 * What the store's pay page needs to mount a provider's checkout in itself.
 */
final readonly class EmbeddedCheckout
{
	/**
	 * @param array<string,string> $config     passed to the module's mount(); never a secret key
	 * @param string               $background the color the provider draws its form on, as `#rrggbb`, when the store
	 *                                         chose one; '' when the provider decides. The built-in pay page takes it
	 *                                         as its own, so the page and the form are one surface.
	 * @param bool                 $listsOrder whether the provider's form shows what is being bought and its total
	 *                                         itself. The built-in pay page then leaves its own list out, and
	 *                                         gives the form the width to put the two side by side.
	 */
	public function __construct(
		public string $moduleUrl,
		public array $config,
		public string $background = '',
		public bool $listsOrder = false,
	) {
	}

	/**
	 * What a page is given as `embed`.
	 *
	 * @return array{moduleUrl: string, config: array<string,string>, background: string, listsOrder: bool}
	 */
	public function forPage(): array
	{
		return ['moduleUrl' => $this->moduleUrl, 'config' => $this->config, 'background' => $this->background, 'listsOrder' => $this->listsOrder];
	}
}
