<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Seo;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use TotalCMS\Domain\Builder\Data\RouteMatch;
use TotalCMS\Domain\Builder\Service\PageRouter;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Object\Data\ObjectData;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Seo\Data\SeoSettings;
use TotalCMS\Domain\Seo\Service\SeoSettingsLoader;
use TotalCMS\Domain\Settings\Services\SettingsFetcher;
use TotalCMS\Domain\Twig\Adapter\MediaTwigAdapter;
use TotalCMS\Support\Config;

/**
 * The loader is the single reader of the `seo-site` singleton record. It has to
 * survive a site that has never provisioned the collection, one that has the
 * collection but no record yet, and it has to hand SeoSettings absolute image
 * URLs rather than the raw image objects the record stores.
 */
#[AllowMockObjectsWithoutExpectations]
final class SeoSettingsLoaderTest extends TestCase
{
	/**
	 * @param array<string,mixed>|null $record        null = the record cannot be fetched
	 * @param array<string,mixed>      $general       the General settings section
	 * @param bool                     $resolveImages whether the media adapter returns a path
	 */
	private function loader(bool $collectionExists, ?array $record, array $general = [], bool $resolveImages = false, string $url = 'https://example.com', ?RouteMatch $manifestMatch = null): SeoSettingsLoader
	{
		$collections = $this->createMock(CollectionFetcher::class);
		$collections->expects($this->atLeastOnce())->method('collectionExists')->with('seo-site')->willReturn($collectionExists);

		$objects = $this->createMock(ObjectFetcher::class);
		if ($record === null) {
			$objects->method('fetchObject')->willThrowException(new \UnexpectedValueException('Unable to fetch object seo-site/seo-site'));
		} else {
			$object = $this->createStub(ObjectData::class);
			$object->method('toArray')->willReturn($record);
			$objects->expects($this->atLeastOnce())->method('fetchObject')->with('seo-site', 'seo-site')->willReturn($object);
		}

		$media = $this->createStub(MediaTwigAdapter::class);
		// The transform is per-property: a share image is cropped to Open Graph's
		// 1.91:1, a logo is only bounded in width. Return a path that names the
		// transform it was handed so the assertions can tell them apart.
		$media->method('imagePath')->willReturnCallback(
			static function (string|array|null $record, array $transform, array $options) use ($resolveImages): string {
				if (!$resolveImages) {
					return '';
				}
				$suffix = match (true) {
					$transform === SeoSettings::OG_IMAGE   => '?w=1200&h=630&fit=crop-focalpoint',
					$transform === SeoSettings::LOGO_IMAGE => '?w=600&fit=max',
					$transform === SeoSettings::ICON_32    => '?w=32&h=32&fit=crop-focalpoint&fm=png',
					$transform === SeoSettings::ICON_192   => '?w=192&h=192&fit=crop-focalpoint&fm=png',
					$transform === SeoSettings::ICON_512   => '?w=512&h=512&fit=crop-focalpoint&fm=png',
					$transform === SeoSettings::TOUCH_ICON => '?w=180&h=180&fit=crop-focalpoint&fm=png',
					// The Icon standing in for the touch icon: inset on a colored tile.
					isset($transform['bg'], $transform['border']) => '?w=140&h=140&fit=crop-focalpoint&fm=png&bg=' . $transform['bg'] . '&border=' . $transform['border'],
					default                                       => '?unexpected',
				};

				return '/imageworks/seo-site/seo-site/' . (string)($options['property'] ?? '') . '.jpg' . $suffix;
			},
		);

		$settings = $this->createStub(SettingsFetcher::class);
		$settings->method('loadSection')->willReturnMap([['general', $general]]);

		// Config has a heavy constructor — build the shell and inject.
		/** @var Config $config */
		$config         = (new \ReflectionClass(Config::class))->newInstanceWithoutConstructor();
		$config->domain = 'example.com';
		$config->url    = $url;

		$pages = $this->createMock(PageRouter::class);
		$pages->expects($this->atLeastOnce())->method('match')->with('/manifest.webmanifest')->willReturn($manifestMatch);

		return new SeoSettingsLoader($collections, $objects, $media, $settings, $config, $pages);
	}

	public function testLinksTheManifestOnlyWhenABuilderPageOwnsItsRoute(): void
	{
		$page = new RouteMatch('pages/manifest.twig', ['id' => 'manifest', 'route' => '/manifest.webmanifest']);
		$this->assertSame('https://example.com/manifest.webmanifest', $this->loader(false, null, [], false, 'https://example.com', $page)->load()->manifest);

		// No page: no link. A collection URL pattern that swallows the path,
		// or a page that redirects, is not a manifest either.
		$this->assertSame('', $this->loader(false, null)->load()->manifest);
		$collection = new RouteMatch('pages/blog.twig', ['id' => 'manifest.webmanifest'], [], 'blog');
		$this->assertSame('', $this->loader(false, null, [], false, 'https://example.com', $collection)->load()->manifest);
		$redirect = new RouteMatch('pages/manifest.twig', ['id' => 'manifest'], [], null, 301, '/elsewhere');
		$this->assertSame('', $this->loader(false, null, [], false, 'https://example.com', $redirect)->load()->manifest);
	}

	public function testDefaultsWhenTheCollectionDoesNotExist(): void
	{
		$settings = $this->loader(false, null, ['siteName' => 'General Name'])->load();

		$this->assertSame('General Name', $settings->siteName);
		$this->assertSame('https://example.com', $settings->baseUrl);
		$this->assertSame('', $settings->defaultImage);
	}

	public function testDefaultsWhenTheRecordHasNeverBeenSaved(): void
	{
		// The collection exists but the operator has not saved the record yet —
		// fetchObject throws rather than returning null.
		$settings = $this->loader(true, null, ['siteName' => 'General Name'])->load();

		$this->assertSame('General Name', $settings->siteName);
		$this->assertSame('https://example.com', $settings->baseUrl);
	}

	public function testTheBaseUrlFallbackKeepsTheRequestScheme(): void
	{
		// A local site over plain http must not claim https canonicals: the
		// fallback takes the scheme the config detected. The host is the
		// configured domain, not the detected one — `config->url` is built
		// before a site's `domain` override lands, so only its scheme is trusted.
		$settings = $this->loader(false, null, [], false, 'http://detected.local')->load();

		$this->assertSame('http://example.com', $settings->baseUrl);
	}

	public function testTheBaseUrlFallbackAssumesHttpsWithoutARequest(): void
	{
		$settings = $this->loader(false, null, [], false, '')->load();

		$this->assertSame('https://example.com', $settings->baseUrl);
	}

	public function testASavedBaseUrlStillWinsOverTheRequest(): void
	{
		$settings = $this->loader(true, ['baseUrl' => 'https://www.bistro.test'], [], false, 'http://totalcms.local')->load();

		$this->assertSame('https://www.bistro.test', $settings->baseUrl);
	}

	public function testFallsBackToTheDomainWhenNothingNamesTheSite(): void
	{
		$this->assertSame('example.com', $this->loader(false, null)->load()->siteName);
	}

	public function testReadsTheSingletonRecordAndResolvesImagesToAbsoluteUrls(): void
	{
		$settings = $this->loader(
			true,
			[
				'siteName'         => 'Bistro',
				'baseUrl'          => 'https://www.bistro.test/',
				'defaultImage'     => ['name' => 'share.jpg', 'size' => 10],
				'organizationLogo' => ['name' => '', 'size' => 0],
			],
			[],
			true,
		)->load();

		$this->assertSame('Bistro', $settings->siteName);
		$this->assertSame('https://www.bistro.test', $settings->baseUrl);
		$this->assertSame('https://www.bistro.test/imageworks/seo-site/seo-site/defaultImage.jpg?w=1200&h=630&fit=crop-focalpoint', $settings->defaultImage);
		$this->assertSame('', $settings->organizationLogo);
	}

	public function testResolvesTheIconSetFromOneUploadWithTheTouchIconFallingBackToIt(): void
	{
		// One square PNG feeds every size. With no Touch Icon of its own the
		// 180px touch icon is cut from the Icon — silently, by design, so a site
		// with one upload works and the field's help says why to add a second.
		$settings = $this->loader(
			true,
			['baseUrl' => 'https://bistro.test', 'icon' => ['name' => 'icon.png', 'size' => 1]],
			[],
			true,
		)->load();

		$this->assertSame('https://bistro.test/imageworks/seo-site/seo-site/icon.jpg?w=32&h=32&fit=crop-focalpoint&fm=png', $settings->icon32);
		$this->assertSame('https://bistro.test/imageworks/seo-site/seo-site/icon.jpg?w=192&h=192&fit=crop-focalpoint&fm=png', $settings->icon192);
		$this->assertSame('https://bistro.test/imageworks/seo-site/seo-site/icon.jpg?w=512&h=512&fit=crop-focalpoint&fm=png', $settings->icon512);
		// No Theme Color: the Icon stands in over black, as iOS would paint it.
		$this->assertSame('https://bistro.test/imageworks/seo-site/seo-site/icon.jpg?w=140&h=140&fit=crop-focalpoint&fm=png&bg=000000&border=20,000000,expand', $settings->touchIcon);
		$this->assertSame('', $settings->iconSvg);
		$this->assertSame('icon', $settings->touchIconProperty);
		$this->assertTrue($settings->hasIcons());
	}

	public function testTheIconStandingInForTheTouchIconIsPaintedOverTheThemeColor(): void
	{
		$settings = $this->loader(
			true,
			['baseUrl' => 'https://bistro.test', 'icon' => ['name' => 'icon.png', 'size' => 1], 'themeColor' => ['hex' => '#090E1B']],
			[],
			true,
		)->load();

		$this->assertSame('https://bistro.test/imageworks/seo-site/seo-site/icon.jpg?w=140&h=140&fit=crop-focalpoint&fm=png&bg=090e1b&border=20,090e1b,expand', $settings->touchIcon);
		$this->assertSame('#090e1b', $settings->themeColor);
	}

	public function testAnUploadedTouchIconWinsAndAnSvgIsServedFromItsOwnRoute(): void
	{
		$settings = $this->loader(
			true,
			[
				'baseUrl'   => 'https://bistro.test',
				'icon'      => ['name' => 'icon.png', 'size' => 1],
				'touchIcon' => ['name' => 'touch.png', 'size' => 1],
				'iconSvg'   => ['name' => 'icon.svg', 'size' => 1],
			],
			[],
			true,
		)->load();

		$this->assertSame('https://bistro.test/imageworks/seo-site/seo-site/touchIcon.jpg?w=180&h=180&fit=crop-focalpoint&fm=png', $settings->touchIcon);
		$this->assertSame('https://bistro.test/favicon.svg', $settings->iconSvg);
		$this->assertSame('touchIcon', $settings->touchIconProperty);
	}

	public function testATouchIconAloneEmitsNoIconSet(): void
	{
		// The Icon is the one that makes icons happen; a Touch Icon never
		// feeds the tab icon or the .ico, so on its own it stays unused.
		$settings = $this->loader(true, ['touchIcon' => ['name' => 'touch.png', 'size' => 1]], [], true)->load();

		$this->assertSame('', $settings->icon32);
		$this->assertSame('', $settings->touchIcon);
		$this->assertSame('', $settings->touchIconProperty);
		$this->assertFalse($settings->hasIcons());
	}

	public function testTheDefaultImageAltComesOffTheRawImageObject(): void
	{
		// The alt is stored on the image object the path resolution replaces
		// with a URL string, so the loader has to capture it first.
		$settings = $this->loader(
			true,
			['defaultImage' => ['name' => 'a.jpg', 'size' => 1, 'alt' => 'Site alt']],
			[],
			true,
		)->load();

		$this->assertSame('Site alt', $settings->defaultImageAlt);
	}

	public function testTheDefaultImageAltIsEmptyWhenTheImageCarriesNone(): void
	{
		$settings = $this->loader(true, ['defaultImage' => ['name' => 'a.jpg', 'size' => 1]], [], true)->load();

		$this->assertSame('', $settings->defaultImageAlt);
		$this->assertSame('', $this->loader(false, null)->load()->defaultImageAlt);
	}

	public function testTheLogoGetsItsOwnUncroppedTransform(): void
	{
		// A logo cropped to 1.91:1 is a mangled logo — Google's Organization
		// guidance wants the mark as-is, so it only gets a width bound.
		$settings = $this->loader(
			true,
			[
				'baseUrl'          => 'https://www.bistro.test',
				'defaultImage'     => ['name' => 'share.jpg', 'size' => 10],
				'organizationLogo' => ['name' => 'logo.png', 'size' => 10],
			],
			[],
			true,
		)->load();

		$this->assertSame('https://www.bistro.test/imageworks/seo-site/seo-site/defaultImage.jpg?w=1200&h=630&fit=crop-focalpoint', $settings->defaultImage);
		$this->assertSame('https://www.bistro.test/imageworks/seo-site/seo-site/organizationLogo.jpg?w=600&fit=max', $settings->organizationLogo);
		$this->assertNotSame($settings->defaultImage, $settings->organizationLogo);
	}

	public function testHandsOutOneImageAtTheCallersSizeAsAnAbsoluteUrl(): void
	{
		// The email layout asks for the logo 72px high: a size the settings
		// object has no use for. An image the record does not hold is ''.
		$loader = $this->loader(
			true,
			[
				'baseUrl'          => 'https://www.bistro.test',
				'organizationLogo' => ['name' => 'logo.png', 'size' => 10, 'width' => 600, 'height' => 200],
				'icon'             => ['name' => '', 'size' => 0],
				// An SVG is saved with no size.
				'defaultImage'     => ['name' => 'mark.svg', 'size' => 10, 'width' => 0, 'height' => 0],
			],
			[],
			true,
		);

		$this->assertSame('https://www.bistro.test/imageworks/seo-site/seo-site/organizationLogo.jpg?unexpected', $loader->imageUrl('organizationLogo', ['h' => 72, 'fit' => 'max', 'fm' => 'png']));
		$this->assertSame('', $loader->imageUrl('icon', ['h' => 72, 'fit' => 'max', 'fm' => 'png']));
		$this->assertSame('', $loader->imageUrl('touchIcon', ['h' => 72]));

		// And the size it was saved with, which the email layout prints the logo's width from.
		$this->assertSame(['width' => 600, 'height' => 200], $loader->imageSize('organizationLogo'));
		$this->assertNull($loader->imageSize('defaultImage'));
		$this->assertNull($loader->imageSize('icon'));
		$this->assertNull($loader->imageSize('touchIcon'));
	}

	public function testTheLogoTransformKeepsTheAspectRatio(): void
	{
		// The constant is the contract the docs describe: a width bound and a
		// fit that preserves the aspect ratio, with no height to crop toward.
		$this->assertSame(['w' => 600, 'fit' => 'max'], SeoSettings::LOGO_IMAGE);
		$this->assertArrayNotHasKey('h', SeoSettings::LOGO_IMAGE);
	}

	public function testTheRecordSiteNameWinsOverTheGeneralSettings(): void
	{
		$settings = $this->loader(true, ['siteName' => 'Bistro'], ['siteName' => 'General Name'])->load();

		$this->assertSame('Bistro', $settings->siteName);
	}

	public function testMemoisesWithinARequest(): void
	{
		$loader = $this->loader(true, ['siteName' => 'Once']);

		$this->assertSame($loader->load(), $loader->load());
	}
}
