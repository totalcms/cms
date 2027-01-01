<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Session\Service;

use TotalCMS\Domain\Session\Contract\FlashInterface;
use TotalCMS\Domain\Session\Contract\SessionInterface;
use TotalCMS\Domain\Session\Contract\SessionManagerInterface;
use TotalCMS\Domain\Session\Exception\SessionException;

/**
 * The visitor's session, kept by PHP's own session functions.
 *
 * Core's own class since 3.7: it replaced the odan/session package, whose
 * behavior it keeps. Before the session starts, every read finds nothing and
 * every write is kept only for the request.
 */
final class PhpSession implements SessionInterface, SessionManagerInterface
{
	/** @var array<string,mixed> */
	private array $storage;

	private Flash $flash;

	/**
	 * What start() applies itself. Any other option given to the constructor
	 * is a `session.*` ini setting.
	 *
	 * @var array<string,mixed>
	 */
	private array $options = [
		'id'            => null,
		'name'          => null,
		'lifetime'      => 7200,
		'path'          => null,
		'domain'        => null,
		'secure'        => false,
		'httponly'      => true,
		'cache_limiter' => 'nocache',
	];

	/**
	 * @param array<string,mixed> $options
	 */
	public function __construct(array $options = [])
	{
		$empty         = [];
		$this->storage = &$empty;
		$this->flash   = new Flash($empty);

		foreach (array_keys($this->options) as $key) {
			if (array_key_exists($key, $options)) {
				$this->options[$key] = $options[$key];
				unset($options[$key]);
			}
		}

		foreach ($options as $key => $value) {
			if (is_scalar($value) || $value === null) {
				ini_set('session.' . $key, $value);
			}
		}
	}

	/** @SuppressWarnings("PHPMD.Superglobals") */
	#[\Override]
	public function start(): void
	{
		if ($this->isStarted()) {
			throw new SessionException('Failed to start the session: Already started.');
		}

		if (headers_sent($file, $line) && filter_var(ini_get('session.use_cookies'), FILTER_VALIDATE_BOOLEAN)) {
			throw new SessionException(sprintf(
				'Failed to start the session because headers have already been sent by "%s" at line %d.',
				$file,
				$line,
			));
		}

		// Given in full here, which is why `secure` and `httponly` must arrive
		// as options: these values win over the session.cookie_* ini settings.
		$current = session_get_cookie_params();
		session_set_cookie_params(
			(int)($this->option('lifetime') ?: $current['lifetime']),
			(string)($this->option('path') ?: $current['path']),
			(string)($this->option('domain') ?: $current['domain']),
			(bool)$this->options['secure'],
			(bool)$this->options['httponly'],
		);

		// No name leaves PHP's own, which is the one a host page opened.
		$name = $this->option('name');
		if ($name !== '') {
			session_name($name);
		}

		session_cache_limiter($this->option('cache_limiter'));

		$id = $this->option('id');
		if ($id !== '') {
			session_id($id);
		}

		if (!session_start()) {
			throw new SessionException('Failed to start the session.');
		}

		$this->storage = &$_SESSION;
		$this->flash   = new Flash($_SESSION);
	}

	#[\Override]
	public function isStarted(): bool
	{
		return session_status() === PHP_SESSION_ACTIVE;
	}

	#[\Override]
	public function regenerateId(): void
	{
		if (!$this->isStarted()) {
			throw new SessionException('Cannot regenerate the session ID for non-active sessions.');
		}

		if (headers_sent()) {
			throw new SessionException('Headers have already been sent.');
		}

		if (!session_regenerate_id(true)) {
			throw new SessionException('The session ID could not be regenerated.');
		}
	}

	#[\Override]
	public function destroy(): void
	{
		if (!$this->isStarted()) {
			return;
		}

		$this->clear();

		if (filter_var(ini_get('session.use_cookies'), FILTER_VALIDATE_BOOLEAN)) {
			$params = session_get_cookie_params();
			setcookie(
				$this->getName(),
				'',
				time() - 42000,
				$params['path'],
				$params['domain'],
				$params['secure'],
				$params['httponly'],
			);
		}

		if (!session_unset()) {
			throw new SessionException('The session could not be unset.');
		}

		if (!session_destroy()) {
			throw new SessionException('The session could not be destroyed.');
		}
	}

	#[\Override]
	public function getId(): string
	{
		return (string)session_id();
	}

	#[\Override]
	public function getName(): string
	{
		return (string)session_name();
	}

	#[\Override]
	public function get(string $key, mixed $default = null): mixed
	{
		return $this->storage[$key] ?? $default;
	}

	#[\Override]
	public function all(): array
	{
		return $this->storage;
	}

	#[\Override]
	public function set(string $key, mixed $value): void
	{
		$this->storage[$key] = $value;
	}

	#[\Override]
	public function setValues(array $values): void
	{
		foreach ($values as $key => $value) {
			$this->storage[$key] = $value;
		}
	}

	#[\Override]
	public function has(string $key): bool
	{
		return array_key_exists($key, $this->storage);
	}

	#[\Override]
	public function delete(string $key): void
	{
		unset($this->storage[$key]);
	}

	#[\Override]
	public function clear(): void
	{
		foreach (array_keys($this->storage) as $key) {
			unset($this->storage[$key]);
		}
	}

	#[\Override]
	public function save(): void
	{
		session_write_close();
	}

	#[\Override]
	public function getFlash(): FlashInterface
	{
		return $this->flash;
	}

	/**
	 * An option as text: '' when it is not set.
	 */
	private function option(string $key): string
	{
		$value = $this->options[$key] ?? '';

		return is_scalar($value) ? (string)$value : '';
	}
}
