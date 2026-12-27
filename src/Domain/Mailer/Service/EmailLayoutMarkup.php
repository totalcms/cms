<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Mailer\Service;

/**
 * The markup and the styles of the email layout: a small logo and the
 * site's name above a white sheet on a soft grey page, with a muted footer
 * under the sheet. EmailLayout decides whether a mail gets it and with what;
 * this class only writes it.
 *
 * The styles are a stylesheet here and attributes in the mail: EmailLayout
 * writes each rule onto the tags it matches, since Gmail and Outlook drop a
 * style block. Only the phone padding stays a block, as a media query
 * cannot be an attribute.
 *
 * The column is as wide as its window, up to 600px: a table with a fixed
 * width does not obey max-width, and the mail would scroll sideways on a
 * phone. Outlook on Windows ignores max-width, so it gets the 600 from a
 * table in a comment only it reads.
 */
final class EmailLayoutMarkup
{
	private const string FONT = "-apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif";

	private const string MONO = 'ui-monospace, SFMono-Regular, Menlo, Consolas, monospace';

	/**
	 * The page around a body. Every value is escaped here, so the caller
	 * passes plain text; $body, $footer and $styles are markup already.
	 *
	 * @param array{title: string, name: string, logo: string, body: string, footer: string, styles: string} $parts
	 */
	public static function page(array $parts): string
	{
		$e    = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
		$logo = $parts['logo'] === '' ? '' : '<td class="mail-logo"><img src="' . $e($parts['logo']) . '" height="36" alt=""></td>';
		$name = $parts['name'] === '' ? '' : '<td class="mail-name">' . $e($parts['name']) . '</td>';
		$head = $logo . $name === '' ? '' : '<tr><td class="mail-brand"><table role="presentation" cellspacing="0" cellpadding="0"><tr>' . $logo . $name . '</tr></table></td></tr>';

		return <<<HTML
			<!DOCTYPE html>
			<html lang="en">
			<head>
			<meta charset="utf-8">
			<meta name="viewport" content="width=device-width, initial-scale=1">
			<meta name="color-scheme" content="light only">
			<title>{$e($parts['title'])}</title>
			<style>@media (max-width: 620px) { .mail-sheet { padding: 28px 22px 24px !important; } .mail-page { padding: 20px 10px 28px !important; } }</style>
			{$parts['styles']}
			</head>
			<body class="mail-body">
			<table role="presentation" class="mail-page-table" width="100%" cellspacing="0" cellpadding="0"><tr><td class="mail-page" align="center">
			<!--[if mso]><table role="presentation" width="600" align="center" cellspacing="0" cellpadding="0"><tr><td><![endif]-->
			<table role="presentation" class="mail-column" width="100%" cellspacing="0" cellpadding="0">
			{$head}
			<tr><td class="mail-sheet">
			{$parts['body']}
			</td></tr>
			<tr><td class="mail-footer">{$parts['footer']}</td></tr>
			</table>
			<!--[if mso]></td></tr></table><![endif]-->
			</td></tr></table>
			</body>
			</html>
			HTML;
	}

	/**
	 * The stylesheet. Rules for a plain tag (p, h1, a) reach only what is in
	 * the sheet, so the layout's own cells keep their look; a plain table is
	 * left alone, since Inky lays a mail out with tables.
	 *
	 * @param string $accent     the button and the rule beside a code, as #rrggbb
	 * @param string $accentText the text on the button: dark or white, whichever reads
	 * @param string $tint       the background of a code: the accent, nearly white
	 */
	public static function styles(string $accent, string $accentText, string $tint): string
	{
		$font = self::FONT;
		$mono = self::MONO;

		return <<<CSS
			body.mail-body { margin: 0; padding: 0; background: #f4f3f1; }
			table.mail-page-table { background: #f4f3f1; }
			td.mail-page { padding: 32px 16px 40px; }
			table.mail-column { width: 100%; max-width: 600px; margin: 0 auto; }
			td, th { font-family: {$font}; }
			td.mail-brand { padding: 0 4px 18px; }
			td.mail-logo { padding-right: 10px; }
			td.mail-logo img { display: block; height: 36px; width: auto; max-width: 220px; border: 0; border-radius: 8px; }
			td.mail-name { font-size: 17px; font-weight: 700; letter-spacing: -0.01em; color: #1c1917; }
			td.mail-sheet { background: #ffffff; border: 1px solid #e7e5e4; border-radius: 12px; padding: 38px 40px 34px; font-size: 16px; line-height: 1.6; color: #292524; text-align: left; }
			td.mail-footer { padding: 20px 6px 0; color: #78716c; font-size: 12.5px; line-height: 1.6; text-align: left; }
			td.mail-footer a { color: #78716c; text-decoration: underline; }

			.mail-sheet h1 { margin: 0 0 18px; font-size: 25px; line-height: 1.25; font-weight: 700; letter-spacing: -0.02em; color: #1c1917; }
			.mail-sheet h2 { margin: 28px 0 10px; font-size: 18px; line-height: 1.3; font-weight: 700; color: #1c1917; }
			.mail-sheet h3 { margin: 24px 0 8px; font-size: 16px; line-height: 1.3; font-weight: 700; color: #1c1917; }
			.mail-sheet p { margin: 0 0 16px; }
			.mail-sheet ul, .mail-sheet ol { margin: 0 0 16px; padding-left: 22px; }
			.mail-sheet li { margin: 0 0 6px; }
			.mail-sheet a { color: #1c1917; text-decoration: underline; }
			.mail-sheet hr { border: 0; border-top: 1px solid #e7e5e4; height: 0; margin: 24px 0; }
			.mail-sheet img { max-width: 100%; }

			.mail-sheet a.button, .mail-sheet table.button a { display: inline-block; background: {$accent}; color: {$accentText}; font-weight: 600; text-decoration: none; padding: 12px 22px; border-radius: 8px; }

			.mail-sheet table.details { width: 100%; border-collapse: collapse; border-spacing: 0; margin: 6px 0 20px; font-size: 15px; }
			.mail-sheet table.details td, .mail-sheet table.details th { padding: 10px 0; border-top: 1px solid #e7e5e4; color: #57534e; text-align: left; font-weight: 400; vertical-align: top; }
			.mail-sheet table.details td:last-child, .mail-sheet table.details th:last-child { color: #292524; text-align: right; padding-left: 16px; }
			.mail-sheet table.details td:only-child, .mail-sheet table.details th:only-child { text-align: left; padding-left: 0; }
			.mail-sheet table.details tr.total td, .mail-sheet table.details tr.total th { border-top: 2px solid #1c1917; font-weight: 700; color: #1c1917; font-size: 16px; }

			.mail-sheet p.code, .mail-sheet div.code { margin: 14px 0 20px; padding: 14px 16px; background: {$tint}; border-left: 4px solid {$accent}; border-radius: 0 8px 8px 0; font-family: {$mono}; font-size: 17px; letter-spacing: 0.02em; color: #1c1917; word-break: break-all; }
			.mail-sheet p.note, .mail-sheet div.note { font-size: 13.5px; line-height: 1.55; color: #78716c; }
			.mail-sheet p.note a, .mail-sheet div.note a { color: #78716c; word-break: break-all; }
			CSS;
	}
}
