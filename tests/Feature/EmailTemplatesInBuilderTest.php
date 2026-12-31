<?php

declare(strict_types=1);

use TotalCMS\Domain\Admin\TotalFormFactory;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Mailer\Service\EmailLayout;
use TotalCMS\Domain\Mailer\Service\EmailTheme;
use TotalCMS\Domain\Package\Theme\Service\ThemeArchive;
use TotalCMS\Domain\Template\Repository\TemplateRepository;
use TotalCMS\Domain\Template\Service\TemplateLister;
use TotalCMS\Domain\Twig\Service\BuilderTemplateRenderer;

use function TotalCMS\Slim\Pest\get;

/*
 * Email layouts are templates of Site Builder, in a category of their own
 * beside layouts, pages, partials and macros: builder/email/<id>.twig. The
 * Layout fields of a mailer template and of Settings → Mailer list them, and
 * a new one can start as a copy of the Default layout core ships.
 */

beforeEach(function (): void {
	recursiveDelete(cmsDataDir());
	restoreFixtures();
	$this->setUpApp(bootstrap());
	$this->c             = $this->app->getContainer();
	$this->emailTemplate = function (string $id, string $source = '{{ body }}'): void {
		$file = cmsDataDir() . 'builder/email/' . $id . '.twig';
		is_dir(dirname($file)) || mkdir(dirname($file), 0755, true);
		file_put_contents($file, $source);
	};
});

it('has a category of its own in Site Builder', function (): void {
	($this->emailTemplate)('letter');
	($this->emailTemplate)('shop/receipt');

	expect(TemplateRepository::BUILDER_CATEGORIES)->toContain('email')
		->and(EmailLayout::CATEGORY)->toBe('email')
		->and($this->c->get(TemplateLister::class)->listBuilderTemplates('email', true))->toEqualCanonicalizing(['letter', 'shop/receipt'])
		->and($this->c->get(BuilderTemplateRenderer::class)->builderNestedFileTree())->toHaveKey('email')
		// A theme carries a site's email layouts as it carries its pages.
		->and(ThemeArchive::TEMPLATE_FOLDERS)->toContain('email');
});

// Core's Default layout is not a template of the site: it is not listed, and
// a site file cannot replace it.
it('does not list the Default layout as one of the site\'s templates', function (): void {
	expect($this->c->get(TemplateLister::class)->listBuilderTemplates('email', true))->toBe([]);

	($this->emailTemplate)('default', '<p>the site\'s own</p>{{ body }}');

	expect($this->c->get(EmailLayout::class)->template('default'))->toBe(EmailLayout::BUILT_IN_TEMPLATE)
		->and($this->c->get(EmailLayout::class)->template('email/default'))->toBe('email/default.twig');
});

// Core's own mail templates are in resources/templates/email/, which the
// loader reads before a site's folder of the same name.
it('does not take a site file named as one of core\'s own mail templates for a layout', function (): void {
	($this->emailTemplate)('password-reset', '<p>the site\'s own</p>{{ body }}');
	($this->emailTemplate)('layouts/default', '<p>the site\'s own</p>{{ body }}');

	$layout = $this->c->get(EmailLayout::class);

	expect($layout->template('email/password-reset'))->toBe(EmailLayout::BUILT_IN_TEMPLATE)
		->and($layout->template('email/layouts/default'))->toBe(EmailLayout::BUILT_IN_TEMPLATE)
		->and($layout->apply('<h1>Hello</h1>', 'email/password-reset'))->toContain('mail-sheet', 'Hello')->not->toContain('the site\'s own');
});

it('lists the email templates in the Layout field of Settings → Mailer, after Default and without None', function (): void {
	($this->emailTemplate)('letter');
	($this->emailTemplate)('brand');
	$form = $this->c->get(TotalFormFactory::class)->settings('mailer');
	preg_match('~<select[^>]*name="layout".*?</select>~s', $form, $select);
	preg_match_all('~<option value="([^"]*)"~', $select[0] ?? '', $options);

	expect($options[1])->toBe(['default', 'email/brand', 'email/letter'])
		->and($select[0])->toMatch('~<option value="default"[^>]*selected~');
});

it('lists them in the Layout field of a mailer template, after None and Site Settings Default', function (): void {
	($this->emailTemplate)('letter');
	$this->c->get(CollectionFetcher::class)->fetchOrCreateReserved('mailer');
	$form = $this->c->get(TotalFormFactory::class)->mailer();
	preg_match('~<select[^>]*name="layout".*?</select>~s', $form, $select);
	preg_match_all('~<option value="([^"]*)"~', $select[0] ?? '', $options);

	expect($options[1])->toBe(['none', 'default', 'email/letter']);
});

it('opens a new template as a copy of the Default layout when asked to', function (): void {
	$forms = $this->c->get(TotalFormFactory::class);
	$copy  = $forms->template(['start' => 'email']);

	expect($copy)->toMatch('~<option value="email"[^>]*selected~')
		// The form holds the source, escaped as any code field's value is.
		->toContain('mail-sheet', '{{ body }}')
		// The author still names it.
		->not->toMatch('~name="id"[^>]*value="default"~');

	$plain = $forms->template();
	expect($plain)->not->toContain('mail-sheet')->not->toMatch('~<option value="email"[^>]*selected~');

	// Only a new template can start as a copy.
	($this->emailTemplate)('letter', '<p>mine</p>{{ body }}');
	expect($forms->template(['path' => 'email/letter', 'start' => 'email']))->toContain('mine')->not->toContain('mail-sheet');
});

// The site's email theme is in the same folder: Sass, kept under the one
// name core reads it by. It is a template like the others in Site Builder,
// and no Layout field offers it.
it('keeps the email theme out of the Layout fields', function (): void {
	($this->emailTemplate)('letter');
	($this->emailTemplate)('theme', '$button-radius: 2px;');
	($this->emailTemplate)('shop/theme');
	$this->c->get(CollectionFetcher::class)->fetchOrCreateReserved('mailer');
	$options = function (string $form): array {
		preg_match('~<select[^>]*name="layout".*?</select>~s', $form, $select);
		preg_match_all('~<option value="([^"]*)"~', $select[0] ?? '', $found);

		return $found[1];
	};

	expect(EmailTheme::SITE_THEME)->toBe('email/theme')
		->and($this->c->get(TemplateLister::class)->listBuilderTemplates('email', true))->toContain('theme')
		->and($options($this->c->get(TotalFormFactory::class)->settings('mailer')))->toBe(['default', 'email/letter', 'email/shop/theme'])
		->and($options($this->c->get(TotalFormFactory::class)->mailer()))->toBe(['none', 'default', 'email/letter', 'email/shop/theme']);
});

it('opens a new template as the email theme when asked to, under its name', function (): void {
	$forms = $this->c->get(TotalFormFactory::class);
	$theme = $forms->template(['start' => 'email-theme']);

	expect(EmailTheme::starterSource())->toContain('// $primary-color: {{ accent }};', '// $button-radius: 8px;')
		->and($theme)->toMatch('~<option value="email"[^>]*selected~')
		->toMatch('~name="id"[^>]*value="theme"~')
		->toContain('// $button-radius: 8px;')
		->not->toContain('mail-sheet');

	// Every line it starts with is switched off: the default theme has them.
	$sass = (string)preg_replace('~\{#.*?#\}~s', '', EmailTheme::starterSource());
	foreach (array_filter(array_map(trim(...), explode("\n", $sass))) as $line) {
		expect($line)->toStartWith('//');
	}
});

// The starting file is the list of core's theme, so the two cannot drift
// apart: every variable once, what core sets with core's value, and none of
// core's rules.
it('starts the email theme from the list of variables in the default theme', function (): void {
	$default = (string)file_get_contents(TemplateRepository::reservedTemplateDir() . EmailTheme::TEMPLATE);
	$starter = EmailTheme::starterSource();
	preg_match_all('~^(?:// )?\$([a-z0-9-]+): ~m', $default, $inTheme);
	preg_match_all('~^// \$([a-z0-9-]+): ~m', $starter, $inStarter);
	preg_match_all('~^(\$[a-z0-9-]+: .+) !default;$~m', $default, $set);

	expect($inStarter[1])->toBe($inTheme[1])
		->and(count($inStarter[1]))->toBeGreaterThan(100)
		->and(array_unique($inStarter[1]))->toHaveCount(count($inStarter[1]))
		->and($set[1])->toHaveCount(38)
		->and($starter)->not->toContain('!default', '{# variables #}')
		->toContain('@use "sass:color";', '@use "sass:math";');
	foreach ($set[1] as $line) {
		expect($starter)->toContain('// ' . $line . ';');
	}
});

it('offers the copy on the New Template page', function (): void {
	$new = (string)get('/admin/builder/new')->getBody();

	// The first action of the page's menu, the three dots other admin pages have.
	expect($new)->toContain('popovertarget="template-actions"', 'title="Template Actions"')
		->toMatch('~<nav popover id="template-actions">\s*<ul>\s*<li class="duplicate"><a href="builder/new\?start=email">New email layout</a>~')
		->not->toContain('mail-sheet');

	$copy = (string)get('/admin/builder/new?start=email')->getBody();

	expect($copy)->toContain('mail-sheet', 'popovertarget="template-actions"');

	// The email theme is the second one.
	$theme = (string)get('/admin/builder/new?start=email-theme')->getBody();

	expect($new)->toContain('<li class="duplicate"><a href="builder/new?start=email-theme">New email theme</a></li>')
		->and($theme)->toContain('// $button-radius: 8px;')->toMatch('~name="id"[^>]*value="theme"~')->not->toContain('mail-sheet');
});
