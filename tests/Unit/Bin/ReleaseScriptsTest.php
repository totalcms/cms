<?php

declare(strict_types=1);

/*
 * The release scripts publish: they create GitHub releases, upload zips and
 * tell the license server that a version exists. These tests run the real
 * scripts in a throwaway git repository, with `gh`, `aws` and `curl` replaced
 * by stubs that record each call, so nothing here reaches the network.
 */

const RELEASE_SCRIPTS = ['gh-releases.sh', 'changelog-notes.sh', 'register-release.sh', 'backfill-release-zips.sh'];

const RELEASE_STUB_GH = <<<'BASH'
	#!/usr/bin/env bash
	echo "gh $*" >> "$STUB_STATE/calls.log"
	[ "$1" = "release" ] || exit 0
	file="$STUB_STATE/releases/$3"
	case "$2" in
		view)
			[ -f "$file" ] || exit 1
			case "$*" in *assets*) cat "$file" ;; esac
			;;
		create) touch "$file" ;;
		edit)   [ -f "$file" ] || exit 1 ;;
		upload)
			[ -f "$file" ] || exit 1
			basename "$4" >> "$file"
			;;
	esac
	exit 0
	BASH;

const RELEASE_STUB_CURL = <<<'BASH'
	#!/usr/bin/env bash
	echo "curl $*" >> "$STUB_STATE/calls.log"
	url=""
	data=""
	for arg in "$@"; do
		case "$arg" in
			http*) url="$arg" ;;
			@*)    data="${arg#@}" ;;
		esac
	done
	case "$url" in
		*/releases/download/*)
			[ -f "$STUB_STATE/download-404" ] && exit 22
			tag=$(echo "$url" | sed -E 's#.*/releases/download/([^/]+)/.*#\1#')
			grep -qx "$(basename "$url")" "$STUB_STATE/releases/$tag" 2>/dev/null || exit 22
			;;
		*/version)
			[ -n "$data" ] && cp "$data" "$STUB_STATE/posted.json"
			code=$(head -1 "$STUB_STATE/post-code" 2>/dev/null || true)
			if [ "$(wc -l < "$STUB_STATE/post-code" 2>/dev/null || echo 0)" -gt 1 ]; then
				sed -i.bak '1d' "$STUB_STATE/post-code"
			fi
			printf '{"answer":"from the license server"}\n%s' "${code:-200}"
			;;
	esac
	exit 0
	BASH;

const RELEASE_STUB_AWS = <<<'BASH'
	#!/usr/bin/env bash
	echo "aws $*" >> "$STUB_STATE/calls.log"
	case "$1 $2" in
		"s3 ls") cat "$STUB_STATE/bucket.txt" ;;
		"s3 cp") echo "zip from the bucket" > "$4" ;;
	esac
	exit 0
	BASH;

/**
 * A git repository with the release scripts, a changelog, the given tags and
 * the stubs. Returns its folder.
 *
 * @param list<string> $tags
 */
function releaseSandbox(array $tags): string
{
	$dir = sys_get_temp_dir() . '/tcms-release-' . bin2hex(random_bytes(6));
	mkdir($dir . '/bin', 0o755, true);
	mkdir($dir . '/stubs');
	mkdir($dir . '/state/releases', 0o755, true);

	foreach (RELEASE_SCRIPTS as $script) {
		$source = dirname(__DIR__, 3) . '/bin/' . $script;
		if (is_file($source)) {
			copy($source, $dir . '/bin/' . $script);
			chmod($dir . '/bin/' . $script, 0o755);
		}
	}

	$stubs = ['gh' => RELEASE_STUB_GH, 'curl' => RELEASE_STUB_CURL, 'aws' => RELEASE_STUB_AWS];
	foreach ($stubs as $name => $stub) {
		file_put_contents($dir . '/stubs/' . $name, (string)preg_replace('/^\t/m', '', $stub) . "\n");
		chmod($dir . '/stubs/' . $name, 0o755);
	}

	$changelog = "# Changelog\n";
	foreach ($tags as $tag) {
		$changelog .= "\n## [{$tag}] - 2026-01-01\n\n- What changed in {$tag}.\n";
	}
	file_put_contents($dir . '/CHANGELOG.md', $changelog);
	file_put_contents($dir . '/state/calls.log', '');

	$git = 'git -c user.name=Tests -c user.email=tests@example.com -c commit.gpgsign=false';
	runReleaseScript($dir, "git init -q && git add -A && {$git} commit -q -m start");
	foreach ($tags as $tag) {
		runReleaseScript($dir, 'git tag ' . escapeshellarg($tag));
	}

	return $dir;
}

/**
 * @param array<string,string> $env
 *
 * @return array{code:int, out:string}
 */
function runReleaseScript(string $dir, string $command, array $env = []): array
{
	$env += [
		'PATH'             => $dir . '/stubs:' . getenv('PATH'),
		'HOME'             => $dir,
		'STUB_STATE'       => $dir . '/state',
		'RELEASE_ZIP_WAIT' => '0',
	];
	$process = proc_open(
		['bash', '-c', $command . ' 2>&1'],
		[0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w']],
		$pipes,
		$dir,
		$env,
	);
	if (!is_resource($process)) {
		throw new RuntimeException('Could not start: ' . $command);
	}
	$out = (string)stream_get_contents($pipes[1]);
	fclose($pipes[1]);

	return ['code' => proc_close($process), 'out' => $out];
}

/** What the stubs were called with, one call per line. */
function releaseCalls(string $dir): string
{
	return (string)file_get_contents($dir . '/state/calls.log');
}

/** A GitHub release the `gh` stub knows, with the files attached to it. */
function releaseOnGitHub(string $dir, string $tag, string ...$assets): void
{
	file_put_contents($dir . '/state/releases/' . $tag, $assets === [] ? '' : implode("\n", $assets) . "\n");
}

/** The zip and the request body `prepare-release.sh` leaves for a version. */
function releaseFiles(string $dir, string $version, ?string $bodyVersion = null): void
{
	file_put_contents($dir . "/totalcms-{$version}.zip", 'zip');
	file_put_contents($dir . "/totalcms-{$version}.release.json", (string)json_encode([
		'versionNumber' => $bodyVersion ?? $version,
		'releaseDate'   => '2026-12-17',
		'buildHash'     => 'abc1234',
		'severity'      => 'minor',
		'changelog'     => "- What changed.\n",
	]));
}

afterEach(function (): void {
	if (isset($this->dir)) {
		recursiveDelete($this->dir);
	}
});

describe('register-release.sh', function (): void {
	it('attaches the zip, checks its public address, then registers the version', function (): void {
		$this->dir = releaseSandbox(['3.7.0']);
		releaseOnGitHub($this->dir, '3.7.0');
		releaseFiles($this->dir, '3.7.0');

		$result = runReleaseScript($this->dir, 'bin/register-release.sh 3.7.0 totalcms-3.7.0.zip', ['TOTALCMS_RELEASE_KEY' => 'test-key']);

		expect($result['code'])->toBe(0, $result['out']);

		$calls    = releaseCalls($this->dir);
		$view     = strpos($calls, 'gh release view 3.7.0');
		$upload   = strpos($calls, 'gh release upload 3.7.0 totalcms-3.7.0.zip --clobber');
		$download = strpos($calls, 'https://github.com/totalcms/cms/releases/download/3.7.0/totalcms-3.7.0.zip');
		$register = strpos($calls, 'https://license.totalcms.co/version');

		expect($view)->not->toBeFalse()
			->and($upload)->toBeGreaterThan($view)
			->and($download)->toBeGreaterThan($upload)
			->and($register)->toBeGreaterThan($download)
			->and($calls)->toContain('X-API-Key: test-key');

		expect(file_get_contents($this->dir . '/state/posted.json'))
			->toBe(file_get_contents($this->dir . '/totalcms-3.7.0.release.json'));
	});

	it('stops when the version has no GitHub release yet', function (): void {
		$this->dir = releaseSandbox(['3.7.0']);
		releaseFiles($this->dir, '3.7.0');

		$result = runReleaseScript($this->dir, 'bin/register-release.sh 3.7.0 totalcms-3.7.0.zip', ['TOTALCMS_RELEASE_KEY' => 'test-key']);

		expect($result['code'])->toBe(1)
			->and($result['out'])->toContain('bin/gh-releases.sh 3.7.0')
			->and(releaseCalls($this->dir))->not->toContain('release upload')
			->and(releaseCalls($this->dir))->not->toContain('license.totalcms.co');
	});

	it('does not register a version whose zip cannot be downloaded', function (): void {
		$this->dir = releaseSandbox(['3.7.0']);
		releaseOnGitHub($this->dir, '3.7.0');
		releaseFiles($this->dir, '3.7.0');
		touch($this->dir . '/state/download-404');

		$result = runReleaseScript($this->dir, 'bin/register-release.sh 3.7.0 totalcms-3.7.0.zip', ['TOTALCMS_RELEASE_KEY' => 'test-key']);

		expect($result['code'])->toBe(1)
			->and(releaseCalls($this->dir))->toContain('release upload')
			->and(releaseCalls($this->dir))->not->toContain('license.totalcms.co');
	});

	it('attaches the zip but registers nothing without the release key, and says so with its own exit code', function (): void {
		$this->dir = releaseSandbox(['3.7.0']);
		releaseOnGitHub($this->dir, '3.7.0');
		releaseFiles($this->dir, '3.7.0');

		$result = runReleaseScript($this->dir, 'bin/register-release.sh 3.7.0 totalcms-3.7.0.zip', ['TOTALCMS_RELEASE_KEY' => '']);

		expect($result['code'])->toBe(3)
			->and($result['out'])->toContain('TOTALCMS_RELEASE_KEY')
			->and(releaseCalls($this->dir))->toContain('release upload')
			->and(releaseCalls($this->dir))->not->toContain('license.totalcms.co');
	});

	it('fails and shows the answer when the license server refuses the version', function (): void {
		$this->dir = releaseSandbox(['3.7.0']);
		releaseOnGitHub($this->dir, '3.7.0');
		releaseFiles($this->dir, '3.7.0');
		file_put_contents($this->dir . '/state/post-code', '422');

		$result = runReleaseScript($this->dir, 'bin/register-release.sh 3.7.0 totalcms-3.7.0.zip', ['TOTALCMS_RELEASE_KEY' => 'test-key']);

		expect($result['code'])->toBe(1)
			->and($result['out'])->toContain('422')
			->and($result['out'])->toContain('from the license server');
	});

	it('tries once more when the license server could not check the zip on GitHub', function (): void {
		$this->dir = releaseSandbox(['3.7.0']);
		releaseOnGitHub($this->dir, '3.7.0');
		releaseFiles($this->dir, '3.7.0');
		file_put_contents($this->dir . '/state/post-code', "503\n200\n");

		$result = runReleaseScript($this->dir, 'bin/register-release.sh 3.7.0 totalcms-3.7.0.zip', ['TOTALCMS_RELEASE_KEY' => 'test-key']);

		expect($result['code'])->toBe(0, $result['out'])
			->and(substr_count(releaseCalls($this->dir), 'https://license.totalcms.co/version'))->toBe(2);
	});

	it('gives up after the second 503, and does not repeat any other refusal', function (string $codes, int $requests): void {
		$this->dir = releaseSandbox(['3.7.0']);
		releaseOnGitHub($this->dir, '3.7.0');
		releaseFiles($this->dir, '3.7.0');
		file_put_contents($this->dir . '/state/post-code', $codes);

		$result = runReleaseScript($this->dir, 'bin/register-release.sh 3.7.0 totalcms-3.7.0.zip', ['TOTALCMS_RELEASE_KEY' => 'test-key']);

		expect($result['code'])->toBe(1)
			->and(substr_count(releaseCalls($this->dir), 'https://license.totalcms.co/version'))->toBe($requests);
	})->with([
		'503 twice' => ["503\n503\n503\n", 2],
		'a 422'     => ["422\n200\n", 1],
	]);

	it('refuses a zip or a request body that belongs to another version', function (string $version, string $zipVersion, string $bodyVersion): void {
		$this->dir = releaseSandbox(['3.7.0']);
		releaseOnGitHub($this->dir, '3.7.0');
		releaseFiles($this->dir, $zipVersion, $bodyVersion);

		$result = runReleaseScript($this->dir, "bin/register-release.sh {$version} totalcms-{$zipVersion}.zip", ['TOTALCMS_RELEASE_KEY' => 'test-key']);

		expect($result['code'])->toBe(1)
			->and(releaseCalls($this->dir))->not->toContain('release upload')
			->and(releaseCalls($this->dir))->not->toContain('license.totalcms.co');
	})->with([
		'the zip of another version'  => ['3.7.0', '3.6.14', '3.7.0'],
		'the body of another version' => ['3.7.0', '3.7.0', '3.6.14'],
	]);

	it('changes nothing on a dry run', function (): void {
		$this->dir = releaseSandbox(['3.7.0']);
		releaseOnGitHub($this->dir, '3.7.0');
		releaseFiles($this->dir, '3.7.0');

		$result = runReleaseScript($this->dir, 'bin/register-release.sh --dry-run 3.7.0 totalcms-3.7.0.zip', ['TOTALCMS_RELEASE_KEY' => 'test-key']);

		expect($result['code'])->toBe(0, $result['out'])
			->and(releaseCalls($this->dir))->toContain('gh release view 3.7.0')
			->and(releaseCalls($this->dir))->not->toContain('release upload')
			->and(releaseCalls($this->dir))->not->toContain('license.totalcms.co');
	});
});

describe('gh-releases.sh', function (): void {
	it('publishes a pre-release tag named on the command line as a GitHub pre-release', function (): void {
		$this->dir = releaseSandbox(['3.6.14', '3.7.0-rc.1']);

		$result = runReleaseScript($this->dir, 'bin/gh-releases.sh 3.7.0-rc.1');

		expect($result['code'])->toBe(0, $result['out']);
		$create = (string)preg_replace('/\s+/', ' ', releaseCalls($this->dir));
		expect($create)->toContain('gh release create 3.7.0-rc.1')
			->and($create)->toContain('--prerelease')
			->and($create)->toContain('--latest=false');
	});

	it('keeps an existing pre-release marked as one when it is updated', function (): void {
		$this->dir = releaseSandbox(['3.6.14', '3.7.0-beta.2']);
		releaseOnGitHub($this->dir, '3.7.0-beta.2');

		runReleaseScript($this->dir, 'bin/gh-releases.sh 3.7.0-beta.2');

		$calls = (string)preg_replace('/\s+/', ' ', releaseCalls($this->dir));
		expect($calls)->toContain('gh release edit 3.7.0-beta.2')
			->and($calls)->toContain('--prerelease')
			->and($calls)->toContain('--latest=false');
	});

	it('leaves pre-release tags out of --since unless --prereleases is given', function (): void {
		$this->dir = releaseSandbox(['3.6.13', '3.6.14', '3.7.0-rc.1']);

		$without = runReleaseScript($this->dir, 'bin/gh-releases.sh --dry-run --since 3.6.13');
		$with    = runReleaseScript($this->dir, 'bin/gh-releases.sh --dry-run --since 3.6.13 --prereleases');

		expect($without['out'])->toContain('3.6.14')->not->toContain('3.7.0-rc.1')
			->and($with['out'])->toContain('3.6.14')->toContain('3.7.0-rc.1');
	});

	it('gives "Latest" to the newest stable tag only', function (): void {
		$this->dir = releaseSandbox(['3.6.13', '3.6.14', '3.7.0-rc.1']);

		$all   = runReleaseScript($this->dir, 'bin/gh-releases.sh --dry-run --since 3.6.13 --prereleases')['out'];
		$older = runReleaseScript($this->dir, 'bin/gh-releases.sh --dry-run 3.6.13')['out'];

		expect($all)->toMatch('/3\.6\.13\s+--latest=false/')
			->and($all)->toMatch('/3\.6\.14\s+--latest\s/')
			->and($all)->toMatch('/3\.7\.0-rc\.1\s+--latest=false --prerelease/')
			->and($older)->toMatch('/3\.6\.13\s+--latest=false/');
	});
});

describe('backfill-release-zips.sh', function (): void {
	beforeEach(function (): void {
		// 3.6.13 has a release page with no file, 3.6.14 already has its zip,
		// 3.7.0-rc.1 is tagged with no release page, and 3.5.9 was never tagged.
		$this->dir = releaseSandbox(['3.6.13', '3.6.14', '3.7.0-rc.1']);
		releaseOnGitHub($this->dir, '3.6.13');
		releaseOnGitHub($this->dir, '3.6.14', 'totalcms-3.6.14.zip');
		file_put_contents($this->dir . '/state/bucket.txt', implode("\n", [
			'2026-01-01 10:00:00   20000001 totalcms-3.5.9.zip',
			'2026-01-02 10:00:00   20000002 totalcms-3.6.13.zip',
			'2026-01-03 10:00:00   20000003 totalcms-3.6.14.zip',
			'2026-01-04 10:00:00   20000004 totalcms-3.7.0-rc.1.zip',
			'2026-01-05 10:00:00        512 notes.txt',
		]) . "\n");
	});

	it('says what it would do on a dry run, and does none of it', function (): void {
		$result = runReleaseScript($this->dir, 'bin/backfill-release-zips.sh --dry-run');

		expect($result['code'])->toBe(0, $result['out'])
			->and($result['out'])->toMatch('/UPLOAD\s+3\.6\.13/')
			->and($result['out'])->toMatch('/HAS ZIP\s+3\.6\.14/')
			->and($result['out'])->toMatch('/CREATE\s+3\.7\.0-rc\.1\s.*pre-release/')
			->and($result['out'])->toMatch('/NO TAG\s+3\.5\.9/');

		expect(releaseCalls($this->dir))->not->toContain('release create')
			->and(releaseCalls($this->dir))->not->toContain('release upload')
			->and(releaseCalls($this->dir))->not->toContain('s3 cp');
	});

	it('puts each missing zip on its release, creating the release page when there is none', function (): void {
		$result = runReleaseScript($this->dir, 'bin/backfill-release-zips.sh');

		expect($result['code'])->toBe(0, $result['out']);

		$calls = (string)preg_replace('/\s+/', ' ', releaseCalls($this->dir));
		expect($calls)->toContain('gh release upload 3.6.13')
			->and($calls)->toContain('gh release create 3.7.0-rc.1')
			->and($calls)->toContain('gh release upload 3.7.0-rc.1')
			->and($calls)->not->toContain('gh release create 3.6.13')
			->and($calls)->not->toContain('gh release upload 3.6.14')
			->and($calls)->not->toContain('3.5.9 --');

		expect((string)file_get_contents($this->dir . '/state/releases/3.6.13'))->toContain('totalcms-3.6.13.zip')
			->and((string)file_get_contents($this->dir . '/state/releases/3.7.0-rc.1'))->toContain('totalcms-3.7.0-rc.1.zip')
			->and($result['out'])->toMatch('/no tag.*3\.5\.9/is');
	});

	it('creates a release page as a pre-release for a pre-release tag, and never moves "Latest"', function (): void {
		runReleaseScript($this->dir, 'bin/backfill-release-zips.sh');

		$calls = releaseCalls($this->dir);
		preg_match('/^gh release create 3\.7\.0-rc\.1.*$/m', $calls, $create);

		expect($create[0] ?? '')->toContain('--prerelease')
			->toContain('--latest=false')
			->toContain('--verify-tag');
	});

	it('works on the named versions only when some are given', function (): void {
		$result = runReleaseScript($this->dir, 'bin/backfill-release-zips.sh 3.6.13');

		expect($result['code'])->toBe(0, $result['out'])
			->and(releaseCalls($this->dir))->toContain('gh release upload 3.6.13')
			->and(releaseCalls($this->dir))->not->toContain('3.7.0-rc.1');
	});

	it('fails, and goes on to the next version, when a zip does not show up on GitHub', function (): void {
		touch($this->dir . '/state/download-404');

		$result = runReleaseScript($this->dir, 'bin/backfill-release-zips.sh');

		expect($result['code'])->toBe(1)
			->and($result['out'])->toMatch('/FAILED\s+3\.6\.13/')
			->and($result['out'])->toMatch('/FAILED\s+3\.7\.0-rc\.1/');
	});
});
