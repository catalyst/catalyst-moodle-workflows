#!/usr/bin/env bash
# Usage: bash create-github-release.sh <composer-release-dir> <moodle-zip>
# Creates a GitHub release, tagged with the plugin version, with the two plugin releases attached: the Composer release
# (zipped) and the Moodle plugin ZIP. Needs gh, php and zip on the PATH, and GH_TOKEN, GITHUB_REPOSITORY and GITHUB_SHA set.
# The tag is expected to be on RELEASE_COMMIT, as made by tag-composer-release.sh, or else on GITHUB_SHA.
set -euo pipefail

if [ "$#" -ne 2 ]; then
    echo "Usage: bash create-github-release.sh <composer-release-dir> <moodle-zip>" >&2
    exit 1
fi

release_dir="$(cd "$1" && pwd)"
moodle_zip="$(cd "$(dirname "$2")" && pwd)/$(basename "$2")"
[ -f "$moodle_zip" ] || { echo "No such file: $2" >&2; exit 1; }

# The component and version, as they are written in composer.json.
read -r component version < <(php -r '
    $composer = json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
    $type = $composer["type"] ?? "";
    $name = $composer["extra"]["installer-name"] ?? "";
    $version = $composer["version"] ?? "";
    if (!preg_match("/^moodle-([a-z][a-z0-9_]*)$/D", $type, $m) || !preg_match("/^[a-z][a-z0-9_]*$/D", $name)
        || !preg_match("/^\d{8}\.\d{1,2}(\.\d{1,2})?$/D", $version)) {
        fwrite(STDERR, "composer.json needs a Moodle type, extra.installer-name and a YYYYMMDD.XX[.YY] version.\n");
        exit(1);
    }
    echo $m[1] . "_" . $name . " " . $version . "\n";
' "$release_dir/composer.json")
tag="v${version}"
release_commit="${RELEASE_COMMIT:-$GITHUB_SHA}"

# Asset names are fixed, so a release that is built again replaces its assets.
work_dir="$(mktemp -d)"
trap 'rm -rf "$work_dir"' EXIT
composer_asset="$work_dir/${component}-${version}-composer.zip"
moodle_asset="$work_dir/${component}-${version}.zip"
(cd "$release_dir" && zip -qry "$composer_asset" .)
cp "$moodle_zip" "$moodle_asset"

# The tag must not be taken by another commit, which would mean the version was not bumped.
tag_commit=""
if tag_ref="$(gh api "repos/${GITHUB_REPOSITORY}/git/ref/tags/${tag}" --jq '.object.type + " " + .object.sha' 2>/dev/null)"; then
    read -r tag_type tag_commit <<< "$tag_ref"
    if [ "$tag_type" = tag ]; then
        tag_commit="$(gh api "repos/${GITHUB_REPOSITORY}/git/tags/${tag_commit}" --jq '.object.sha')"
    fi
    if [ "$tag_commit" != "$release_commit" ]; then
        echo "::error::Tag ${tag} already exists on another commit. Bump the plugin version to release."
        exit 1
    fi
fi

if gh release view "$tag" --repo "$GITHUB_REPOSITORY" > /dev/null 2>&1; then
    echo "Release ${tag} already exists, replacing its files."
    gh release upload "$tag" "$composer_asset" "$moodle_asset" --repo "$GITHUB_REPOSITORY" --clobber
    # It may have been created as a pre-release by an earlier version of this script.
    gh release edit "$tag" --repo "$GITHUB_REPOSITORY" --prerelease=false
else
    gh release create "$tag" "$composer_asset" "$moodle_asset" \
        --repo "$GITHUB_REPOSITORY" \
        --target "$release_commit" \
        --title "${component} ${version}" \
        --notes "Built from ${GITHUB_SHA}.

* \`$(basename "$composer_asset")\`: the Composer release.
* \`$(basename "$moodle_asset")\`: the Moodle plugin ZIP, with its dependencies."
fi
echo "Released ${tag}."
