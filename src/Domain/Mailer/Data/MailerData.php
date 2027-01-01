<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Mailer\Data;

use TotalCMS\Domain\Mailer\Service\EmailLayout;

/**
 * MailerData represents an email template object.
 */
readonly class MailerData
{
	/** The HTML body is sent exactly as written. */
	public const string LAYOUT_NONE = 'none';

	/** The HTML body goes in the layout the site has chosen (Settings → Mailer). */
	public const string LAYOUT_SITE = 'default';

	/**
	 * A third kind of value names an email template of Site Builder, as
	 * `email/<id>`: see EmailLayout::isTemplateChoice().
	 */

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
		public string $layout = self::LAYOUT_NONE,
		public string $preheader = '',
		public string $footerNote = '',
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
			layout: self::layoutOf($data['layout'] ?? null),
			preheader: is_string($data['preheader'] ?? null) ? $data['preheader'] : '',
			footerNote: is_string($data['footerNote'] ?? null) ? $data['footerNote'] : '',
		);
	}

	/**
	 * A stored Layout as one of the three kinds. A mailer saved before the
	 * field existed has none stored and is sent as written, so an update
	 * changes no mail a site already sends; so is a value that is not a
	 * layout at all.
	 */
	private static function layoutOf(mixed $stored): string
	{
		if ($stored === self::LAYOUT_SITE || (is_string($stored) && EmailLayout::isTemplateChoice($stored))) {
			return $stored;
		}

		return self::LAYOUT_NONE;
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
			'preheader'            => $this->preheader,
			'bodyHtml'             => $this->bodyHtml,
			'bodyText'             => $this->bodyText,
			'footerNote'           => $this->footerNote,
			'bulkCollection'       => $this->bulkCollection,
			'bulkInclude'          => $this->bulkInclude,
			'bulkExclude'          => $this->bulkExclude,
			'requireBotProtection' => $this->requireBotProtection,
			'layout'               => $this->layout,
		];
	}
}
