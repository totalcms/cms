<?php

namespace TotalCMS\Domain\Property\Data;

/**
 * Email type property data.
 *
 * An address is stored in lowercase, so that one person is one value however
 * they typed it: a unique email holds one account per address, and a lookup
 * by email is an exact match. A property that has to keep the case it was
 * given says so with `"settings": {"lowercase": false}`.
 */
class EmailData extends PropertyData implements \Stringable
{
	public string $email;

	public function __construct(string $email = '', public array $settings = [])
	{
		$this->email = $this->cleanEmail($email);
	}

	private function cleanEmail(string $email): string
	{
		if ($email === '') {
			return $email;
		}

		$email = filter_var($email, FILTER_SANITIZE_EMAIL);

		if ($email === false || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
			throw new \InvalidArgumentException('Invalid email');
		}

		return $this->keepsCase() ? $email : strtolower($email);
	}

	/** Whether the property's settings turn lowercasing off. */
	private function keepsCase(): bool
	{
		return ($this->settings['lowercase'] ?? true) === false;
	}

	#[\Override]
	public function transform(): string
	{
		return (string)$this;
	}

	#[\Override]
	public function __toString(): string
	{
		return $this->email;
	}
}
