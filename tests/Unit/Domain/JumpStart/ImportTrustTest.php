<?php

declare(strict_types=1);

use TotalCMS\Domain\JumpStart\Data\ImportTrust;

/**
 * What each level of trust may do. Every import asks these two questions and
 * nothing else, so this table is the whole rule.
 */
it('says what each level may do', function (ImportTrust $trust, bool $code, bool $capped): void {
	expect($trust->allowsCode())->toBe($code)
		->and($trust->capsSize())->toBe($capped);
})->with([
	'nobody stands behind the file'  => [ImportTrust::None, false, true],
	'a super admin stands behind it' => [ImportTrust::Code, true, true],
	'the operator\'s own export'     => [ImportTrust::WholeSite, true, false],
]);

it('has no level that lifts the sizes without trusting the code', function (): void {
	foreach (ImportTrust::cases() as $trust) {
		expect($trust->capsSize() || $trust->allowsCode())->toBeTrue();
	}
});
