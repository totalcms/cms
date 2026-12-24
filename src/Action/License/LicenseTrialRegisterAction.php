<?php

declare(strict_types=1);

namespace TotalCMS\Action\License;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TotalCMS\Domain\License\Service\LicenseStatus;
use TotalCMS\Domain\License\Service\LicenseValidator;

/**
 * POST /api/license/trial/register — `{name, email}`.
 *
 * The License screen's registration form: starts a trial for this domain
 * with the license server, as the setup wizard's license step does. The
 * server mails a 6-digit code (`verification_required`), or, when it already
 * knows the email, makes the trial at once (`trial_created`).
 *
 * Posting the same name and email again is how the code is sent again.
 *
 * Super admins with a browser session only (route middleware). The license
 * middleware lets this route through when the license is not valid: a site
 * with no license must be able to register.
 */
final readonly class LicenseTrialRegisterAction
{
	public function __construct(
		private LicenseValidator $licenseValidator,
		private LicenseStatus $licenseStatus,
		private LicenseTrialResponder $responder,
	) {
	}

	public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
	{
		$data  = (array)$request->getParsedBody();
		$name  = is_string($data['name'] ?? null) ? trim($data['name']) : '';
		$email = is_string($data['email'] ?? null) ? strtolower(trim($data['email'])) : '';
		$form  = ['step' => 'register', 'name' => $name, 'email' => $email];

		if ($name === '' || mb_strlen($name) > 200 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
			return $this->responder->invalid($request, $response, 'license.trial_form_invalid', $form);
		}

		try {
			$result = $this->licenseValidator->registerTrial($name, $email);
		} catch (\Throwable $e) {
			return $this->responder->failed($request, $response, $e, $form);
		}

		if (($result['status'] ?? '') === 'trial_created') {
			// The trial is live: bring its signed answer into the license cache now.
			$this->licenseStatus->forceRefresh();

			return $this->responder->created($request, $response);
		}

		$sentTo = is_string($result['email'] ?? null) && $result['email'] !== '' ? $result['email'] : $email;

		return $this->responder->codeSent($request, $response, $name, $sentTo);
	}
}
