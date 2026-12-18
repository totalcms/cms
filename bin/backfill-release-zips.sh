#!/usr/bin/env bash
#
# Put the release zips in the S3 archive onto their GitHub releases.
#
#   bin/backfill-release-zips.sh --dry-run         # what would happen, nothing changed
#   bin/backfill-release-zips.sh 3.6.14            # one version, to try it
#   bin/backfill-release-zips.sh                   # every zip in the bucket
#
# Release zips moved from s3://totalcms-archive to GitHub release files, which
# bin/register-release.sh attaches for every new release. This does the same
# for the versions released before that, so the license server can send their
# downloads to GitHub too.
#
# For each totalcms-<version>.zip in the bucket:
#
#   HAS ZIP   the release already has the file: nothing to do
#   UPLOAD    the release has no file: download the zip and attach it
#   CREATE    there is no release page: create one (notes from CHANGELOG.md, a
#             pre-release for a beta/rc/alpha tag), then attach the zip
#   NO TAG    the version was never tagged: skipped and listed at the end
#
# A release page created here never takes "Latest", and the tag must already
# be on GitHub (--verify-tag): this never creates a tag.
#
# Safe to re-run: a version that has its zip is left alone, so a run that
# stopped half way is finished by running it again.

set -euo pipefail

repo_root=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
cd "$repo_root"

REPO="totalcms/cms"
BUCKET="s3://totalcms-archive/releases"
# Seconds between looks at a zip's address. GitHub can need a moment after an
# upload before the file answers.
ZIP_WAIT="${RELEASE_ZIP_WAIT:-3}"
ZIP_TRIES=5

DRY_RUN=0
ONLY=()

while [ $# -gt 0 ]; do
	case "$1" in
		--dry-run) DRY_RUN=1; shift ;;
		-h|--help)
			sed -n '2,26p' "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//'
			exit 0
			;;
		-*) echo "unknown option: $1" >&2; exit 2 ;;
		*)  ONLY+=("$1"); shift ;;
	esac
done

for tool in gh aws; do
	if ! command -v "$tool" >/dev/null 2>&1; then
		echo "$tool CLI not found." >&2
		exit 1
	fi
done

if ! gh auth status >/dev/null 2>&1; then
	echo "gh is not authenticated. Run: gh auth login" >&2
	exit 1
fi

is_prerelease() {
	[[ "$1" =~ beta|rc|alpha ]]
}

# Every totalcms-<version>.zip in the bucket, oldest version first.
if ! listing=$(aws s3 ls "${BUCKET}/"); then
	echo "Could not list ${BUCKET}/" >&2
	exit 1
fi

IN_BUCKET=()
while IFS= read -r version; do
	[ -n "$version" ] && IN_BUCKET+=("$version")
done < <(printf '%s\n' "$listing" \
	| awk '{ print $NF }' \
	| sed -n 's/^totalcms-\(.*\)\.zip$/\1/p' \
	| sort -V)

if [ ${#IN_BUCKET[@]} -eq 0 ]; then
	echo "No totalcms-<version>.zip found in ${BUCKET}/" >&2
	exit 1
fi

in_bucket() {
	local wanted=$1 version
	for version in "${IN_BUCKET[@]}"; do
		[ "$version" = "$wanted" ] && return 0
	done
	return 1
}

VERSIONS=()
if [ ${#ONLY[@]} -gt 0 ]; then
	VERSIONS=("${ONLY[@]}")
else
	VERSIONS=("${IN_BUCKET[@]}")
fi

work_dir=$(mktemp -d)
trap 'rm -rf "$work_dir"' EXIT

uploaded=0
present=0
created=0
no_tag=()
failed=()

report() {
	printf '  %-8s %-14s %s\n' "$1" "$2" "${3:-}"
}

# Create the release page, attach the zip and check its address. Returns 1,
# with the reason in $why, at the first step that fails.
backfill() {
	local version=$1 needs_release=$2
	local zip="${work_dir}/totalcms-${version}.zip"
	local url="https://github.com/${REPO}/releases/download/${version}/totalcms-${version}.zip"

	if [ "$needs_release" -eq 1 ]; then
		local notes_file="${work_dir}/notes-${version}.md"
		bin/changelog-notes.sh "$version" > "$notes_file" 2>/dev/null || : > "$notes_file"

		local prerelease_flag="--prerelease=false"
		is_prerelease "$version" && prerelease_flag="--prerelease"

		if ! gh release create "$version" --repo "$REPO" \
			--title "$version" \
			--notes-file "$notes_file" \
			--verify-tag \
			"$prerelease_flag" \
			--latest=false >/dev/null; then
			why="could not create the release page (is the tag on GitHub?)"
			return 1
		fi
		created=$((created + 1))
	fi

	if ! aws s3 cp "${BUCKET}/totalcms-${version}.zip" "$zip" --only-show-errors; then
		why="could not download the zip from the bucket"
		return 1
	fi

	if ! gh release upload "$version" "$zip" --repo "$REPO" >/dev/null; then
		why="could not upload the zip to the release"
		rm -f "$zip"
		return 1
	fi
	rm -f "$zip"

	local try=1
	until curl -fsIL -o /dev/null "$url"; do
		if [ "$try" -ge "$ZIP_TRIES" ]; then
			why="uploaded, but $url does not answer 200"
			return 1
		fi
		try=$((try + 1))
		sleep "$ZIP_WAIT"
	done

	return 0
}

for version in "${VERSIONS[@]}"; do
	if ! in_bucket "$version"; then
		report "FAILED" "$version" "no totalcms-${version}.zip in the bucket"
		failed+=("$version")
		continue
	fi

	if ! git rev-parse -q --verify "refs/tags/${version}" >/dev/null 2>&1; then
		report "NO TAG" "$version" "skipped"
		no_tag+=("$version")
		continue
	fi

	needs_release=0
	if assets=$(gh release view "$version" --repo "$REPO" --json assets --jq '.assets[].name' 2>/dev/null); then
		if printf '%s\n' "$assets" | grep -qx "totalcms-${version}.zip"; then
			report "HAS ZIP" "$version"
			present=$((present + 1))
			continue
		fi
		action="UPLOAD"
		detail=""
	else
		needs_release=1
		action="CREATE"
		detail="new release page"
		is_prerelease "$version" && detail="new release page, as a pre-release"
		bin/changelog-notes.sh "$version" >/dev/null 2>&1 || detail="${detail}, no CHANGELOG section: empty notes"
	fi

	if [ "$DRY_RUN" -eq 1 ]; then
		report "$action" "$version" "$detail"
		continue
	fi

	why=""
	if backfill "$version" "$needs_release"; then
		report "$action" "$version" "$detail"
		uploaded=$((uploaded + 1))
	else
		report "FAILED" "$version" "$why"
		failed+=("$version")
	fi
done

echo
if [ "$DRY_RUN" -eq 1 ]; then
	echo "dry run — nothing was changed. Drop --dry-run to apply."
else
	echo "zips uploaded: ${uploaded}  release pages created: ${created}  already had their zip: ${present}"
fi

if [ ${#no_tag[@]} -gt 0 ]; then
	echo "No tag, skipped (${#no_tag[@]}): ${no_tag[*]}"
fi

if [ ${#failed[@]} -gt 0 ]; then
	echo "Failed (${#failed[@]}): ${failed[*]}"
	exit 1
fi
