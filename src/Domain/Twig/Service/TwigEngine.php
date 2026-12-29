<?php

namespace TotalCMS\Domain\Twig\Service;

use Cake\Chronos\Chronos;
use Cake\I18n\I18n;
use Cake\I18n\RelativeTimeFormatter;
use TotalCMS\Domain\Builder\Exception\PageNotFoundException;
use TotalCMS\Domain\Builder\Exception\PageRedirectException;
use TotalCMS\Domain\Builder\Exception\PageResponseException;
use TotalCMS\Domain\Builder\Service\BuilderTemplatePaths;
use TotalCMS\Domain\Cache\FragmentCache;
use TotalCMS\Domain\Cache\Service\DevModeManager;
use TotalCMS\Domain\Template\Repository\TemplateRepository;
use TotalCMS\Domain\Twig\Compat\Service\TwigCompatCollector;
use TotalCMS\Domain\Twig\Designer\DesignerAwareLoader;
use TotalCMS\Domain\Twig\Designer\TemplateDesignerPreprocessor;
use TotalCMS\Domain\Twig\Designer\TemplateDesignerSync;
use TotalCMS\Domain\Twig\Extension\ClosureArrowExtension;
use TotalCMS\Domain\Twig\Extension\TotalCMSTwigExtension;
use TotalCMS\Domain\Twig\Markdown\ParsedownMarkdown;
use TotalCMS\Support\Config;
use Twig\Cache\FilesystemCache;
use Twig\Environment as TwigEnvironment;
use Twig\Error\Error;
use Twig\Extension\CoreExtension;
use Twig\Extension\DebugExtension;
use Twig\Extension\StringLoaderExtension;
use Twig\Extra\Html\HtmlExtension;
use Twig\Extra\Intl\IntlExtension;
use Twig\Extra\Markdown\MarkdownExtension;
use Twig\Extra\Markdown\MarkdownRuntime;
use Twig\Extra\String\StringExtension;
use Twig\Loader\ArrayLoader;
use Twig\Loader\ChainLoader;
use Twig\Loader\FilesystemLoader as TwigFilesystemLoader;
use Twig\RuntimeLoader\RuntimeLoaderInterface;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * Twig template processor.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
readonly class TwigEngine
{
	private TwigEnvironment $twig;
	private TwigFilesystemLoader $filesystemLoader;

	public function __construct(
		Config $config,
		TotalCMSTwigExtension $extension,
		DevModeManager $devModeManager,
		private TemplateDesignerPreprocessor $designerPreprocessor,
		TemplateDesignerSync $designerSync,
		BuilderTemplatePaths $builderTemplatePaths,
		private FragmentCache $fragmentCache,
		private TwigCompatCollector $compat,
	) {
		$internalTemplates = TemplateRepository::reservedTemplateDir();
		if (!file_exists($internalTemplates)) {
			throw new \DomainException("Internal templates directory not found: $internalTemplates");
		}

		// Reserved admin templates first (protected, unshadowable), then the
		// builder read hierarchy: project-root → tcms-data → built-in defaults.
		// Twig's FilesystemLoader resolves first-match-wins across these paths.
		$paths = $builderTemplatePaths->loaderPaths();

		// Twig requires filesystem caching for compiled templates (can't use APCu/Redis)
		// Always use the cache directory for Twig, regardless of application cache backend settings
		$cacheDir = $config->cachedir;

		// Check if development mode is active (overrides cache settings)
		$devModeActive  = $devModeManager->isDevModeActive();
		$cacheEnabled   = !$config->debug && !$devModeActive && $cacheDir !== '';

		// Always check a compiled template against its source. Saves, restores,
		// imports and git deploys all reach the next request this way, whichever
		// route wrote the file, and a page sees a changed layout or partial
		// because each is compiled and checked on its own. The bytecode flag keeps
		// OPcache from serving the old compiled file for a few more seconds.
		$this->filesystemLoader = new TwigFilesystemLoader($paths);
		$loader                 = new DesignerAwareLoader($this->filesystemLoader, $this->designerPreprocessor, $config->debug || $devModeActive);
		$this->twig             = new TwigEnvironment($loader, [
			'cache'            => $cacheEnabled ? new TwigTemplateCache($cacheDir, FilesystemCache::FORCE_BYTECODE_INVALIDATION) : false, // prunes string templates
			'debug'            => $config->debug || $devModeActive,
			'auto_reload'      => true,
			'autoescape'       => false,
			'optimizations'    => -1,               // Enable all optimizations
			'strict_variables' => false,
			'use_yield'        => true,             // Twig 4 render mode (all nodes must be #[YieldReady])
		]);

		$this->twig->getExtension(CoreExtension::class)->setTimezone($config->timezone);

		$this->addExtensions($extension, $config);

		// Configure Chronos to use locale-aware RelativeTimeFormatter
		// This works without intl but translations will default to English
		Chronos::diffFormatter(new RelativeTimeFormatter());

		$this->twig->addRuntimeLoader(new readonly class($this->fragmentCache) implements RuntimeLoaderInterface {
			public function __construct(private FragmentCache $fragmentCache)
			{
			}

			#[\Override]
			public function load(string $class): ?object
			{
				if (MarkdownRuntime::class === $class) {
					return new MarkdownRuntime(new ParsedownMarkdown());
				}

				if (FragmentCache::class === $class) {
					return $this->fragmentCache;
				}

				return null;
			}
		});

		if ($config->debug) {
			$this->twig->addExtension(new DebugExtension());
		}

		// Register Template Designer sync function
		$this->twig->addFunction(new TwigFunction(
			'_tcms_designer_sync',
			fn (string $key): string => $designerSync->sync($key),
			['is_safe'               => ['html']],
		));
	}

	/**
	 * Core and Twig extensions, and the locale the intl ones format in.
	 */
	private function addExtensions(TotalCMSTwigExtension $extension, Config $config): void
	{
		// Twig 3 only: Twig 4 refuses anything but a Closure on its own.
		if (ClosureArrowExtension::isNeeded()) {
			$this->twig->addExtension(new ClosureArrowExtension());
		}
		$this->twig->addExtension($extension);
		$this->twig->addExtension(new StringExtension());
		$this->twig->addExtension(new StringLoaderExtension());
		$this->twig->addExtension(new HtmlExtension());
		$this->twig->addExtension(new MarkdownExtension());

		// Configure locale for internationalization (requires intl extension)
		// Check both extension_loaded AND class existence to handle edge cases
		if (extension_loaded('intl') && class_exists('IntlDateFormatter')) {
			// Set PHP's default locale for IntlExtension and other intl functions
			\Locale::setDefault($config->locale);
			// Set CakePHP I18n locale for RelativeTimeFormatter translations
			// Note: I18n::setLocale() internally calls \Locale::setDefault()
			I18n::setLocale($config->locale);
			$this->twig->addExtension(new IntlExtension());
		}
	}

	/** @param array<mixed> $data */
	public function render(string $templateName, array $data = []): string
	{
		return $this->compat->capture(fn (): string => $this->renderTemplate($templateName, $data))[0];
	}

	/** @param array<mixed> $data */
	private function renderTemplate(string $templateName, array $data): string
	{
		try {
			return $this->twig->render($templateName, $data);
		} catch (\Exception $e) {
			// Not an error: the template is declining to render this URL
			// (`cms.notFound()`). Unwrap it so PageRouterMiddleware can answer
			// with the 404 page rather than showing the error block as a 200.
			$notFound = PageNotFoundException::find($e);
			if ($notFound instanceof PageNotFoundException) {
				throw $notFound;
			}

			// Nor is a redirect (`cms.redirect()`): the middleware answers it.
			$redirect = PageRedirectException::find($e);
			if ($redirect instanceof PageRedirectException) {
				throw $redirect;
			}

			// Nor is a template answering with its own response (`protect_page()`).
			$answer = PageResponseException::find($e);
			if ($answer instanceof PageResponseException) {
				throw $answer;
			}

			return sprintf(
				'<p class="cms-twig-error render-error"><strong>Error rendering template</strong>: %s - %s</p><pre class="cms-twig-traceback">%s</pre>',
				$templateName,
				$e->getMessage(),
				$e->getPrevious(),
			);
		}
	}

	/**
	 * Render a template, and throw when it cannot be rendered. render()
	 * prints the error where the page would be, which suits a page someone
	 * is looking at; a mail must not go out as an error block.
	 *
	 * @param array<mixed> $data
	 *
	 * @throws \Throwable
	 */
	public function renderOrFail(string $templateName, array $data = []): string
	{
		return $this->compat->capture(fn (): string => $this->twig->render($templateName, $data))[0];
	}

	/** True when the loader can find this template, such as `pages/blog.twig`. */
	public function templateExists(string $name): bool
	{
		return $this->twig->getLoader()->exists($name);
	}

	/** @param array<mixed> $data */
	public function renderString(string $template, array $data = []): string
	{
		return $this->compat->capture(fn (): string => $this->renderStringTemplate($template, $data))[0];
	}

	/** @param array<mixed> $data */
	private function renderStringTemplate(string $template, array $data): string
	{
		// Run the designer preprocessor on string templates since createTemplate() bypasses the loader
		$template = $this->designerPreprocessor->preprocess($template, '__string_template__');

		$twig = $this->twig->createTemplate($template);

		try {
			return $twig->render($data);
		} catch (\Exception $e) {
			throw $e->getPrevious() ?? $e;
		}
	}

	/**
	 * Render a template with an in-memory content override. The override takes
	 * priority over the filesystem loader for the given $name; everything else
	 * (extends, include, import) resolves through the normal loader chain.
	 *
	 * Used by the Builder editor to preview unsaved edits without touching disk.
	 *
	 * @param array<mixed> $data
	 */
	public function renderWithOverride(string $name, string $content, array $data = []): string
	{
		return $this->compat->capture(fn (): string => $this->withOverride(
			$name,
			$content,
			fn (): string => $this->twig->render($name, $data),
		))[0];
	}

	/**
	 * Compile a template without rendering it, so Twig raises the notices
	 * it gives at compile time (which a cached template never repeats) and
	 * any syntax error. With $content, that is compiled under $name in place
	 * of what the loader has, as renderWithOverride() does.
	 *
	 * @throws Error
	 */
	public function compileTemplate(string $name, ?string $content = null): void
	{
		if ($content === null) {
			$this->twig->compileSource($this->twig->getLoader()->getSourceContext($name));

			return;
		}

		$this->withOverride($name, $content, function () use ($name): void {
			$this->twig->compileSource($this->twig->getLoader()->getSourceContext($name));
		});
	}

	/**
	 * Extension template folders by namespace (`vendor-name` => paths), for
	 * listing every template the site can render.
	 *
	 * @return array<string,list<string>>
	 */
	public function namespacedTemplatePaths(): array
	{
		$paths = [];
		foreach ($this->filesystemLoader->getNamespaces() as $namespace) {
			if ($namespace !== TwigFilesystemLoader::MAIN_NAMESPACE) {
				$paths[$namespace] = $this->filesystemLoader->getPaths($namespace);
			}
		}

		return $paths;
	}

	/**
	 * Run $fn with $content standing in for template $name; everything else
	 * (extends, include, import) still resolves through the normal loader.
	 *
	 * @template T
	 *
	 * @param \Closure(): T $fn
	 *
	 * @return T
	 */
	private function withOverride(string $name, string $content, \Closure $fn): mixed
	{
		$originalLoader = $this->twig->getLoader();

		$preprocessed = $this->designerPreprocessor->preprocess($content, $name);
		$arrayLoader  = new ArrayLoader([$name => $preprocessed]);
		$chainLoader  = new ChainLoader([$arrayLoader, $originalLoader]);

		$this->twig->setLoader($chainLoader);

		try {
			return $fn();
		} finally {
			$this->twig->setLoader($originalLoader);
		}
	}

	/**
	 * Register Twig functions, filters, and globals from extensions.
	 *
	 * @param list<TwigFunction> $functions
	 * @param list<TwigFilter>   $filters
	 * @param array<string,mixed>      $globals
	 */
	public function registerExtensionItems(array $functions, array $filters, array $globals): void
	{
		foreach ($functions as $fn) {
			$this->twig->addFunction($fn);
		}
		foreach ($filters as $filter) {
			$this->twig->addFilter($filter);
		}
		foreach ($globals as $name => $value) {
			$this->twig->addGlobal($name, $value);
		}
	}

	/**
	 * Register an extension's template directory as a namespaced Twig path.
	 *
	 * Templates are then accessible as @vendor-name/template.twig
	 */
	public function addExtensionTemplatePath(string $path, string $namespace): void
	{
		$this->filesystemLoader->addPath($path, $namespace);
	}
}
