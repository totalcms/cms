<?php

declare(strict_types=1);

namespace TotalCMS\Action\License;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TotalCMS\Domain\License\Service\LicenseStatus;
use TotalCMS\Domain\License\Service\LicenseValidator;

/**
 * POST /api/license/trial/verify — `{email, code}`.
 *
 * The second step of the License screen's registration form: hands the
 * license server the 6-digit code it mailed, which makes the trial. The
 * license is then validated again, so the page that loads next shows it.
 *
 * Super admins with a browser session only (route middleware), and let
 * through by the license middleware when the license is not valid.
 */
final readonly class LicenseTrialVerifyAction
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
		$code  = is_string($data['code'] ?? null) ? trim($data['code']) : '';
		$form  = ['step' => 'code', 'name' => $name, 'email' => $email];

		if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
			return $this->responder->invalid($request, $response, 'license.trial_form_invalid', ['step' => 'register'] + $form);
		}
		if (preg_match('/^\d{6}\z/', $code) !== 1) {
			return $this->responder->invalid($request, $response, 'license.trial_code_invalid', $form);
		}

		try {
			$result = $this->licenseValidator->verifyTrial($email, $code);
		} catch (\Throwable $e) {
			return $this->responder->failed($request, $response, $e, $form);
		}

		if (($result['status'] ?? '') !== 'trial_created') {
			return $this->responder->failed($request, $response, new \UnexpectedValueException('Unexpected answer'), $form);
		}

		$this->licenseStatus->forceRefresh();

		return $this->responder->created($request, $response);
	}
}
