<?php

declare(strict_types=1);

namespace TotalCMS\Domain\RewriteRules\Service;

use Psr\Http\Message\UriInterface;
use TotalCMS\Domain\Collection\Data\CollectionData;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\RewriteRules\Data\InstallResult;
use TotalCMS\Domain\RewriteRules\Data\RewriteBlock;
use TotalCMS\Domain\Session\Service\PhpSession;

/**
 * One submit of a Rewrite Rules button, from the admin page or the wizard:
 * works out what the block should hold, saves it, and leaves the result for
 * the page that is shown next.
 */
final readonly class RewriteRulesForm
{
	public const string FLASH = 'rewrite-rules';

	public function __construct(
		private RewriteRulesInstaller $installer,
		private CollectionFetcher $collections,
		private PhpSession $session,
	) {
	}

	/**
	 * @param array<mixed> $body `do` is install-site, remove-site, add-pretty or remove-pretty;
	 *                           `collection` and `path` go with the last two; `skip_test` of '1'
	 *                           writes without the test
	 */
	public function submit(array $body, UriInterface $uri): InstallResult
	{
		$do         = $this->text($body['do'] ?? '');
		$collection = $this->text($body['collection'] ?? '');
		$path       = $this->text($body['path'] ?? '');
		$wanted     = $this->wanted($do, $collection, $path);

		$result = $wanted instanceof RewriteBlock
			? $this->installer->save($wanted, $uri->getScheme() . '://' . $uri->getAuthority(), ($body['skip_test'] ?? '') === '1')
			: new InstallResult(false, 'invalid');

		$this->session->getFlash()->set(self::FLASH, [(string)json_encode([
			'ok'         => $result->ok,
			'code'       => $result->code,
			'backup'     => $result->backup,
			'do'         => $do,
			'collection' => $collection,
			'path'       => $path,
		])]);

		return $result;
	}

	/**
	 * The result of the submit before this page, once.
	 *
	 * @return array{ok:bool,code:string,backup:?string,do:string,collection:string,path:string}|null
	 */
	public function notice(): ?array
	{
		$flash = $this->session->getFlash();
		if (!$flash->has(self::FLASH)) {
			return null;
		}

		$notice = json_decode($flash->get(self::FLASH)[0] ?? '', true);
		if (!is_array($notice)) {
			return null;
		}

		return [
			'ok'         => ($notice['ok'] ?? false) === true,
			'code'       => $this->text($notice['code'] ?? ''),
			'backup'     => is_string($notice['backup'] ?? null) ? $notice['backup'] : null,
			'do'         => $this->text($notice['do'] ?? ''),
			'collection' => $this->text($notice['collection'] ?? ''),
			'path'       => $this->text($notice['path'] ?? ''),
		];
	}

	private function wanted(string $do, string $collection, string $path): ?RewriteBlock
	{
		$block = $this->installer->current();

		return match ($do) {
			'install-site'  => $block->withSiteRules(true),
			'remove-site'   => $block->withSiteRules(false),
			'remove-pretty' => $block->withoutPrettyUrl($collection),
			// A rule for a collection that is not there would be one nobody could find again.
			'add-pretty'    => PrettyUrlRule::isValidCollection($collection) && $this->collections->fetchCollection($collection) instanceof CollectionData
				? $block->withPrettyUrl($collection, $path)
				: null,
			default         => null,
		};
	}

	private function text(mixed $value): string
	{
		return is_string($value) ? trim($value) : '';
	}
}
