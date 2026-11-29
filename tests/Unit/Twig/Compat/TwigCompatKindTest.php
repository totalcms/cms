<?php

declare(strict_types=1);

use TotalCMS\Domain\Twig\Compat\Data\TwigCompatKind;
use TotalCMS\Domain\Twig\Compat\Service\TwigCompatCollector;

/**
 * Twig 3's deprecation wording (vendor/twig/twig, 3.29–3.31) sorted into the
 * kinds the report explains. A Twig release that rewords a message lands it in
 * Other, which still shows Twig's text: this pins the wording we rely on.
 */
it('sorts each Twig message into its kind', function (string $message, TwigCompatKind $kind): void {
	expect(TwigCompatKind::classify($message))->toBe($kind);
})->with([
	'precedence'  => ['Since twig/twig 3.15: As the "~" infix operator will change its precedence in the next major version, add explicit parentheses to avoid behavior change in "a.twig" at line 1.', TwigCompatKind::Precedence],
	'escape'      => ['Since twig/twig 3.12: Character "#" should not be escaped; the "\" character is ignored in Twig 3 but will not be in Twig 4. Please remove the extra "\" character at position 2 in "a.twig" at line 1.', TwigCompatKind::Escape],
	'extra args'  => ['Since twig/twig 3.29: Passing more arguments than the macro "m" accepts is deprecated and will throw in Twig 4.0; declare a variadic argument ("...name") in the macro definition to accept extra arguments (in "a.twig" at line 2).', TwigCompatKind::MacroArguments],
	'named arg'   => ['Since twig/twig 3.29: Passing the unknown named argument "x" to the macro "m" is deprecated and will throw in Twig 4.0; declare a variadic argument ("...name") in the macro definition to accept it (in "a.twig" at line 2).', TwigCompatKind::MacroArguments],
	'missing arg' => ['Since twig/twig 3.29: Not passing a value for the "b" argument of macro "m" is deprecated and the argument will be required in Twig 4.0; give it a default value in the macro definition or pass a value when calling it (in "a.twig" at line 2).', TwigCompatKind::MacroMissingArg],
	'case'        => ['Since twig/twig 3.29: Calling the macro "myMac" (defined in template "a.twig") as "mymac" is deprecated; macro names will be case-sensitive in Twig 4.0.', TwigCompatKind::MacroCase],
	'parens'      => ['Since twig/twig 3.29: Omitting parentheses when calling the macro "m" is deprecated and will throw a SyntaxError in Twig 4.0; add parentheses after the macro name in "a.twig" at line 3.', TwigCompatKind::MacroParens],
	'root'        => ['Since twig/twig 3.28: Using the "macro" tag outside the root of a template is deprecated in a.twig at line 3.', TwigCompatKind::TagRoot],
	'spaceless'   => ['Since twig/twig 3.12: Twig Filter "spaceless" is deprecated in a.twig at line 4.', TwigCompatKind::Spaceless],
	'sandbox'     => ['Since twig/twig 3.15: The "sandbox" tag is deprecated in "a.twig" at line 1.', TwigCompatKind::SandboxTag],
	'callable'    => ['Since twig/twig 3.9: Twig Function "foo" is deprecated in a.twig at line 1.', TwigCompatKind::Deprecated],
	'unknown'     => ['Since twig/twig 4.0: Something new.', TwigCompatKind::Other],
]);

it('reads the template and line from the end of a message', function (string $message, ?array $expected): void {
	expect(TwigCompatCollector::locationIn($message))->toBe($expected);
})->with([
	'quoted'      => ['… behavior change in "pages/about.twig" at line 12.', ['pages/about.twig', 12]],
	'unquoted'    => ['… is deprecated in pages/blog.twig at line 3.', ['pages/blog.twig', 3]],
	'in brackets' => ['… extra arguments (in "@vendor/x.twig" at line 7).', ['@vendor/x.twig', 7]],
	'none'        => ['… macro names will be case-sensitive in Twig 4.0.', null],
]);
