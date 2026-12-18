<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Admin\Form\Builder;

use TotalCMS\Domain\Rendering\Utilities\HTMLUtils;
use TotalCMS\Domain\Session\SessionKeys;

/**
 * Asks for the new password.
 *
 * ResetPasswordAction has checked the emailed link and left it in the session
 * before it opens a custom page, so the token is never in that page's address.
 * Opened without a link, there is nothing to reset: the visitor gets the way
 * to the forgot password form instead.
 *
 * Options: collection, class, fieldIcons, passwordLabel, confirmPasswordLabel,
 * submitLabel. The built-in page passes token and redirect itself.
 */
final readonly class ResetPasswordForm extends AuthForm
{
	#[\Override]
	public function build(): string
	{
		$link       = $this->link();
		$collection = $link['collection'] ?? $this->option('collection');

		if (($link['token'] ?? '') === '') {
			return $this->section($this->messages() . HTMLUtils::element(
				'p',
				HTMLUtils::element('a', $this->t('login.forgot_password'), ['href' => $this->pageUrl('forgot-password', $collection, $this->option('redirect'))]),
				['class' => 'cms-twig-info'],
			));
		}

		$password = $this->field('password', 'password', $this->label('passwordLabel', 'reset.new_password'), $this->t('reset.password_help'), [
			'placeholder'  => $this->t('reset.new_password_ph'),
			'autocomplete' => 'new-password',
			'autofocus'    => true,
			'minlength'    => 4,
		]);
		$confirm = $this->field('password', 'password_confirm', $this->label('confirmPasswordLabel', 'reset.confirm_password'), $this->t('reset.confirm_help'), [
			'placeholder'  => $this->t('reset.confirm_password_ph'),
			'autocomplete' => 'new-password',
			'minlength'    => 4,
			'class'        => 'allow-enter',
		]);

		return $this->section(
			$this->form(
				"{$this->api}/admin/reset-password/" . rawurlencode($link['token']),
				['collection' => $collection, 'redirect' => $link['redirect'] ?? ''],
				$password . $confirm . $this->submit('reset.submit'),
			) . $this->messages(),
		);
	}

	/**
	 * The reset link being used: the one the built-in page was opened with,
	 * or the one this visitor followed to a custom page.
	 *
	 * @return array{token?: string, collection?: string, redirect?: string}
	 */
	private function link(): array
	{
		if ($this->option('token') !== '') {
			return ['token' => $this->option('token'), 'collection' => $this->option('collection'), 'redirect' => $this->option('redirect')];
		}

		$link = $this->session->get(SessionKeys::PASSWORD_RESET);

		return is_array($link) ? array_filter($link, is_string(...)) : [];
	}
}
