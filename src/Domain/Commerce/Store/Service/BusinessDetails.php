<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Commerce\Store\Service;

use TotalCMS\Domain\Seo\Service\SeoSettingsLoader;

/**
 * Who a receipt, an invoice and the footer of an email say they are from:
 * the business name and address of Settings → Commerce, and where those are
 * empty the Organization Name and address of the Site SEO settings. A site
 * without a store then enters its name and address once, where its
 * structured data already reads them.
 *
 * The tax ID is Commerce's alone (CommerceSettings::businessTaxId()): the
 * SEO settings have none.
 */
readonly class BusinessDetails
{
	/** A logo is shown 32 pixels high: asked for at three times that, for a dense screen. */
	private const array LOGO = ['h' => 96, 'fit' => 'max'];

	public function __construct(
		private CommerceSettings $commerce,
		private SeoSettingsLoader $seo,
	) {
	}

	/** Commerce's business name, else the Organization Name, else the site's name. */
	public function name(): string
	{
		return $this->commerce->ownBusinessName() ?: $this->organization('name') ?: $this->commerce->storeName();
	}

	/**
	 * The address as lines: Commerce's as it was typed, else the Site SEO
	 * address (street, city with region and postal code, country). `[]`
	 * when neither has one.
	 *
	 * @return list<string>
	 */
	public function address(): array
	{
		return $this->commerce->businessAddress() ?: $this->organization('address');
	}

	/**
	 * The store's logo as an absolute URL: the Logo of the Site SEO
	 * settings, else the site's Icon. The SEO settings are the one place a
	 * site keeps its logo. '' when it has neither, or the record cannot be
	 * read: a page then prints the store's name.
	 */
	public function logo(): string
	{
		try {
			return $this->seo->imageUrl('organizationLogo', self::LOGO) ?: $this->seo->imageUrl('icon', self::LOGO);
		} catch (\Throwable) {
			return '';
		}
	}

	/**
	 * @return ($what is 'name' ? string : list<string>)
	 */
	private function organization(string $what): string|array
	{
		try {
			$settings = $this->seo->load();

			return $what === 'name' ? $settings->organizationName : $settings->addressLines();
		} catch (\Throwable) {
			// A site whose SEO record cannot be read still has a name.
			return $what === 'name' ? '' : [];
		}
	}
}
