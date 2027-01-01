<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Mailer\Service;

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;
use Psr\Log\LoggerInterface;
use TotalCMS\Domain\Activity\Service\MailActivity;
use TotalCMS\Factory\LogChannel;
use TotalCMS\Factory\LoggerFactory;
use TotalCMS\Support\Config;
use TotalCMS\Support\OperationResult;

/**
 * EmailSender wraps PHPMailer for sending emails.
 */
readonly class EmailSender
{
	public const SENT_MESSAGE = 'Email sent successfully';

	private LoggerInterface $logger;

	public function __construct(
		private Config $config,
		private MailActivity $activity,
		LoggerFactory $loggerFactory,
		private EmailLayout $layout,
	) {
		$this->logger = $loggerFactory->channelLogger(LogChannel::EmailSender);
	}

	/**
	 * Send an email using PHPMailer.
	 *
	 * Each send is recorded in the activity log, unless the caller records it
	 * itself (EmailService, which knows the mailer template) or not at all
	 * (bulk sends, which have their own Send History).
	 *
	 * `$emailData` keys: to, toName, from, fromName, replyTo, cc, bcc,
	 * subject, bodyHtml, bodyText, and `headers` (array<string,string> of
	 * extra headers; see MailHeaders for the ones that are dropped).
	 *
	 * The HTML body is put in the site's email layout (see prepare()):
	 * `layout` false sends it as it is, `layout` `'email/<id>'` names an
	 * email template of Site Builder, and `unsubscribeUrl` goes in the
	 * layout's footer.
	 *
	 * @param array<string,mixed> $emailData
	 * @param int $timeout SMTP connection timeout in seconds (default: 30)
	 */
	public function send(array $emailData, int $timeout = 30, bool $recordActivity = true): OperationResult
	{
		$emailData = $this->prepare($emailData);
		$result    = $this->transmit($emailData, $timeout);
		if ($recordActivity) {
			$this->activity->sent($emailData, $result);
		}

		return $result;
	}

	/**
	 * The mail as it will be sent: its HTML body in the site's email layout.
	 * Every mail passes here, so a sender has nothing to do for the layout.
	 * A body that is a page of its own is left alone, and so is any body
	 * when `layout` is false or `'none'`; `layout` true wraps even a page
	 * (its body is taken out first), and a string is a choice as a mailer
	 * template stores it (see EmailLayout). The text body is the sender's
	 * own.
	 *
	 * @param array<string,mixed> $emailData
	 *
	 * @return array<string,mixed>
	 */
	public function prepare(array $emailData): array
	{
		$html = $emailData['bodyHtml'] ?? '';
		if (!is_string($html) || $html === '') {
			return $emailData;
		}

		$layout                = $emailData['layout'] ?? null;
		$emailData['bodyHtml'] = $this->layout->apply($html, is_bool($layout) || is_string($layout) ? $layout : null, [
			'subject'        => $emailData['subject'] ?? '',
			'preheader'      => $emailData['preheader'] ?? '',
			'footerNote'     => $emailData['footerNote'] ?? '',
			'unsubscribeUrl' => $emailData['unsubscribeUrl'] ?? '',
		]);

		return $emailData;
	}

	/**
	 * @param array<string,mixed> $emailData
	 */
	private function transmit(array $emailData, int $timeout): OperationResult
	{
		$mail = new PHPMailer(true);

		try {
			// Server settings
			$smtpConfig = $this->config->smtp;

			// Always use SMTP if type is smtp
			if (($smtpConfig['type'] ?? 'smtp') === 'smtp') {
				$mail->isSMTP();
				$mail->Host     = $smtpConfig['host'] ?? '127.0.0.1';
				$mail->Port     = (int)($smtpConfig['port'] ?? 25);
				$mail->Timeout  = $timeout; // Set SMTP connection timeout

				// Only use SMTP auth if username is provided
				if (isset($smtpConfig['username']) && $smtpConfig['username'] !== '') {
					$mail->SMTPAuth = true;
					$mail->Username = $smtpConfig['username'];
					$mail->Password = $smtpConfig['password'] ?? '';
				}

				// Handle secure connection
				// Lowercased because the shipped default is "TLS" while the
				// settings select stores "tls" — a never-saved install used to
				// match neither branch and set no encryption at all.
				$secure = strtolower((string)($smtpConfig['secure'] ?? ''));
				if ($secure === 'tls') {
					$mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
				} elseif ($secure === 'ssl') {
					$mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
				}
			}

			// Set charset to UTF-8
			$mail->CharSet = PHPMailer::CHARSET_UTF8;

			// From
			$fromEmail = empty($emailData['from']) ? $smtpConfig['from'] ?? '' : $emailData['from'];
			$fromName  = empty($emailData['fromName']) ? $smtpConfig['fromName'] ?? '' : $emailData['fromName'];
			$mail->setFrom($fromEmail, $fromName);

			// To
			if (isset($emailData['to'])) {
				$toName = $emailData['toName'] ?? '';
				$mail->addAddress($emailData['to'], $toName);
			}

			// Reply-To
			if (isset($emailData['replyTo']) && $emailData['replyTo'] !== '') {
				$mail->addReplyTo($emailData['replyTo']);
			}

			// CC
			if (isset($emailData['cc']) && is_array($emailData['cc'])) {
				foreach ($emailData['cc'] as $ccEmail) {
					if ($ccEmail !== '') {
						$mail->addCC($ccEmail);
					}
				}
			}

			// BCC
			if (isset($emailData['bcc']) && is_array($emailData['bcc'])) {
				foreach ($emailData['bcc'] as $bccEmail) {
					if ($bccEmail !== '') {
						$mail->addBCC($bccEmail);
					}
				}
			}

			// Subject
			$mail->Subject = $emailData['subject'] ?? 'No Subject';

			// Body
			if (isset($emailData['bodyHtml']) && $emailData['bodyHtml'] !== '') {
				$mail->isHTML(true);
				$mail->Body = $emailData['bodyHtml'];

				// Add plain text version if provided
				if (isset($emailData['bodyText']) && $emailData['bodyText'] !== '') {
					$mail->AltBody = $emailData['bodyText'];
				}
			} elseif (isset($emailData['bodyText']) && $emailData['bodyText'] !== '') {
				$mail->isHTML(false);
				$mail->Body = $emailData['bodyText'];
			}

			// Extra headers (List-Unsubscribe, campaign ids). Unsafe ones are
			// dropped rather than failing the send.
			$skipped = MailHeaders::apply($mail, $emailData['headers'] ?? null);
			if ($skipped !== []) {
				$this->logger->warning('Dropped mail headers that cannot be set', ['to' => $emailData['to'] ?? 'unknown', 'headers' => $skipped]);
			}

			// Send
			$mail->send();

			$this->logger->info('Email sent successfully', [
				'to'      => $emailData['to'] ?? 'unknown',
				'subject' => $emailData['subject'] ?? 'No Subject',
				'from'    => $fromEmail,
			]);

			return OperationResult::success(self::SENT_MESSAGE);
		} catch (\Exception $e) {
			$this->logger->error('Failed to send email', [
				'to'      => $emailData['to'] ?? 'unknown',
				'subject' => $emailData['subject'] ?? 'No Subject',
				'error'   => $e->getMessage(),
			]);

			// Provide helpful error message
			$errorMsg = $e->getMessage();
			if ($errorMsg === '') {
				$errorMsg = 'SMTP connection failed. Please verify your SMTP settings (host, port, username, password).';
			}

			return OperationResult::failure($errorMsg, $errorMsg);
		}
	}
}
