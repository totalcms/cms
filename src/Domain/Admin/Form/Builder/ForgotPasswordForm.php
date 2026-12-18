<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Admin\Form\Builder;

use TotalCMS\Domain\Rendering\Utilities\HTMLUtils;

/**
 * Asks for an email address and sends the reset link.
 *
 * Options: collection, redirect, email, class, fieldIcons, emailLabel,
 * submitLabel, backToLoginLabel.
 */
final readonly class ForgotPasswordForm extends AuthForm
{
	#[\Override]
	public function build(): string
	{
		$collection = $this->option('collection');
		$redirect   = $this->option('redirect');

		$email = $this->field('email', 'email', $this->label('emailLabel', 'forgot.email'), $this->t('forgot.email_help'), [
			'placeholder'  => 'email@company.com',
			'autocomplete' => 'email',
			'autofocus'    => true,
			'value'        => $this->option('email') !== '' ? $this->option('email') : null,
		]);

		$back = $this->option('backToLoginLabel') !== '' ? $this->option('backToLoginLabel') : '&larr; ' . $this->t('forgot.back_to_login');
		$back = HTMLUtils::element(
			'p',
			HTMLUtils::element('a', $back, ['href' => $this->pageUrl('login', $collection, $redirect), 'class' => 'login-forgot-password']),
			['class' => 'login-forgot-password-wrapper'],
		);

		return $this->section(
			$this->form($this->pageUrl('forgot-password', $collection, ''), ['redirect' => $redirect], $email . $back . $this->submit('forgot.send_reset'))
				. $this->messages(),
		);
	}
}
