<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Mailer\Data;

/**
 * MailerData represents an email template object.
 */
readonly class MailerData
{
	/** The HTML body goes in the site's email layout (Settings → Mailer). */
	public const string LAYOUT_DEFAULT = 'default';

	/** The HTML body is sent exactly as written. */
	public const string LAYOUT_NONE = 'none';

	public function __construct(
		public string $id,
		public bool $active,
		public string $name,
		public string $description,
		public string $from,
		public string $fromName,
		public string $to,
		public string $toName,
		public string $replyTo,
		public string $cc,
		public string $bcc,
		public string $subject,
		public string $bodyHtml,
		public string $bodyText,
		public string $bulkCollection,
		public string $bulkInclude,
		public string $bulkExclude,
		public bool $requireBotProtection = false,
		public string $layout = self::LAYOUT_DEFAULT,
	) {
	}

	/**
	 * Create from array.
	 *
	 * @param array<string,mixed> $data
	 */
	public static function fromArray(array $data): self
	{
		return new self(
			id: $data['id'] ?? '',
			active: $data['active'] ?? true,
			name: $data['name'] ?? '',
			description: $data['description'] ?? '',
			from: $data['from'] ?? '',
			fromName: $data['fromName'] ?? '',
			to: $data['to'] ?? '',
			toName: $data['toName'] ?? '',
			replyTo: $data['replyTo'] ?? '',
			cc: $data['cc'] ?? '',
			bcc: $data['bcc'] ?? '',
			subject: $data['subject'] ?? '',
			bodyHtml: $data['bodyHtml'] ?? '',
			bodyText: $data['bodyText'] ?? '',
			bulkCollection: $data['bulkCollection'] ?? '',
			bulkInclude: $data['bulkInclude'] ?? '',
			bulkExclude: $data['bulkExclude'] ?? '',
			requireBotProtection: filter_var($data['requireBotProtection'] ?? false, FILTER_VALIDATE_BOOLEAN),
			layout: ($data['layout'] ?? '') === self::LAYOUT_NONE ? self::LAYOUT_NONE : self::LAYOUT_DEFAULT,
		);
	}

	/**
	 * Convert to array.
	 *
	 * @return array<string,mixed>
	 */
	public function toArray(): array
	{
		return [
			'id'                   => $this->id,
			'active'               => $this->active,
			'name'                 => $this->name,
			'description'          => $this->description,
			'from'                 => $this->from,
			'fromName'             => $this->fromName,
			'to'                   => $this->to,
			'toName'               => $this->toName,
			'replyTo'              => $this->replyTo,
			'cc'                   => $this->cc,
			'bcc'                  => $this->bcc,
			'subject'              => $this->subject,
			'bodyHtml'             => $this->bodyHtml,
			'bodyText'             => $this->bodyText,
			'bulkCollection'       => $this->bulkCollection,
			'bulkInclude'          => $this->bulkInclude,
			'bulkExclude'          => $this->bulkExclude,
			'requireBotProtection' => $this->requireBotProtection,
			'layout'               => $this->layout,
		];
	}
}
