#!/usr/bin/env bash
# Usage: bash create-github-release.sh <plugin-dir> <moodle-zip> [--composer-source]
# Creates a GitHub release for the plugin, tagged with its version on the commit $GITHUB_SHA, with the Moodle plugin ZIP
# attached. The tag is a normal tag of the plugin, on the commit that is released. The component and the version are in
# the composer.json of the plugin with --composer-source, and in its version.php without it. Needs gh and php on the PATH,
# and GH_TOKEN, GITHUB_REPOSITORY and GITHUB_SHA set.
set -euo pipefail

if [ "$#" -lt 2 ] || [ "$#" -gt 3 ] || { [ "$#" -eq 3 ] && [ "$3" != "--composer-source" ]; }; then
    echo "Usage: bash create-github-release.sh <plugin-dir> <moodle-zip> [--composer-source]" >&2
    exit 1
fi

plugin_dir="$(cd "$1" && pwd)"
moodle_zip="$(cd "$(dirname "$2")" && pwd)/$(basename "$2")"
[ -f "$moodle_zip" ] || { echo "No such file: $2" >&2; exit 1; }

read -r component version tag _ < <(php "$(dirname "${BASH_SOURCE[0]}")/release-info.php" "$plugin_dir" ${3:-})

# The asset name is fixed, so a release that is built again replaces its asset.
work_dir="$(mktemp -d)"
trap 'rm -rf "$work_dir"' EXIT
moodle_asset="$work_dir/${component}-${version}.zip"
cp "$moodle_zip" "$moodle_asset"

# The tag must not be taken by another commit, which would mean the version was not bumped.
tag_commit=""
if tag_ref="$(gh api "repos/${GITHUB_REPOSITORY}/git/ref/tags/${tag}" --jq '.object.type + " " + .object.sha' 2>/dev/null)"; then
    read -r tag_type tag_commit <<< "$tag_ref"
    if [ "$tag_type" = tag ]; then
        tag_commit="$(gh api "repos/${GITHUB_REPOSITORY}/git/tags/${tag_commit}" --jq '.object.sha')"
    fi
    if [ "$tag_commit" != "$GITHUB_SHA" ]; then
        echo "::error::Tag ${tag} already exists on another commit. Bump the plugin version to release."
        exit 1
    fi
fi

if gh release view "$tag" --repo "$GITHUB_REPOSITORY" > /dev/null 2>&1; then
    echo "Release ${tag} already exists, replacing its file."
    gh release upload "$tag" "$moodle_asset" --repo "$GITHUB_REPOSITORY" --clobber
    # It may have been created as a pre-release by an earlier version of this script.
    gh release edit "$tag" --repo "$GITHUB_REPOSITORY" --prerelease=false
else
    gh release create "$tag" "$moodle_asset" \
        --repo "$GITHUB_REPOSITORY" \
        --target "$GITHUB_SHA" \
        --title "${component} ${version}" \
        --notes "Release of ${GITHUB_SHA}.

\`$(basename "$moodle_asset")\` is the Moodle plugin ZIP, with its dependencies."
fi
echo "Released ${tag}."
