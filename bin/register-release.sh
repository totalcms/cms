#!/usr/bin/env bash
#
# Attach a version's zip to its GitHub release, then register the version with
# the license API.
#
#   bin/register-release.sh 3.7.0 totalcms-3.7.0.zip
#   bin/register-release.sh --dry-run 3.7.0 totalcms-3.7.0.zip
#
# bin/prepare-release.sh calls this last, after the tag is pushed and
# bin/gh-releases.sh has published the release. Run it by hand to finish a
# release whose last step was declined or failed: the zip and the request body
# (totalcms-<version>.release.json, written by prepare-release.sh beside the
# zip) are kept until the version is registered.
#
# The order is the point. A registered version is an update that every site is
# offered, and sites download it from the GitHub release. So:
#
#   1. the GitHub release must exist (it cannot before the tag is pushed),
#   2. the zip is attached to it,
#   3. its public address must answer 200,
#   4. and only then is the version registered.
#
# Exit codes: 0 registered, 1 failed, 2 wrong arguments, 3 the zip is attached
# but TOTALCMS_RELEASE_KEY is not set, so nothing was registered.
#
# Safe to re-run: the upload replaces the file, and the license API updates a
# version it already has.

set -euo pipefail

REPO="totalcms/cms"
VERSION_URL="${TOTALCMS_VERSION_URL:-https://license.totalcms.co/version}"
# Seconds between looks at the zip's address. GitHub can need a moment after
# an upload before the file answers.
ZIP_WAIT="${RELEASE_ZIP_WAIT:-3}"
ZIP_TRIES=5

DRY_RUN=0
BODY=""
ARGS=()

while [ $# -gt 0 ]; do
	case "$1" in
		--dry-run) DRY_RUN=1; shift ;;
		--body)    BODY="${2:-}"; shift 2 ;;
		-h|--help)
			sed -n '2,27p' "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//'
			exit 0
			;;
		-*) echo "unknown option: $1" >&2; exit 2 ;;
		*)  ARGS+=("$1"); shift ;;
	esac
done

if [ ${#ARGS[@]} -ne 2 ]; then
	echo "usage: $(basename "$0") [--dry-run] [--body <file>] <version> <zip>" >&2
	exit 2
fi

VERSION="${ARGS[0]}"
ZIP="${ARGS[1]}"
ZIP_NAME="totalcms-${VERSION}.zip"
ZIP_URL="https://github.com/${REPO}/releases/download/${VERSION}/${ZIP_NAME}"
[ -n "$BODY" ] || BODY="${ZIP%.zip}.release.json"

fail() {
	echo "ERROR: $1" >&2
	exit 1
}

[ -f "$ZIP" ] || fail "zip not found: $ZIP"

# The file's name is its address on GitHub, and sites ask for exactly this one.
[ "$(basename "$ZIP")" = "$ZIP_NAME" ] \
	|| fail "the zip for $VERSION must be named $ZIP_NAME (got $(basename "$ZIP"))"

[ -f "$BODY" ] || fail "request body not found: $BODY (prepare-release.sh writes it beside the zip)"

BODY_VERSION=$(php -r '$body = json_decode((string)file_get_contents($argv[1]), true); echo is_array($body) ? ($body["versionNumber"] ?? "") : "";' "$BODY")
[ "$BODY_VERSION" = "$VERSION" ] \
	|| fail "$BODY is for version '${BODY_VERSION}', not $VERSION"

command -v gh >/dev/null 2>&1 || fail "gh CLI not found"
gh auth status >/dev/null 2>&1 || fail "gh is not authenticated. Run: gh auth login"

if ! gh release view "$VERSION" --repo "$REPO" >/dev/null 2>&1; then
	echo "ERROR: $REPO has no GitHub release for $VERSION." >&2
	echo "Publish it first (the tag must be pushed): bin/gh-releases.sh $VERSION" >&2
	exit 1
fi

if [ "$DRY_RUN" -eq 1 ]; then
	echo "dry run — nothing was changed. This would:"
	echo "  1. upload $ZIP to the $VERSION release on $REPO (replacing a file of the same name)"
	echo "  2. wait for $ZIP_URL to answer 200"
	if [ -n "${TOTALCMS_RELEASE_KEY:-}" ]; then
		echo "  3. send $BODY to $VERSION_URL"
	else
		echo "  3. register nothing: TOTALCMS_RELEASE_KEY is not set"
	fi
	exit 0
fi

echo "Uploading $ZIP_NAME to the $VERSION release on $REPO..."
gh release upload "$VERSION" "$ZIP" --clobber --repo "$REPO" \
	|| fail "could not upload the zip to the GitHub release"

echo "Checking $ZIP_URL..."
try=1
until curl -fsIL -o /dev/null "$ZIP_URL"; do
	if [ "$try" -ge "$ZIP_TRIES" ]; then
		fail "the zip does not answer 200 at its public address. Version not registered."
	fi
	try=$((try + 1))
	sleep "$ZIP_WAIT"
done
echo "The zip is public."

if [ -z "${TOTALCMS_RELEASE_KEY:-}" ]; then
	echo "TOTALCMS_RELEASE_KEY is not set: the zip is attached, the version is NOT registered." >&2
	echo "Set it and run this again: bin/register-release.sh $VERSION $ZIP" >&2
	exit 3
fi

echo "Registering $VERSION with the license API..."
register() {
	RESPONSE=$(curl -s -w "\n%{http_code}" -X POST "$VERSION_URL" \
		-H "X-API-Key: ${TOTALCMS_RELEASE_KEY}" \
		-H "Content-Type: application/json" \
		-A "TotalCMS-Release/1.0" \
		--data-binary "@${BODY}" || true)
	HTTP_CODE=$(printf '%s\n' "$RESPONSE" | tail -1)
}

register
# 503 is the license server saying it could not reach GitHub to look for the
# zip. Nothing was written, so one more try is safe; any other refusal stands.
if [ "$HTTP_CODE" = "503" ]; then
	echo "The license API answered 503. Trying once more..."
	sleep "$ZIP_WAIT"
	register
fi

if [ "$HTTP_CODE" != "200" ]; then
	echo "ERROR: the license API did not register $VERSION (HTTP ${HTTP_CODE})." >&2
	echo "Response: $(printf '%s\n' "$RESPONSE" | sed '$d')" >&2
	exit 1
fi

echo "Version $VERSION registered with the license API."
