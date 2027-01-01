<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Admin\Form\Builder;

use TotalCMS\Domain\Rendering\Utilities\HTMLUtils;
use TotalCMS\Domain\Security\CSRF\CSRFTokenManager;
use TotalCMS\Domain\Session\Service\PhpSession;

/**
 * What the forgot password and reset password forms share: the same markup as
 * the login form, the answer to the last submission, and label overrides.
 *
 * Options come from a template (or a white label options file), so one that is
 * unknown or of the wrong type is ignored, never an error on a public page.
 */
abstract readonly class AuthForm implements \Stringable
{
	/** @param array<string,mixed> $options */
	public function __construct(
		protected string $api,
		protected PhpSession $session,
		private \Closure $translator,
		private ?CSRFTokenManager $csrfManager = null,
		private array $options = [],
	) {
	}

	abstract public function build(): string;

	/** A text option, or '' when it is missing or not text. */
	protected function option(string $name): string
	{
		$value = $this->options[$name] ?? '';

		return is_scalar($value) ? (string)$value : '';
	}

	/** A label the template set, else the translation. */
	protected function label(string $option, string $key): string
	{
		return $this->option($option) !== '' ? $this->option($option) : $this->t($key);
	}

	/** @param array<string,string> $parameters */
	protected function t(string $key, array $parameters = []): string
	{
		return ($this->translator)($key, $parameters, 'admin');
	}

	/** The address of a built-in page, for the collection and with where the visitor started. */
	protected function pageUrl(string $page, string $collection, string $redirect): string
	{
		return "{$this->api}/admin/{$page}"
			. ($collection !== '' ? '/' . rawurlencode($collection) : '')
			. ($redirect !== '' ? '?' . http_build_query(['redirect' => $redirect]) : '');
	}

	/** @param array<string,string> $hidden name => value; empty values are left out */
	protected function form(string $action, array $hidden, string $content): string
	{
		$fields = $this->csrfManager instanceof CSRFTokenManager ? $this->csrfManager->getTokenField() : '';
		foreach ($hidden as $name => $value) {
			if ($value !== '') {
				$fields .= HTMLUtils::inlineElement('input', ['type' => 'hidden', 'name' => $name, 'value' => $value]);
			}
		}

		return HTMLUtils::element('form', $fields . $content, [
			'class'         => trim('totalform ' . $this->option('class')),
			'method'        => 'post',
			'action'        => $action,
			'data-disabled' => 'true',
			'style'         => 'position:relative;',
		]);
	}

	/** @param array<string,mixed> $attributes */
	protected function field(string $type, string $name, string $label, string $help, array $attributes): string
	{
		$uuid  = uniqid();
		$input = HTMLUtils::inlineElement('input', [
			'type'             => $type,
			'id'               => "field-{$uuid}",
			'name'             => $name,
			'aria-describedby' => "help-{$uuid}",
			'required'         => true,
		] + $attributes);

		// false drops the icon slot, for a front end without core's icons.
		$icon = ($this->options['fieldIcons'] ?? true) === false ? '' : HTMLUtils::element('div', '', ['class' => 'form-group-icon']);

		return HTMLUtils::element(
			'div',
			HTMLUtils::element('label', $label, ['for' => "field-{$uuid}"])
				. HTMLUtils::element('div', $input . $icon, ['class' => 'form-group'])
				. HTMLUtils::element('p', $help, ['class' => 'help cms-hide', 'id' => "help-{$uuid}"]),
			['class' => "form-field {$type}-field", 'data-type' => $type],
		);
	}

	protected function submit(string $key): string
	{
		return HTMLUtils::button($this->label('submitLabel', $key), ['type' => 'submit', 'class' => 'cms-button no-icon']);
	}

	/** The answer to the last submission, then nothing: a message shows once. */
	protected function messages(): string
	{
		$html = '';
		foreach (['error' => 'cms-twig-error', 'success' => 'cms-twig-info'] as $kind => $class) {
			foreach ($this->session->getFlash()->get($kind) as $message) {
				$html .= HTMLUtils::element('p', htmlspecialchars((string)$message, ENT_QUOTES), ['class' => $class, 'role' => 'alert']);
			}
		}

		return $html;
	}

	protected function section(string $content): string
	{
		return HTMLUtils::element('section', $content, ['class' => 'login-form']);
	}

	#[\Override]
	public function __toString(): string
	{
		return $this->build();
	}
}
