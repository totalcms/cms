#!/usr/bin/env bash
#
# Create or update GitHub releases from CHANGELOG.md.
#
#   bin/gh-releases.sh --dry-run --since 3.1.0   # show what would happen
#   bin/gh-releases.sh --since 3.1.0             # backfill every tagged release
#   bin/gh-releases.sh 3.5.2                     # one release
#   bin/gh-releases.sh 3.7.0-rc.1                # one pre-release
#   bin/gh-releases.sh --since 3.1.0 --prereleases
#
# Notes come from bin/changelog-notes.sh, so a release page says exactly what
# CHANGELOG.md says and there is no second copy to drift.
#
# A pre-release tag (beta/rc/alpha) named on the command line gets a GitHub
# pre-release: its zip is attached there (bin/register-release.sh), and that
# is where sites on the pre-release channel download it. --since leaves
# pre-release tags out unless --prereleases is given, so a backfill of the
# stable line does not sweep them in.
#
# "Latest" goes to the newest stable tag of the repository and to nothing
# else: never to a pre-release, and not to an older version that is published
# or corrected after a newer one.
#
# Safe to re-run. An existing release is updated in place rather than
# duplicated, so fixing a typo in CHANGELOG.md and re-running is the intended
# way to correct published notes.

set -euo pipefail

repo_root=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
cd "$repo_root"

DRY_RUN=0
SINCE=""
PRERELEASES=0
VERSIONS=()

while [ $# -gt 0 ]; do
	case "$1" in
		--dry-run) DRY_RUN=1; shift ;;
		--since)   SINCE="${2:-}"; shift 2 ;;
		--prereleases) PRERELEASES=1; shift ;;
		-h|--help)
			sed -n '2,26p' "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//'
			exit 0
			;;
		-*) echo "unknown option: $1" >&2; exit 2 ;;
		*)  VERSIONS+=("$1"); shift ;;
	esac
done

if ! command -v gh >/dev/null 2>&1; then
	echo "gh CLI not found. Install it or create the releases by hand." >&2
	exit 1
fi

if ! gh auth status >/dev/null 2>&1; then
	echo "gh is not authenticated. Run: gh auth login" >&2
	exit 1
fi

is_prerelease() {
	[[ "$1" =~ beta|rc|alpha ]]
}

# Build the version list. --since walks the tags; otherwise use what was named.
if [ -n "$SINCE" ]; then
	while IFS= read -r tag; do
		if [ "$PRERELEASES" -eq 0 ] && is_prerelease "$tag"; then
			continue
		fi
		VERSIONS+=("$tag")
	done < <(git tag --sort=v:refname | awk -v since="$SINCE" '$0 >= since')
fi

if [ ${#VERSIONS[@]} -eq 0 ]; then
	echo "nothing to do: pass a version or --since <version>" >&2
	exit 2
fi

# The newest stable tag is the one GitHub should point at as "Latest". Without
# this a backfill leaves whichever release was created last wearing the badge,
# and so does publishing a pre-release or correcting the notes of an old one.
newest=$(git tag --sort=v:refname | grep -vE 'beta|rc|alpha' | tail -1 || true)

created=0
updated=0
skipped=0

for version in "${VERSIONS[@]}"; do
	if ! git rev-parse "$version" >/dev/null 2>&1; then
		echo "  SKIP  ${version} — no such tag"
		skipped=$((skipped + 1))
		continue
	fi

	if ! notes=$(bin/changelog-notes.sh "$version" 2>/dev/null); then
		echo "  SKIP  ${version} — no CHANGELOG section"
		skipped=$((skipped + 1))
		continue
	fi

	latest_flag="--latest=false"
	[ "$version" = "$newest" ] && latest_flag="--latest"

	# Set on every run, so a release that was created by hand keeps the right
	# kind too.
	prerelease_flag="--prerelease=false"
	prerelease_note=""
	if is_prerelease "$version"; then
		prerelease_flag="--prerelease"
		prerelease_note=" --prerelease"
	fi

	if gh release view "$version" >/dev/null 2>&1; then
		action="UPDATE"
		verb="edit"
	else
		action="CREATE"
		verb="create"
	fi

	if [ "$DRY_RUN" -eq 1 ]; then
		printf '  %-6s %-8s %s%s  (%s lines of notes)\n' \
			"$action" "$version" "$latest_flag" "$prerelease_note" "$(printf '%s\n' "$notes" | wc -l | tr -d ' ')"
		continue
	fi

	notes_file=$(mktemp)
	printf '%s\n' "$notes" > "$notes_file"

	if [ "$verb" = "create" ]; then
		gh release create "$version" \
			--title "$version" \
			--notes-file "$notes_file" \
			--verify-tag \
			$prerelease_flag \
			$latest_flag >/dev/null
		created=$((created + 1))
	else
		gh release edit "$version" \
			--title "$version" \
			--notes-file "$notes_file" \
			$prerelease_flag \
			$latest_flag >/dev/null
		updated=$((updated + 1))
	fi

	rm -f "$notes_file"
	echo "  ${action}  ${version}"
done

if [ "$DRY_RUN" -eq 1 ]; then
	echo
	echo "dry run — nothing was published. Drop --dry-run to apply."
else
	echo
	echo "created: ${created}  updated: ${updated}  skipped: ${skipped}"
fi
