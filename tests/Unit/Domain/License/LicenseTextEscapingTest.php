<?php

declare(strict_types=1);

// The admin's Twig engine does not escape by default, and two pieces of
// license text come from outside: the status message (unsigned JSON from the
// license server) and the reason an offline license file was refused. Both
// are shown to every admin, so both are escaped where they are printed.

it('escapes license text where the admin prints it', function (string $template, string $escaped, string $raw): void {
	$source = (string)file_get_contents(dirname(__DIR__, 4) . '/resources/templates/' . $template);

	expect($source)->toContain($escaped)->not->toContain($raw);
})->with([
	'the sidebar tooltip'            => ['admin-dashboard.twig', "{{ licenseStatus.tooltip|e('html_attr') }}", '{{ licenseStatus.tooltip }}'],
	'the offline license file error' => ['admin/utils/license-manager.twig', '{{ offlineDetails.error|e }}', '{{ offlineDetails.error }}'],
]);
