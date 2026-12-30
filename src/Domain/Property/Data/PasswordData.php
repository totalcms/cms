<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Property\Data;

/**
 * String type property data.
 */
class PasswordData extends PropertyData implements \Stringable
{
	public string $hash = '';

	public function __construct(string $password = '', public array $settings = [])
	{
		if ($password !== '') {
			// Only set the hash if a password is defined
			$this->hash = self::isHash($password) ? $password : $this->hashPassword($password);
		}
	}

	private function hashPassword(string $password): string
	{
		return password_hash($password, PASSWORD_DEFAULT);
	}

	/**
	 * Whether a value is already a hash, which is stored as it is: an object
	 * read back from its file, or an import of accounts from another site.
	 */
	public static function isHash(string $password): bool
	{
		return password_get_info($password)['algo'] !== null;
	}

	#[\Override]
	public function transform(): string
	{
		// The stored hash. API responses and the index leave password
		// properties out entirely — see ObjectData::toArrayWithoutPasswords().
		return (string)$this;
	}

	#[\Override]
	public function __toString(): string
	{
		return $this->hash;
	}
}
