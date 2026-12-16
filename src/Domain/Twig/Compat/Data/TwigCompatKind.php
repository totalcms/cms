<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Twig\Compat\Data;

/**
 * The kinds of Twig 4 change a template can run into, each with its own
 * plain-language title and fix in the admin translations
 * (`twig4.kind.{value}`, `twig4.fix.{value}`).
 *
 * Twig's own message is kept alongside: it names the operator, macro or
 * argument, which the generic fix cannot.
 */
enum TwigCompatKind: string
{
	case Precedence      = 'precedence';
	case Escape          = 'escape';
	case MacroArguments  = 'macro_arguments';
	case MacroMissingArg = 'macro_missing_arg';
	case MacroCase       = 'macro_case';
	case MacroParens     = 'macro_parens';
	case TagRoot         = 'tag_root';
	case Spaceless       = 'spaceless';
	case SandboxTag      = 'sandbox_tag';
	case Deprecated      = 'deprecated';
	case SyntaxError     = 'syntax_error';
	case Other           = 'other';

	/**
	 * Sort Twig's message into a kind. The patterns match the 3.x wording
	 * (vendor/twig/twig, 3.29–3.31); anything unrecognized is Other and still
	 * shows Twig's message.
	 */
	public static function classify(string $message): self
	{
		return match (true) {
			str_contains($message, 'operator will change its precedence')             => self::Precedence,
			str_contains($message, 'should not be escaped')                           => self::Escape,
			str_contains($message, 'Passing more arguments than the macro'),
			str_contains($message, 'unknown named argument')                          => self::MacroArguments,
			str_contains($message, 'argument of macro')                               => self::MacroMissingArg,
			str_contains($message, 'macro names will be case-sensitive')              => self::MacroCase,
			str_contains($message, 'parentheses when calling'),
			str_contains($message, 'parentheses when testing a macro')                       => self::MacroParens,
			str_contains($message, 'outside the root of a template')                         => self::TagRoot,
			str_contains($message, '"spaceless" is deprecated')                              => self::Spaceless,
			str_contains($message, 'The "sandbox" tag is deprecated')                        => self::SandboxTag,
			(bool)preg_match('/^Since \S+ [\d.]+: Twig (Filter|Function|Test) "/', $message) => self::Deprecated,
			default                                                                          => self::Other,
		};
	}
}
