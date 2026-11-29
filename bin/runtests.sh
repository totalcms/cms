#!/bin/bash

# TotalCMS test runner
#
# Full battery before committing, or a tight filtered loop while working.
# The quick gates run first and stop at the first failure. The slower checks
# that don't touch the PHP suite (dependencies, PHPMD, docs, JS) then run in
# the background while the PHP tests run, and report when those finish.
#
# Output is quiet by default: one line per step with its result. A step's full
# output is shown only when it fails — which is the only time you want it.
# Use -v to see everything.

set -uo pipefail

# Run from the repo root no matter where the script was invoked from.
cd "$(dirname "$0")/.." || exit 1

# Colors (same convention as bin/prepare-release.sh)
RED='\033[0;31m'
GREEN='\033[0;32m'
YELLOW='\033[1;33m'
BLUE='\033[0;34m'
NC='\033[0m'

print_info()    { echo -e "${BLUE}[INFO]${NC} $1"; }
print_success() { echo -e "${GREEN}[SUCCESS]${NC} $1"; }
print_warning() { echo -e "${YELLOW}[WARNING]${NC} $1"; }
print_error()   { echo -e "${RED}[ERROR]${NC} $1"; }

# Strip ANSI colour codes so a captured summary line prints cleanly.
strip_ansi() { LC_ALL=C sed $'s/\033\\[[0-9;]*m//g'; }

# How to run a command under a pseudo-terminal.
#
# Pest renders a compact live progress display when it detects a terminal, and
# falls back to dumping one dot per test when its output is a pipe. Since the
# PHP suite takes ~40s we want the live display AND a copy of the output to
# pull the summary line from, so it runs under `script`, which gives the child
# a PTY while teeing everything to a file. `script` also propagates the child's
# exit status on both BSD and util-linux.
PTY_STYLE=""
if command -v script >/dev/null 2>&1; then
	if script -q /dev/null true >/dev/null 2>&1; then
		PTY_STYLE="bsd"        # script -q FILE cmd args...
	elif script -q -e -c true /dev/null >/dev/null 2>&1; then
		PTY_STYLE="linux"      # script -q -e -c "cmd" FILE
	fi
fi
usage() {
	cat <<'USAGE'
Usage: bin/runtests.sh [FILTER] [--lint] [--serial] [-v]

  bin/runtests.sh                          Full battery (~45s): every check CI runs
                                             dependencies, composer validate, bundle:check,
                                             stan, md, docs:validate, JS lint,
                                             JS tests (coverage gate), PHP tests, snapshots
  bin/runtests.sh Barcode                  Only PHP tests matching "Barcode"
  bin/runtests.sh tests/Feature/Foo.php    Only that file or directory
  bin/runtests.sh --lint                   Also run phplint (~36s, off by default)
  bin/runtests.sh --serial                 Run the PHP suite serially, exactly as CI
                                             does (~140s instead of ~40s parallel)
  bin/runtests.sh -v                       Stream full output instead of summaries

A FILTER runs ONLY the matching PHP tests — the static checks and JS tests are
skipped to keep the edit-run loop fast. Run with no arguments before committing.

FILTER is passed to Pest as a path when it names an existing file or directory,
and as --filter otherwise.
USAGE
}

RUN_LINT=false
SERIAL=false
VERBOSE=false
FILTER=""

while [ $# -gt 0 ]; do
	case "$1" in
		--lint)        RUN_LINT=true ;;
		--serial)      SERIAL=true ;;
		-v|--verbose)  VERBOSE=true ;;
		-h|--help)     usage; exit 0 ;;
		-*)            print_error "Unknown option: $1"; echo; usage; exit 1 ;;
		*)
			if [ -n "$FILTER" ]; then
				print_error "Only one filter may be given (got '$FILTER' and '$1')"
				exit 1
			fi
			FILTER="$1"
			;;
	esac
	shift
done

# ─── Run on the PHP version CI runs ──────────────────────────────────────────
# The workflow pins one PHP; a newer local PHP passes tests CI fails, and the
# other way round. When Homebrew has that exact minor, put it first on PATH so
# every `php` and `composer` below uses it. Without it, a filtered run warns
# and the full battery refuses — the point of the full battery is CI parity.
CI_PHP=$(grep -m1 'php-version:' .github/workflows/build.yml | sed 's/.*php-version: *//; s/["'"'"' ]//g')
LOCAL_PHP=$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;' 2>/dev/null)
if [ -n "$CI_PHP" ] && [ "$LOCAL_PHP" != "$CI_PHP" ]; then
	for dir in "/opt/homebrew/opt/php@$CI_PHP/bin" "/usr/local/opt/php@$CI_PHP/bin"; do
		if [ -x "$dir/php" ]; then
			export PATH="$dir:$PATH"
			print_info "Using PHP $CI_PHP from $dir to match CI (your default php is $LOCAL_PHP)"
			LOCAL_PHP="$CI_PHP"
			break
		fi
	done
	if [ "$LOCAL_PHP" != "$CI_PHP" ]; then
		if [ -n "$FILTER" ]; then
			print_warning "CI runs PHP $CI_PHP; this run uses $LOCAL_PHP (brew install php@$CI_PHP for parity)"
		else
			print_error "CI runs PHP $CI_PHP but only $LOCAL_PHP is available — brew install php@$CI_PHP, then rerun"
			exit 1
		fi
	fi
fi

START=$(date +%s)
STEP_OUT=""          # captured output of the most recent step
REQUIRE_SUMMARY=""  # when set, a step producing no summary line fails with this message

BG_PID=""           # the background checks, while they run
BG_OUT=""           # their report

cleanup() {
	[ -n "$STEP_OUT" ] && rm -f "$STEP_OUT"
	[ -n "$BG_PID" ] && kill "$BG_PID" 2>/dev/null
	[ -n "$BG_OUT" ] && rm -f "$BG_OUT"
}
trap cleanup EXIT

elapsed() { echo "$(( $(date +%s) - START ))s"; }

# run_step <label> <summary-regex> <command...>
#
# Captures the step's output. On success prints one line: a tick, the elapsed
# time, and the line matching <summary-regex> (pass '' for no summary). On
# failure prints the entire captured output and stops the run.
run_step() {
	local label="$1" pattern="$2"
	shift 2
	local start status secs summary

	start=$(date +%s)

	if [ "$VERBOSE" = true ]; then
		echo
		print_info "$label..."
		"$@"
		status=$?
		secs=$(( $(date +%s) - start ))
	else
		[ -n "$STEP_OUT" ] && rm -f "$STEP_OUT"
		STEP_OUT=$(mktemp)
		"$@" > "$STEP_OUT" 2>&1
		status=$?
		secs=$(( $(date +%s) - start ))
	fi

	if [ "$status" -ne 0 ]; then
		printf "  ${RED}✗${NC} %-18s %5s\n" "$label" "${secs}s"
		if [ "$VERBOSE" != true ]; then
			echo
			# Drop Composer's own framing (the echoed command line and the
			# "Script ... returned with error code" trailer) and keep every line
			# the underlying tool produced. Composer's --quiet would have
			# swallowed the tool output too, which is the part that matters.
			grep -avE '^> |^Script .* returned with error code' "$STEP_OUT"
		fi
		echo
		FAILED_LABEL="$label"
		print_error "$label FAILED"
		exit 1
	fi

	if [ "$VERBOSE" = true ]; then
		print_success "$label passed (${secs}s)"
		return 0
	fi

	summary=""
	if [ -n "$pattern" ]; then
		# Strip colour first: with --colors=always the escape codes sit before
		# the text, so an anchored pattern like '^ *Tests:' would never match.
		summary=$(strip_ansi < "$STEP_OUT" | grep -aE "$pattern" | tail -1 | sed 's/^ *//; s/ *$//; s/  */ /g')
	fi
	# A step that was supposed to report a summary but produced none did not
	# really do any work — a filter matching nothing still exits 0.
	if [ -n "$REQUIRE_SUMMARY" ] && [ -z "$summary" ]; then
		printf "  ${RED}✗${NC} %-18s %5s\n" "$label" "${secs}s"
		echo
		print_error "$REQUIRE_SUMMARY"
		exit 1
	fi

	printf "  ${GREEN}✓${NC} %-18s %5s  %s\n" "$label" "${secs}s" "$summary"
}

# run_step_live <label> <summary-regex> <command...>
#
# Same contract as run_step, but streams the command's output as it runs
# instead of hiding it until the end. Used for the PHP suite, which takes ~40s
# — watching it progress beats staring at a blank terminal. Output is still
# captured (through tee) so the summary line can be extracted, and there is no
# re-dump on failure because you already watched it happen.
run_step_live() {
	local label="$1" pattern="$2"
	shift 2
	local start status secs summary

	[ -n "$STEP_OUT" ] && rm -f "$STEP_OUT"
	STEP_OUT=$(mktemp)
	start=$(date +%s)

	echo
	case "$PTY_STYLE" in
		bsd)
			script -q "$STEP_OUT" "$@"
			status=$?
			;;
		linux)
			script -q -e -c "$(printf '%q ' "$@")" "$STEP_OUT"
			status=$?
			;;
		*)
			# No `script` available: stream through tee and accept Pest's
			# dot-per-test fallback rendering.
			"$@" 2>&1 | tee "$STEP_OUT"
			status=${PIPESTATUS[0]}
			;;
	esac
	secs=$(( $(date +%s) - start ))
	echo

	summary=$(strip_ansi < "$STEP_OUT" | grep -aE "$pattern" | tail -1 | sed 's/^ *//; s/ *$//; s/  */ /g')

	if [ "$status" -ne 0 ]; then
		printf "  ${RED}✗${NC} %-18s %5s\n" "$label" "${secs}s"
		echo
		print_error "$label FAILED"
		exit 1
	fi

	if [ -n "$REQUIRE_SUMMARY" ] && [ -z "$summary" ]; then
		printf "  ${RED}✗${NC} %-18s %5s\n" "$label" "${secs}s"
		echo
		print_error "$REQUIRE_SUMMARY"
		exit 1
	fi

	printf "  ${GREEN}✓${NC} %-18s %5s  %s\n" "$label" "${secs}s" "$summary"
}
# ─── Dependencies as CI resolves them ────────────────────────────────────────
# composer.lock is gitignored, so CI's `composer install` resolves the newest
# versions composer.json allows on every run, while vendor/ here keeps whatever
# was installed last. A newer PHPStan once failed CI on code that was clean
# locally. `composer update --dry-run` lists exactly what CI would install
# differently; any difference fails the step with the packages named.
deps_check() {
	local out status changes
	out=$(composer update --dry-run --no-interaction --no-ansi 2>&1)
	status=$?
	if [ "$status" -ne 0 ]; then
		echo "Could not resolve dependencies (offline?) — skipped the CI comparison"
		return 0
	fi

	# Only the lock-file section: the package section after it repeats the same
	# changes as they would be applied to vendor/.
	changes=$(echo "$out" | sed -n '/^Lock file operations/,/^Installing dependencies/p' | grep -E '^ *- ')
	if [ -n "$changes" ]; then
		echo "CI installs newer packages than vendor/ has:"
		echo "$changes"
		echo
		echo "Run \`composer update\`, then rerun the tests."
		return 1
	fi

	echo "vendor/ matches what CI installs"
}

# ─── Filtered run: PHP tests only ────────────────────────────────────────────
if [ -n "$FILTER" ]; then
	# Pest prints no "Tests:" summary when a filter matches nothing — and still
	# exits 0. Without this, a typo'd filter reports a green run that tested
	# nothing at all.
	[ "$VERBOSE" != true ] && REQUIRE_SUMMARY="Filter '$FILTER' matched no tests"

	if [ -e "$FILTER" ]; then
		echo "Running PHP tests in $FILTER"
		run_step_live "PHP tests" '^ *Tests:' composer run test:parallel -- "$FILTER" --colors=always
	else
		echo "Running PHP tests matching \"$FILTER\""
		run_step_live "PHP tests" '^ *Tests:' composer run test:parallel -- --filter="$FILTER" --colors=always
	fi

	echo
	print_success "Filtered run finished in $(elapsed)"
	print_warning "Static checks and JS tests skipped — run with no filter before committing."
	exit 0
fi

# ─── Full battery ────────────────────────────────────────────────────────────
# Quick gates first: a broken checkout fails in seconds, not after the suite.
run_step "PHP version"      'PHP [0-9]'     php -r 'echo "PHP ", PHP_VERSION, " (CI pins ", getenv("CI_PHP") ?: "'"$CI_PHP"'", ")\n";'
run_step "Composer validate" 'valid'        composer validate --no-ansi
run_step "Bundle integrity" 'Bundle check'  composer run bundle:check
run_step "Static analysis"  '\[OK\]|error'  composer run stan

# tests/worker-paths.php uses the RAM disk whenever it is mounted.
if [ "$(uname)" = "Darwin" ] && [ "$SERIAL" != true ]; then
	if [ -d /Volumes/tcms-tests ]; then
		print_info "Test sandboxes are on the RAM disk (composer run test:ramdisk:eject to stop)."
	else
		print_info "composer run test:ramdisk puts the test sandboxes on a RAM disk: about 15s faster."
	fi
fi

# The checks below share nothing with the PHP suite, which keeps only about
# 5 of 12 cores busy, so they run beside it. Each still stops its own group at
# the first failure; the group's report prints when the suite has finished.
background_checks() {
	trap '[ -n "$STEP_OUT" ] && rm -f "$STEP_OUT"' EXIT
	STEP_OUT=""
	run_step "Dependencies"     '.'             deps_check
	run_step "Mess detection"   'violations|mess' composer run md
	run_step "Docs validation"  '^OK:|^ *OK:'   composer run docs:validate
	# Its own process: it parses all of src/ and keeps about 1.2 GB.
	run_step "Architecture"     '^ *Tests:'     composer run test:arch
	if [ "$RUN_LINT" = true ]; then
		run_step "PHP lint" 'Time:|files|OK'    composer run lint
	fi
	# Oxlint prints nothing when clean and one line per finding otherwise.
	run_step "JS lint"   '.'                   composer run lint:js
	# CI runs the JS suite with its coverage gate, so a drop below the
	# thresholds in the Vitest config fails here too.
	run_step "JS tests"  '^ *Tests '            node_modules/.bin/vp run test:js:coverage
}

if [ "$VERBOSE" = true ]; then
	background_checks
else
	BG_OUT=$(mktemp)
	background_checks > "$BG_OUT" 2>&1 &
	BG_PID=$!
	# Low priority, inherited by every command the group starts: the PHP suite
	# is the long pole, so it gets the CPU first.
	renice -n 10 -p "$BG_PID" >/dev/null 2>&1 || true
fi

# CI runs the suite serially (`composer test`). Parallel is the default here
# for speed; --serial matches CI exactly — a few failures have only ever
# shown up in the single-process run.
if [ "$SERIAL" = true ]; then
	run_step_live "PHP tests" '^ *Tests:'   composer run test -- --colors=always
else
	run_step_live "PHP tests" '^ *Tests:'   composer run test:parallel -- --colors=always
fi

if [ -n "$BG_PID" ]; then
	wait "$BG_PID"
	bg_status=$?
	BG_PID=""
	cat "$BG_OUT"
	if [ "$bg_status" -ne 0 ]; then
		exit 1
	fi
fi

# A golden test whose snapshot is not in git proves nothing (bin/check-snapshots.php).
run_step "Golden snapshots" '.'             composer run snapshots:check

echo
print_success "All checks passed in $(elapsed)"
