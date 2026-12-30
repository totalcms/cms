<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Commerce\Store\Service;

use TotalCMS\Domain\Commerce\Exception\CommerceException;
use TotalCMS\Domain\Translation\TranslationService;

/**
 * The store's own words, in the language of whoever reads them.
 *
 * Every text is in the admin catalog under `commerce.`, as the rating and
 * comments widgets' are under `rating.` and `comments.`. A buyer reads the
 * site's language, or the page's when the request names it (`X-Locale`);
 * staff read their own. A text the reader's catalog does not have is read
 * from the English one.
 */
final readonly class CommerceText
{
	private const string PREFIX = 'commerce.';

	public function __construct(private TranslationService $translator)
	{
	}

	/**
	 * @param string                   $key    the catalog key, without `commerce.`
	 * @param array<string,string|int> $params what fills the text's `{name}` places
	 */
	public function say(string $key, array $params = []): string
	{
		return $this->translator->trans(self::PREFIX . $key, array_map(strval(...), $params));
	}

	/**
	 * The text for $key, or null when no catalog has it: a status or a
	 * reason added later, which its caller then shows as it is stored.
	 *
	 * @param array<string,string|int> $params
	 */
	public function find(string $key, array $params = []): ?string
	{
		$text = $this->say($key, $params);

		return $text === self::PREFIX . $key ? null : $text;
	}

	/**
	 * The language to record for an order: the one the checkout's page said
	 * it was in, or the one the store is speaking to this request. The page's
	 * need not be one the store has words for: a site in French sends its own
	 * emails in French.
	 */
	public function languageOf(string $asked): string
	{
		return TranslationService::canonical($asked) ?? $this->translator->getLocale();
	}

	/**
	 * Run $work in the language an order or a subscription was bought in,
	 * so the pages and emails about it are in its buyer's language. One
	 * bought before orders kept a language, or in a language the store has
	 * no words for, leaves the language as it is.
	 *
	 * @template T
	 *
	 * @param callable(): T $work
	 *
	 * @return T
	 */
	public function in(string $locale, callable $work): mixed
	{
		return $this->translator->inLocale($locale, $work);
	}

	/**
	 * Why the store refused, for the person it refused. A refusal that
	 * carries its own words (a checkout validator's) is given as written.
	 */
	public function refusal(CommerceException $e): string
	{
		if ($e->textKey === '') {
			return $e->getMessage();
		}

		return $this->find('refusal.' . $e->textKey, $e->params) ?? $e->getMessage();
	}
}
