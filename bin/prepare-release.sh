#!/bin/bash

# TotalCMS Release Preparation Script
# This script automates the release preparation process

set -e  # Exit on error

# Colors for output
RED='\033[0;31m'
GREEN='\033[0;32m'
YELLOW='\033[1;33m'
BLUE='\033[0;34m'
NC='\033[0m' # No Color

# Sentry configuration
# Auth token is stored in ~/.sentryclirc via `sentry-cli login`
SENTRY_ORG="aspect-services-llc"
SENTRY_PROJECTS=("total-cms" "totalcms-dashboard")  # Backend and frontend projects

# Function to print colored output
print_info() {
    echo -e "${BLUE}[INFO]${NC} $1"
}

print_success() {
    echo -e "${GREEN}[SUCCESS]${NC} $1"
}

print_warning() {
    echo -e "${YELLOW}[WARNING]${NC} $1"
}

print_error() {
    echo -e "${RED}[ERROR]${NC} $1"
}

# Function to check if command exists
command_exists() {
    command -v "$1" >/dev/null 2>&1
}

# Function to upload source maps to Sentry
upload_sourcemaps() {
    local version=$1
    local release_version="totalcms@${version}"

    if ! command_exists sentry-cli; then
        print_warning "sentry-cli not installed - skipping source map upload"
        print_info "Install with: brew install getsentry/tools/sentry-cli"
        return 0
    fi

    # Check if sentry-cli is authenticated (via ~/.sentryclirc or SENTRY_AUTH_TOKEN)
    if ! sentry-cli info >/dev/null 2>&1; then
        print_warning "sentry-cli not authenticated - skipping source map upload"
        print_info "Run: sentry-cli login"
        return 0
    fi

    # Upload source maps for frontend project only
    print_info "Uploading source maps to Sentry..."

    # ~/assets matches URLs like https://domain.com/anything/assets/file.js
    # The ~ is a wildcard for protocol+host, and Sentry matches from the end
    if sentry-cli sourcemaps upload \
        --org "$SENTRY_ORG" \
        --project "totalcms-dashboard" \
        --release "$release_version" \
        --url-prefix "~/assets" \
        dist/public/assets; then
        print_success "Source maps uploaded to Sentry"
    else
        print_warning "Failed to upload source maps to Sentry"
        return 1
    fi

    # Delete source maps from dist (keep them private)
    print_info "Removing source maps from distribution..."
    find dist/public/assets -name "*.map" -type f -delete
    print_success "Source maps removed from distribution"
}

# Function to notify Sentry of new release
notify_sentry_release() {
    local version=$1
    local git_hash=$2
    local release_version="totalcms@${version}"

    if ! command_exists sentry-cli; then
        print_warning "sentry-cli not installed - skipping Sentry release notification"
        print_info "Install with: brew install getsentry/tools/sentry-cli"
        return 0
    fi

    # Check if sentry-cli is authenticated (via ~/.sentryclirc or SENTRY_AUTH_TOKEN)
    if ! sentry-cli info >/dev/null 2>&1; then
        print_warning "sentry-cli not authenticated - skipping Sentry release notification"
        print_info "Run: sentry-cli login"
        return 0
    fi

    # Create release for each Sentry project (backend and frontend)
    for project in "${SENTRY_PROJECTS[@]}"; do
        print_info "Creating Sentry release for $project: $release_version"

        # Create the release
        if sentry-cli releases new "$release_version" \
            --org "$SENTRY_ORG" \
            --project "$project"; then
            print_success "Sentry release created for $project"
        else
            print_warning "Failed to create Sentry release for $project"
            continue
        fi

        # Associate commits with the release. --ignore-missing falls back to
        # the default last-N-commits range when sentry-cli can't find the
        # previous release's SHA in our local git history — common after a
        # squash/rebase on a release branch invalidates the SHA Sentry has
        # on file. Without it, set-commits errors and the release page loses
        # its changelog block.
        if sentry-cli releases set-commits "$release_version" --auto --ignore-missing \
            --org "$SENTRY_ORG"; then
            print_success "Commits associated with $project release"
        else
            print_warning "Failed to associate commits for $project (optional)"
        fi

        # Mark the release as deployed
        if sentry-cli releases deploys "$release_version" new \
            --org "$SENTRY_ORG" \
            --env production; then
            print_success "$project release marked as deployed"
        else
            print_warning "Failed to mark $project release as deployed"
        fi

        # Finalize the release
        if sentry-cli releases finalize "$release_version" \
            --org "$SENTRY_ORG"; then
            print_success "$project release finalized"
        else
            print_warning "Failed to finalize $project release"
        fi
    done
}

# Check prerequisites
print_info "Checking prerequisites..."

if ! command_exists git; then
    print_error "git is not installed"
    exit 1
fi

if ! command_exists composer; then
    print_error "composer is not installed"
    exit 1
fi

if ! command_exists vp; then
    print_error "vp (Vite+) is not installed — curl -fsSL https://vite.plus | bash"
    exit 1
fi

if ! command_exists php; then
    print_error "php is not installed"
    exit 1
fi

if ! command_exists sentry-cli; then
    print_error "sentry-cli is not installed"
    print_info "Install with: brew install getsentry/tools/sentry-cli"
    exit 1
fi

if ! sentry-cli info >/dev/null 2>&1; then
    print_error "sentry-cli is not authenticated"
    print_info "Run: sentry-cli login"
    exit 1
fi

print_success "All prerequisites are installed"

# Get current version from version.json or version.txt
if [ -f "version.json" ]; then
    CURRENT_VERSION=$(php -r "echo json_decode(file_get_contents('version.json'))->version ?? 'unknown';")
elif [ -f "version.txt" ]; then
    CURRENT_VERSION=$(head -n 1 version.txt | sed -E 's/^([0-9]+\.[0-9]+\.[0-9]+).*$/\1/')
else
    CURRENT_VERSION="unknown"
fi
print_info "Current version: $CURRENT_VERSION"

while true; do
    read -p "Enter new version number (or press Enter to keep current): " NEW_VERSION
    if [ -z "$NEW_VERSION" ]; then
        NEW_VERSION=$CURRENT_VERSION
        break
    fi
    # Semver: MAJOR.MINOR.PATCH with optional -prerelease (e.g. 3.5.0, 3.5.0-beta.2)
    if [[ "$NEW_VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+(-[a-zA-Z0-9.]+)?$ ]]; then
        break
    fi
    print_error "Invalid version format: '$NEW_VERSION'"
    print_info "Expected: MAJOR.MINOR.PATCH or MAJOR.MINOR.PATCH-prerelease (e.g. 3.5.0, 3.5.0-beta.2)"
done

# Check git status
print_info "Checking git status..."
if [ -n "$(git status --porcelain)" ]; then
    print_warning "You have uncommitted changes:"
    git status --short
    read -p "Do you want to continue anyway? (y/N) " -r
    echo
    if [[ ! $REPLY =~ ^[Yy]$ ]]; then
        print_info "Aborting release preparation"
        exit 0
    fi
fi

# Pull latest changes
print_info "Pulling latest changes from remote..."
git pull || print_warning "Failed to pull latest changes"

# Start the git flow release branch.
#
# All subsequent commits in this script (cs:fix fixups, built assets) need
# to land on release/$NEW_VERSION so they're carried forward by `git flow
# release finish`. We only start the branch here — `finish` stays manual
# so the operator can review the diff and handle any merge conflicts
# before tagging.
CURRENT_BRANCH=$(git rev-parse --abbrev-ref HEAD)
if [[ "$CURRENT_BRANCH" == release/* ]]; then
    print_info "Already on $CURRENT_BRANCH — skipping git flow release start"
elif ! git flow version >/dev/null 2>&1; then
    print_warning "git-flow not installed — skipping release branch creation"
    print_info "Install with: brew install git-flow-avh"
else
    print_info "Starting git flow release branch for $NEW_VERSION..."
    if git flow release start "$NEW_VERSION"; then
        print_success "Switched to release/$NEW_VERSION"
    else
        print_error "Failed to start release branch. Does release/$NEW_VERSION already exist?"
        print_info "Resume by checking it out manually: git checkout release/$NEW_VERSION"
        exit 1
    fi
fi

# Clean build artifacts
print_info "Cleaning build artifacts..."
rm -rf vendor/ node_modules/

print_success "Build artifacts cleaned"

# Install dependencies
print_info "Installing PHP dependencies..."
composer install
print_success "PHP dependencies installed"

print_info "Installing JavaScript dependencies..."
vp install  # dev dependencies included; needed for building
print_success "JavaScript dependencies installed"

# Run quality checks
print_info "Running quality checks..."

print_info "Running code style fixer..."
if composer run clean; then
    print_success "Code style fixed"

    # Check if cs:fix made any changes
    if [ -n "$(git status --porcelain)" ]; then
        print_warning "Code style fixer made changes:"
        git status --short
        read -p "Do you want to commit these changes? (Y/n) " -r
        echo
        if [[ ! $REPLY =~ ^[Nn]$ ]]; then
            git add .
            git commit -m "Fix code style for release preparation"
            print_success "Code style changes committed"
        else
            print_warning "Code style changes not committed - they will be included in release"
        fi
    fi
else
    print_warning "Code style fixer had issues"
fi

print_info "Running PHPStan..."
if composer run stan; then
    print_success "PHPStan passed"
else
    print_error "PHPStan failed"
    read -p "Continue anyway? (y/N) " -r
    echo
    if [[ ! $REPLY =~ ^[Yy]$ ]]; then
        exit 1
    fi
fi

print_info "Validating documentation..."
if composer run docs:validate; then
    print_success "Docs validated"
else
    print_error "Docs validation failed"
    read -p "Continue anyway? (y/N) " -r
    echo
    if [[ ! $REPLY =~ ^[Yy]$ ]]; then
        exit 1
    fi
fi

print_info "Running PHP tests..."
# Parallel, not the serial `test`: that script also turns on pcov coverage
# instrumentation, which nothing here consumes, and takes ~140s against ~22s.
if composer run test:parallel; then
    print_success "PHP Tests passed"
else
    print_error "PHP Tests failed"
    read -p "Continue anyway? (y/N) " -r
    echo
    if [[ ! $REPLY =~ ^[Yy]$ ]]; then
        exit 1
    fi
fi

print_info "Running JS tests..."
if composer run test:js; then
    print_success "JS Tests passed"
else
    print_error "JS Tests failed"
    read -p "Continue anyway? (y/N) " -r
    echo
    if [[ ! $REPLY =~ ^[Yy]$ ]]; then
        exit 1
    fi
fi

print_info "Installing PHP dependencies for release..."
composer install --no-dev --optimize-autoloader
print_success "PHP dependencies installed"

# Build assets
print_info "Building production assets..."
# Clenup old assets to ensure a clean slate (also keeps git status clean since assets are gitignored)
rm -rf public/assets
composer run build
print_success "Assets built"

bin/code-report.sh > code-report.txt

# Get current git commit hash (needed for version and Sentry)
GIT_HASH=$(git rev-parse --short HEAD)

# Update version if changed (after build to prevent overwriting)
print_info "Comparing versions: '$NEW_VERSION' vs '$CURRENT_VERSION'"
if [ "$NEW_VERSION" != "$CURRENT_VERSION" ]; then
    print_info "Updating version to $NEW_VERSION..."
    # Generate version.json with HMAC signature
    php bin/generate-version.php "$NEW_VERSION" "$GIT_HASH"
    cp version.json dist/version.json
    print_success "Version updated to $NEW_VERSION ($GIT_HASH)"
else
    # Regenerate version.json with today's date for same version
    print_info "Regenerating version.json with current date..."
    php bin/generate-version.php "$NEW_VERSION" "$GIT_HASH"
    cp version.json dist/version.json
    print_info "Version unchanged ($CURRENT_VERSION)"
fi

# Dump autoloader for production
print_info "Optimizing composer autoloader..."
composer dump-autoload --optimize --no-dev
print_success "Autoloader optimized"

# Clear any caches
print_info "Clearing caches..."
rm -rf cache/* tmp/* logs/*
print_success "Caches cleared"

# Set proper permissions
print_info "Setting proper file permissions..."
find . -type f -name "*.php" -exec chmod 644 {} +
find . -type d -exec chmod 755 {} +
chmod +x bin/*.sh bin/*.php resources/bin/tcms
print_success "File permissions set"

# Generate checksums
print_info "Generating file checksums..."
find . -type f \( -name "*.php" -o -name "*.js" -o -name "*.css" \) -not -path "./vendor/*" -not -path "./node_modules/*" -not -path "./cache/*" -not -path "./tmp/*" -exec sha256sum {} \; > checksums.txt
print_success "Checksums generated"

# Commit release artifacts so Packagist ships them.
#
# Bundles five things into one commit on the release branch:
#   - public/assets/      built CSS/JS (gitignored — needs -f)
#   - resources/bundle    runtime integrity manifest (regenerated just below)
#   - version.json        regenerated above with NEW_VERSION + GIT_HASH
#   - code-report.txt     phploc-style stats for this release
#   - checksums.txt       sha256s of php/js/css for the update system
#
print_info "Regenerating bundle integrity manifest..."
composer run bundle

print_info "Committing release artifacts..."
# -f because the unused Mermaid chunks are gitignored; source maps stay out.
git add -f -- public/assets/ ':(exclude)public/assets/*.map'
git add version.json code-report.txt checksums.txt resources/bundle
if git diff --cached --quiet; then
    print_info "No artifact changes to commit"
else
    git commit -m "Build assets for $NEW_VERSION"
    print_success "Release artifacts committed"
fi

# Sync docs to docs site
DOCS_SYNC="$HOME/Websites/docs.totalcms.co/bin/sync-from-totalcms.sh"
if [ -x "$DOCS_SYNC" ]; then
    print_info "Syncing documentation to docs site..."
    if "$DOCS_SYNC" resources/docs; then
        print_success "Documentation synced to docs site"
    else
        print_warning "Failed to sync documentation"
    fi
else
    print_warning "Docs sync script not found at $DOCS_SYNC - skipping"
fi

# Upload source maps to Sentry (before deleting them from dist)
upload_sourcemaps "$NEW_VERSION"

# Notify Sentry of new release
notify_sentry_release "$NEW_VERSION" "$GIT_HASH"

# Generate Composer package manifest for dist
print_info "Generating Composer package manifest..."
php bin/make-dist-composer.php dist
print_success "Composer package manifest generated"

# Create dist zip for update system
print_info "Creating distribution zip..."
DIST_ZIP="totalcms-${NEW_VERSION}.zip"
(cd dist && zip -qr "../${DIST_ZIP}" .)
print_success "Distribution zip created: ${DIST_ZIP}"

# Determine severity from version comparison
determine_severity() {
    local old=$1 new=$2
    local old_major old_minor new_major new_minor
    old_major=$(echo "$old" | cut -d. -f1)
    old_minor=$(echo "$old" | cut -d. -f2)
    new_major=$(echo "$new" | cut -d. -f1)
    new_minor=$(echo "$new" | cut -d. -f2)

    if [ "$new_major" != "$old_major" ]; then
        echo "major"
    elif [ "$new_minor" != "$old_minor" ]; then
        echo "minor"
    else
        echo "patch"
    fi
}

SEVERITY=$(determine_severity "$CURRENT_VERSION" "$NEW_VERSION")

# Extract this version's changelog section. Shared with bin/gh-releases.sh so
# the license API and the GitHub release page cannot drift apart. Capped for
# the API field; the GitHub release gets the section in full.
CHANGELOG=""
if [ -f "CHANGELOG.md" ]; then
    CHANGELOG=$(bin/changelog-notes.sh "$NEW_VERSION" 2>/dev/null | head -50 || true)
    if [ -z "$CHANGELOG" ]; then
        print_warning "No CHANGELOG.md section found for $NEW_VERSION"
    fi
fi

# The request that registers this version with the license API, written
# beside the zip. The registration itself is the LAST step of a release
# (bin/register-release.sh, below): the license server looks for the zip on
# the version's GitHub release, and that release cannot exist before the tag is
# pushed. Kept in a file so a registration that was declined or failed can be
# run later with the same date, build hash, severity and changelog.
RELEASE_BODY="totalcms-${NEW_VERSION}.release.json"
RELEASE_VERSION="$NEW_VERSION" RELEASE_DATE="$(date +%Y-%m-%d)" RELEASE_HASH="$GIT_HASH" \
RELEASE_SEVERITY="$SEVERITY" RELEASE_CHANGELOG="$CHANGELOG" \
php -r 'echo json_encode([
    "versionNumber" => getenv("RELEASE_VERSION"),
    "releaseDate"   => getenv("RELEASE_DATE"),
    "buildHash"     => getenv("RELEASE_HASH"),
    "severity"      => getenv("RELEASE_SEVERITY"),
    "changelog"     => getenv("RELEASE_CHANGELOG"),
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), "\n";' > "$RELEASE_BODY"
print_success "Registration request written: ${RELEASE_BODY}"

# Upload dist zip to S3.
#
# Sites download a release from its GitHub release (the zip is attached by
# bin/register-release.sh). This copy is for the old license server, which
# redirects downloads to the bucket until it is retired. So a failed upload is
# a warning and no longer stops the registration.
S3_BUCKET="s3://totalcms-archive"
ZIP_UPLOADED=0
print_info "Uploading dist zip to S3..."
if aws s3 cp "${DIST_ZIP}" "${S3_BUCKET}/releases/totalcms-${NEW_VERSION}.zip"; then
    ZIP_UPLOADED=1
    print_success "Dist zip uploaded to ${S3_BUCKET}/releases/totalcms-${NEW_VERSION}.zip"
else
    print_warning "Failed to upload dist zip to S3 (the old license server sends downloads there)"
    print_info "Retry with: aws s3 cp ${DIST_ZIP} ${S3_BUCKET}/releases/totalcms-${NEW_VERSION}.zip"
fi

# Project skeleton constraint check
#
# The Composer project skeleton (totalcms/totalcms) declares a major.minor
# constraint on totalcms/cms (e.g. "^3.5"). Patch releases resolve cleanly
# under the existing constraint; minor/major releases need the skeleton's
# constraint to be bumped to match, otherwise `composer create-project`
# can't resolve the new version.
#
# We don't touch the skeleton repo automatically — cross-repo commits from
# a release script are too easy to get wrong. The check just surfaces the
# gap with the exact commands to run.
PROJECT_SKEL_PATH="${TOTALCMS_PROJECT_PATH:-$HOME/Developer/totalcms-project}"
if [ -f "$PROJECT_SKEL_PATH/composer.json" ]; then
    SKEL_CONSTRAINT=$(php -r "\$c = json_decode(file_get_contents('$PROJECT_SKEL_PATH/composer.json'), true); echo \$c['require']['totalcms/cms'] ?? '';" 2>/dev/null)
    NEW_MAJOR_MINOR=$(echo "$NEW_VERSION" | cut -d. -f1-2)
    if [ -n "$SKEL_CONSTRAINT" ] && [[ "$SKEL_CONSTRAINT" != *"$NEW_MAJOR_MINOR"* ]]; then
        echo
        print_warning "Project skeleton constraint is out of sync."
        print_info "  Skeleton requires: $SKEL_CONSTRAINT"
        print_info "  New cms version:   $NEW_VERSION"
        echo
        print_info "Update + tag the skeleton with:"
        echo "  cd \"$PROJECT_SKEL_PATH\""
        echo "  # change 'totalcms/cms' to \"^$NEW_MAJOR_MINOR\" in composer.json"
        echo "  git add composer.json && git commit -m \"Require totalcms/cms ^$NEW_MAJOR_MINOR\""
        echo "  git tag $NEW_VERSION && git push origin HEAD && git push origin $NEW_VERSION"
        echo
    fi
fi

# Plugin skill drift check
#
# totalcms-plugins carries a copy of resources/skill for the Claude, OpenAI and
# Cursor listings. Composer projects get their own matching skill and the MCP
# server reads live docs, so only this copy goes stale, and a resync means
# resubmitting to all three directories. Small changes wait for the next
# resync; a large gap gets a warning.
#
# Like the skeleton check, this never touches the other repo.
PLUGINS_PATH="${TOTALCMS_PLUGINS_PATH:-$HOME/Developer/totalcms-plugins}"
SKILL_DRIFT_WARN_LINES=100
if [ -d "$PLUGINS_PATH/package/skills/totalcms" ]; then
    SKILL_DRIFT=$(diff -r "$PLUGINS_PATH/package/skills/totalcms" resources/skill | grep -cE '^[<>]' || true)
    if [ "$SKILL_DRIFT" -ge "$SKILL_DRIFT_WARN_LINES" ]; then
        echo
        print_warning "The plugin's skill is $SKILL_DRIFT lines behind core. Consider a plugin update."
        print_info "After this release is tagged, bump the plugin version, then build from the tag:"
        echo "  SKILL_SRC=\$(mktemp -d)"
        echo "  git archive $NEW_VERSION resources/skill | tar -x -C \"\$SKILL_SRC\""
        echo "  cd \"$PLUGINS_PATH\" && TOTALCMS_CORE=\"\$SKILL_SRC\" bin/build.sh"
        echo
        print_info "Then commit, tag, push and resubmit. See the release sections in its README."
        echo
    else
        print_info "Plugin skill differs from core by $SKILL_DRIFT lines, under the $SKILL_DRIFT_WARN_LINES-line resync threshold."
    fi
fi

# Tag + push are handled by `git flow release finish`, not this script.
# This script runs on the release branch BEFORE finish, so the artifacts
# (version.json, dist zip, Sentry release) are in place when git flow creates
# the tag and merges into main/develop. The license API registration is the
# one step that comes AFTER the finish: see "Optionally finish the release".

# Summary
echo
print_success "Release preparation complete!"
echo
echo "Release checklist:"
echo "  ✓ Prerequisites checked"
echo "  ✓ Git status verified"
echo "  ✓ Dependencies installed"
echo "  ✓ Quality checks run"
echo "  ✓ Version updated to $NEW_VERSION ($SEVERITY)"
echo "  ✓ Assets built"
echo "  ✓ Autoloader optimized"
echo "  ✓ Caches cleared"
echo "  ✓ Permissions set"
echo "  ✓ Checksums generated"
echo "  ✓ Documentation synced to docs site"
echo "  ✓ Source maps uploaded to Sentry"
echo "  ✓ Sentry release notified"
echo "  ✓ Distribution zip created: $DIST_ZIP"
if [ "$ZIP_UPLOADED" = 1 ]; then
    echo "  ✓ Distribution zip uploaded to S3"
else
    echo "  ✗ Distribution zip NOT uploaded to S3 (see the warning above)"
fi
echo "  - Version not registered with license API yet: that is the last step, after the GitHub release"
echo

# ---------------------------------------------------------------
# Optionally finish the release.
#
# Everything above prepares the release branch. Finishing is what makes it
# public: git flow merges into main and develop, creates the tag, and --push
# sends both plus the tag to github. Only then does the tag exist for
# gh-releases.sh to attach notes to — which is why publishing cannot happen
# earlier in this script.
#
# Registering the version with the license API comes last of all. It is what
# offers the update to every site, so it waits until the release is public
# and its zip can be downloaded from the GitHub release.
#
# Defaults to no, and is skipped entirely when stdin is not a terminal so a
# CI run never merges to main on its own.
# ---------------------------------------------------------------
FINISHED=0
TAGGED=0
# pending: not tried. done: registered. skipped: TOTALCMS_RELEASE_KEY is not
# set. failed: bin/register-release.sh said why.
REGISTRATION="pending"
REGISTER_COMMAND="bin/register-release.sh $NEW_VERSION $DIST_ZIP"
if [ -t 0 ]; then
    echo "Finishing will:"
    echo "  • merge release/$NEW_VERSION into main and develop"
    echo "  • create tag $NEW_VERSION and push everything to github"
    echo "  • publish the GitHub release from CHANGELOG.md"
    echo "  • attach $DIST_ZIP to that release and register the version with the license API"
    echo
    # Discard anything typed during the minutes of building and uploading
    # above. A stray keystroke there sits in the terminal's line
    # buffer, and the read below would consume it INSTANTLY — answering the one
    # question in this script that merges to master, tags, pushes and publishes,
    # without ever pausing. It defaults to no, so it looks like nothing
    # happened. (bash 3.2 ships with macOS and has no `read -t 0`, so drain
    # with a short timeout rather than testing for readiness.)
    while read -r -t 1 -n 256 _; do :; done 2>/dev/null
    REPLY=""

    # And do not let empty mean no here. Empty is exactly what a stray newline
    # produces; this prompt deserves a deliberate answer.
    while true; do
        # A failed read means EOF (Ctrl-D, or stdin closed under us). Treat it
        # as no and stop, or this loop spins forever printing the reminder.
        if ! read -p "Finish the release now? (y/n) " -r; then
            REPLY="n"
            echo
            break
        fi
        case "$REPLY" in
            [Yy]|[Yy][Ee][Ss]) break ;;
            [Nn]|[Nn][Oo])     break ;;
            *) echo "Please answer y or n." ;;
        esac
    done

    if [[ $REPLY =~ ^[Yy] ]]; then
        if ! git flow version >/dev/null 2>&1; then
            print_error "git flow not found — finish the release manually"
        elif git flow release finish "$NEW_VERSION" -m "$NEW_VERSION" --push; then
            print_success "Release finished, tagged and pushed"
            TAGGED=1

            print_info "Publishing GitHub release..."
            if bin/gh-releases.sh "$NEW_VERSION"; then
                print_success "GitHub release published"
                FINISHED=1

                print_info "Attaching the zip to the GitHub release and registering the version..."
                REGISTER_RC=0
                bin/register-release.sh "$NEW_VERSION" "$DIST_ZIP" || REGISTER_RC=$?
                case "$REGISTER_RC" in
                    0)
                        REGISTRATION="done"
                        print_success "Version registered with license API"
                        ;;
                    3)
                        REGISTRATION="skipped"
                        print_warning "TOTALCMS_RELEASE_KEY not set — version not registered"
                        ;;
                    *)
                        REGISTRATION="failed"
                        print_warning "Version NOT registered with license API (see above)"
                        ;;
                esac
            else
                print_warning "GitHub release failed, so the version was not registered either"
            fi
        else
            # A conflict leaves the finish half-done; git flow owns the recovery.
            print_error "git flow release finish failed"
            print_info "  Resolve the conflicts, then: git flow release finish --continue"
            print_info "  Or back it out entirely with: git flow release finish --abort"
            print_info "  Once it is finished and pushed, publish and register with:"
            print_info "    bin/gh-releases.sh $NEW_VERSION && $REGISTER_COMMAND"
            print_info "  Kept for that: $DIST_ZIP and $RELEASE_BODY"
            exit 1
        fi
    fi
fi

# The zip and the request body are kept until the version is registered, so
# that step can be run again by hand without rebuilding the release.
if [ "$REGISTRATION" = "done" ]; then
    rm -f "$RELEASE_BODY"
    if [ "$ZIP_UPLOADED" = 1 ]; then
        rm -f "${DIST_ZIP}"
        print_success "Local dist zip cleaned up"
    else
        print_warning "Local dist zip kept, because its S3 upload failed: ${DIST_ZIP}"
    fi
fi

echo
if [ "$REGISTRATION" = "done" ]; then
    echo "Released $NEW_VERSION. Remaining:"
    echo "  1. Verify https://packagist.org/packages/totalcms/cms shows $NEW_VERSION"
    echo "  2. Check the release page and its zip: https://github.com/totalcms/cms/releases/tag/$NEW_VERSION"
elif [ "$FINISHED" -eq 1 ]; then
    echo "Released $NEW_VERSION, but it is NOT registered with the license API, so no site is offered it."
    if [ "$REGISTRATION" = "skipped" ]; then
        echo "Set TOTALCMS_RELEASE_KEY, then register it with:"
    else
        echo "Fix what the registration reported above, then run it again:"
    fi
    echo "    $REGISTER_COMMAND"
    echo "Kept for that: $DIST_ZIP and $RELEASE_BODY"
elif [ "$TAGGED" -eq 1 ]; then
    echo "$NEW_VERSION is tagged and pushed, but it has no GitHub release and is NOT registered"
    echo "with the license API, so no site is offered it. Finish with:"
    echo "    bin/gh-releases.sh $NEW_VERSION && $REGISTER_COMMAND"
    echo "Kept for that: $DIST_ZIP and $RELEASE_BODY"
else
    echo "Next steps:"
    echo "  1. Review the changes on release/$NEW_VERSION"
    echo "  2. Test the production build locally"
    echo "  3. Finish the release via git flow (creates the tag, merges to main + develop):"
    echo "       git flow release finish $NEW_VERSION --push"
    echo "  4. Publish the GitHub release (needs the tag pushed), attach the zip to it and"
    echo "     register the version with the license API. Until this runs, no site is offered"
    echo "     the update:"
    echo "       bin/gh-releases.sh $NEW_VERSION && $REGISTER_COMMAND"
    echo "  5. Verify https://packagist.org/packages/totalcms/cms shows $NEW_VERSION"
    echo
    echo "Kept for step 4: $DIST_ZIP and $RELEASE_BODY"
fi
echo
