<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Auth\Account\Exception;

use TotalCMS\Domain\Auth\Account\Service\EmailChangeService;
use TotalCMS\Domain\Translation\TranslatableException;

/**
 * A member's request for a new email address was turned away before
 * anything was sent ({@see EmailChangeService::request()}). A
 * DomainException, so the save answers 400 with the message in the
 * visitor's language.
 */
final class EmailChangeRefused extends \DomainException implements TranslatableException
{
	private function __construct(string $message, private readonly string $key)
	{
		parent::__construct($message);
	}

	public static function invalidAddress(): self
	{
		return new self('Please enter a valid email address.', 'flash.invalid_email');
	}

	public static function tooMany(): self
	{
		return new self('Too many email changes requested. Please try again later.', 'email_change.too_many');
	}

	public static function notStored(): self
	{
		return new self('The email change could not be started. Please try again.', 'email_change.not_stored');
	}

	#[\Override]
	public function translationKey(): string
	{
		return $this->key;
	}

	/** @return array<string,string> */
	#[\Override]
	public function translationParameters(): array
	{
		return [];
	}
}
