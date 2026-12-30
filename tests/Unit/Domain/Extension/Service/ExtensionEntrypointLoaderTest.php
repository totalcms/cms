<?php

declare(strict_types=1);

use TotalCMS\Domain\Extension\Data\ExtensionManifest;
use TotalCMS\Domain\Extension\Exception\EntrypointLoadException;
use TotalCMS\Domain\Extension\Service\ExtensionAutoloader;
use TotalCMS\Domain\Extension\Service\ExtensionEntrypointLoader;

beforeEach(function (): void {
	$this->dir = sys_get_temp_dir() . '/tcms-ext-' . uniqid();
	mkdir($this->dir, 0755, true);
});

afterEach(function (): void {
	exec('rm -rf ' . escapeshellarg($this->dir));
});

function loaderManifest(string $entrypoint): ExtensionManifest
{
	return new ExtensionManifest('acme/thing', 'Thing', '', '1.0.0', [], $entrypoint, null, '', [], 'MIT');
}

test('the class name is read from the file, skipping ::class fetches and comments', function (): void {
	file_put_contents($this->dir . '/ext.php', "<?php\nnamespace Acme\\Thing;\n// Foo::class in a comment\n\$x = \\Other::class;\n/** @var class-string */\nfinal class ThingExtension {}\n");

	expect(ExtensionEntrypointLoader::classNameIn($this->dir . '/ext.php'))->toBe('Acme\\Thing\\ThingExtension');
});

test('a file with no class, or that cannot be read, has no class name', function (): void {
	file_put_contents($this->dir . '/none.php', "<?php\nreturn 1;\n");

	expect(ExtensionEntrypointLoader::classNameIn($this->dir . '/none.php'))->toBeNull()
		->and(ExtensionEntrypointLoader::classNameIn($this->dir . '/missing.php'))->toBeNull();
});

test('a missing entrypoint is refused with the message the state records', function (): void {
	expect(fn () => (new ExtensionEntrypointLoader())->load(loaderManifest('extension.php'), $this->dir))
		->toThrow(EntrypointLoadException::class, 'Entrypoint not found: extension.php');
});

test('a class that is not an extension is refused after loading', function (): void {
	file_put_contents($this->dir . '/plain.php', "<?php\nnamespace Acme\\Plain" . uniqid() . ";\nclass NotAnExtension {}\n");

	expect(fn () => (new ExtensionEntrypointLoader())->load(loaderManifest('plain.php'), $this->dir))
		->toThrow(EntrypointLoadException::class, 'does not implement ExtensionInterface');
});

// Only the file up to its class declaration is tokenized (a bundled entry
// file can run to megabytes); anything that fools that prefix falls back to
// the whole file, so the answer never changes.

test('a class declared after a heredoc that mentions a class at line start is still found', function (): void {
	file_put_contents($this->dir . '/heredoc.php', "<?php\nnamespace Acme\\Doc;\n\$tpl = <<<TXT\nclass Fake extends Nothing\nTXT;\n\$s = \"\nclass Quoted\n\";\nfinal readonly class RealExtension {}\n");

	expect(ExtensionEntrypointLoader::classNameIn($this->dir . '/heredoc.php'))->toBe('Acme\\Doc\\RealExtension');
});

test('an attribute on the declaration line still resolves the class', function (): void {
	file_put_contents($this->dir . '/attr.php', "<?php\nnamespace Acme\\Attr;\n#[\\AllowDynamicProperties] class Tagged {}\n");

	expect(ExtensionEntrypointLoader::classNameIn($this->dir . '/attr.php'))->toBe('Acme\\Attr\\Tagged');
});

test('a class at the end of a large file is found', function (): void {
	$filler = str_repeat('function f' . uniqid() . "() { return 'x'; }\n", 20000);
	file_put_contents($this->dir . '/big.php', "<?php\nnamespace Acme\\Big;\n" . $filler . "abstract class Late {}\n");

	expect(ExtensionEntrypointLoader::classNameIn($this->dir . '/big.php'))->toBe('Acme\\Big\\Late');
});

// The manifest's autoload block: an extension Composer did not install
// still finds its own classes, without a vendor/autoload.php.

test('classes under a namespace the manifest maps are found in that folder', function (): void {
	$ns = 'Acme\\Auto' . bin2hex(random_bytes(4));
	mkdir($this->dir . '/src/Service', 0755, true);
	file_put_contents($this->dir . '/src/Service/Greeter.php', "<?php\nnamespace {$ns}\\Service;\nfinal class Greeter {}\n");
	file_put_contents($this->dir . '/Extension.php', "<?php\nnamespace {$ns};\nuse TotalCMS\\Domain\\Extension\\ExtensionContext;\nuse TotalCMS\\Domain\\Extension\\ExtensionInterface;\nfinal class Extension implements ExtensionInterface {\n\tpublic function register(ExtensionContext \$context): void {}\n\tpublic function boot(ExtensionContext \$context): void {}\n}\n");

	$manifest = ExtensionManifest::fromArray(['id' => 'acme/auto', 'name' => 'Auto', 'autoload' => ['psr-4' => [$ns . '\\' => 'src/']]]);
	$class    = (new ExtensionEntrypointLoader())->load($manifest, $this->dir);

	expect($class)->toBe($ns . '\\Extension')
		->and(class_exists($ns . '\\Service\\Greeter'))->toBeTrue()
		->and(class_exists($ns . '\\Service\\Missing'))->toBeFalse();
});

test('a namespace takes a list of folders, searched in the order given', function (): void {
	$ns = 'Acme\\Folders' . bin2hex(random_bytes(4));
	mkdir($this->dir . '/src', 0755, true);
	mkdir($this->dir . '/lib', 0755, true);
	file_put_contents($this->dir . '/src/First.php', "<?php\nnamespace {$ns};\nfinal class First { public const FROM = 'src'; }\n");
	file_put_contents($this->dir . '/lib/First.php', "<?php\nnamespace {$ns};\nfinal class First { public const FROM = 'lib'; }\n");
	file_put_contents($this->dir . '/lib/Second.php', "<?php\nnamespace {$ns};\nfinal class Second {}\n");

	$manifest = ExtensionManifest::fromArray(['id' => 'acme/folders', 'name' => 'Folders', 'autoload' => ['psr-4' => [$ns . '\\' => ['src/', 'lib/']]]]);
	ExtensionAutoloader::register($manifest, $this->dir);

	expect($manifest->autoload)->toBe([$ns . '\\' => ['src/', 'lib/']])
		->and(constant($ns . '\\First::FROM'))->toBe('src')
		->and(class_exists($ns . '\\Second'))->toBeTrue();
});

test('a folder outside the extension is refused wherever it is in the list', function (): void {
	$manifest = ExtensionManifest::fromArray(['id' => 'acme/escape', 'name' => 'Escape', 'autoload' => ['psr-4' => ['Acme\\Escape\\' => ['src/', '../other']]]]);

	expect(fn () => (new ExtensionEntrypointLoader())->load($manifest, $this->dir))
		->toThrow(EntrypointLoadException::class, 'is outside the extension');
});

test('an autoload folder outside the extension is refused', function (): void {
	$manifest = ExtensionManifest::fromArray(['id' => 'acme/escape', 'name' => 'Escape', 'autoload' => ['psr-4' => ['Acme\\Escape\\' => '../other']]]);

	expect(fn () => (new ExtensionEntrypointLoader())->load($manifest, $this->dir))
		->toThrow(EntrypointLoadException::class, 'is outside the extension');
});

test('an extension cannot autoload classes into the Total CMS namespace', function (): void {
	$manifest = ExtensionManifest::fromArray(['id' => 'acme/core', 'name' => 'Core', 'autoload' => ['psr-4' => ['TotalCMS\\Domain\\' => 'src/']]]);

	expect(fn () => (new ExtensionEntrypointLoader())->load($manifest, $this->dir))
		->toThrow(EntrypointLoadException::class, 'belongs to Total CMS');
});

test('a manifest with no autoload block, or a malformed one, maps nothing', function (): void {
	expect(ExtensionManifest::fromArray(['id' => 'acme/none'])->autoload)->toBe([])
		->and(ExtensionManifest::fromArray(['id' => 'acme/odd', 'autoload' => ['psr-4' => ['Acme\\Odd\\' => [7, null], 'Acme\\Other\\' => true, 0 => 'src/']]])->autoload)->toBe([])
		->and(ExtensionManifest::fromArray(['id' => 'acme/odd', 'autoload' => 'src/'])->autoload)->toBe([]);
});

// Reserved namespaces. TotalCMSExt\ is the namespace of Total CMS's own
// extensions: a copy of one that kept it declares the same classes.

test('another vendor cannot autoload classes into the namespace of Total CMS\'s own extensions', function (): void {
	$manifest = ExtensionManifest::fromArray(['id' => 'acme/copy', 'name' => 'Copy', 'autoload' => ['psr-4' => ['TotalCMSExt\\Copy\\' => 'src/']]]);

	expect(fn () => (new ExtensionEntrypointLoader())->load($manifest, $this->dir))
		->toThrow(EntrypointLoadException::class, "belongs to Total CMS's own extensions");
});

test('an entry class in a reserved namespace is refused before its file runs', function (string $namespace, string $reason): void {
	$class = 'Entry' . bin2hex(random_bytes(4));
	file_put_contents($this->dir . '/Extension.php', "<?php\nnamespace {$namespace};\nfinal class {$class} {}\n");

	expect(fn () => (new ExtensionEntrypointLoader())->load(loaderManifest('Extension.php'), $this->dir))
		->toThrow(EntrypointLoadException::class, $reason)
		->and(class_exists($namespace . '\\' . $class, false))->toBeFalse();
})->with([
	'Total CMS\'s own extensions' => ['TotalCMSExt\\Copied', "belongs to Total CMS's own extensions. Use your own vendor namespace."],
	'core'                        => ['TotalCMS\\Domain\\Copied', 'belongs to Total CMS. Use your own vendor namespace.'],
]);

test('the totalcms vendor loads its entry class from TotalCMSExt', function (): void {
	$ns = 'TotalCMSExt\\Own' . bin2hex(random_bytes(4));
	file_put_contents($this->dir . '/Extension.php', "<?php\nnamespace {$ns};\nuse TotalCMS\\Domain\\Extension\\ExtensionContext;\nuse TotalCMS\\Domain\\Extension\\ExtensionInterface;\nfinal class Extension implements ExtensionInterface {\n\tpublic function register(ExtensionContext \$context): void {}\n\tpublic function boot(ExtensionContext \$context): void {}\n}\n");

	$manifest = ExtensionManifest::fromArray(['id' => 'totalcms/own', 'name' => 'Own', 'autoload' => ['psr-4' => [$ns . '\\' => 'src/']]]);

	expect((new ExtensionEntrypointLoader())->load($manifest, $this->dir))->toBe($ns . '\\Extension');
});
