<?php

declare(strict_types=1);

namespace TotalCMS\Action\License;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TotalCMS\Domain\License\Exception\LicenseException;
use TotalCMS\Domain\Translation\TranslationService;
use TotalCMS\Renderer\JsonRenderer;
use TotalCMS\Renderer\TwigRenderer;

/**
 * Answers the License screen's two trial routes.
 *
 * The screen's form is an HTMX form, so an HTMX request gets the form again,
 * drawn at the step it is now on (name and email, or the mailed code) with
 * any error in it. Every other caller gets JSON: `{status, message}`, or
 * `{error, code}` with 400 when the request was refused and 502 when the
 * license server could not be reached.
 */
final readonly class LicenseTrialResponder
{
	public const string FORM = 'admin/partials/license-trial-form.twig';

	/** What the license server's refusals are called in the JSON answer, by its HTTP status. */
	private const array CODES = [
		404 => 'not_found',
		409 => 'conflict',
		429 => 'rate_limited',
	];

	public function __construct(
		private JsonRenderer $json,
		private TwigRenderer $twig,
		private TranslationService $translator,
	) {
	}

	/**
	 * A code was mailed: the form moves on to ask for it.
	 */
	public function codeSent(ServerRequestInterface $request, ResponseInterface $response, string $name, string $email): ResponseInterface
	{
		$message = $this->translator->trans('license.trial_code_sent', ['{email}' => $email]);

		if ($this->isHtmx($request)) {
			return $this->form($response, ['trialStep' => 'code', 'trialName' => $name, 'trialEmail' => $email]);
		}

		return $this->json->json($response, ['status' => 'verification_required', 'message' => $message, 'email' => $email]);
	}

	/**
	 * The trial exists. The page is loaded again, so every part of it shows
	 * the new license and not only the form.
	 */
	public function created(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
	{
		$message = $this->translator->trans('license.trial_created');

		if ($this->isHtmx($request)) {
			return $this->form($response->withHeader('HX-Refresh', 'true'), ['trialStep' => 'done']);
		}

		return $this->json->json($response, ['status' => 'trial_created', 'message' => $message]);
	}

	/**
	 * The form was not filled in as it must be. Nothing was sent anywhere.
	 *
	 * @param array{step:string, name:string, email:string} $form what to draw the form with again
	 */
	public function invalid(ServerRequestInterface $request, ResponseInterface $response, string $messageKey, array $form): ResponseInterface
	{
		return $this->error($request, $response, 400, 'invalid_request', $this->translator->trans($messageKey), $form);
	}

	/**
	 * The license server refused, or did not answer.
	 *
	 * A refusal carries the server's own sentence, which says what to do
	 * (a wrong code, too many tries). No answer at all carries ours: the
	 * transport's words are of no use to the person reading.
	 *
	 * @param array{step:string, name:string, email:string} $form
	 */
	public function failed(ServerRequestInterface $request, ResponseInterface $response, \Throwable $error, array $form): ResponseInterface
	{
		$status = $error instanceof LicenseException ? $error->getCode() : 0;

		if ($status >= 400 && $status < 500) {
			return $this->error($request, $response, 400, self::CODES[$status] ?? 'invalid_request', $error->getMessage(), $form);
		}

		$message = $status >= 500 && $error->getMessage() !== 'HTTP Error'
			? $error->getMessage()
			: $this->translator->trans('license.trial_unreachable');

		return $this->error($request, $response, 502, 'license_server_unavailable', $message, $form);
	}

	/** @param array{step:string, name:string, email:string} $form */
	private function error(ServerRequestInterface $request, ResponseInterface $response, int $status, string $code, string $message, array $form): ResponseInterface
	{
		if ($this->isHtmx($request)) {
			return $this->form($response->withStatus($status), [
				'trialStep'  => $form['step'],
				'trialName'  => $form['name'],
				'trialEmail' => $form['email'],
				'trialError' => $message,
			]);
		}

		return $this->json->json($response, ['error' => $message, 'code' => $code], $status);
	}

	/** @param array<string,string> $vars */
	private function form(ResponseInterface $response, array $vars): ResponseInterface
	{
		return $this->twig->template($response, self::FORM, $vars + ['trialStep' => 'register', 'trialName' => '', 'trialEmail' => '', 'trialError' => '']);
	}

	private function isHtmx(ServerRequestInterface $request): bool
	{
		return $request->getHeaderLine('HX-Request') === 'true';
	}
}
