#!/usr/bin/env bash
# Usage: bash submit-to-marketplace.sh <plugin-dir> <moodle-zip>
# Submits the Moodle plugin ZIP of a release to the Moodle Marketplace as a new version of the plugin, with the Marketplace
# API (https://moodledev.io/general/community/plugincontribution/marketplace-api/moodle-marketplace-api). The ZIP is sent as
# it is, so the Marketplace gets the dependencies in it. The Marketplace reads the build number, the release name, the
# maturity and the supported Moodle versions out of its version.php. The component is in the composer.json of the plugin,
# which also has the version of the tag, and the release notes are of the changelog of the plugin, if it has one.
#
# MOODLE_MARKETPLACE_TOKEN is the token of the API (https://marketplace.moodle.com/account/security). Nothing is submitted,
# with a warning, when it is not set, as then there is no Marketplace to release to. Needs curl, jq and php, and
# GITHUB_REPOSITORY, GITHUB_SHA and GITHUB_REF_NAME. MARKETPLACE_URL can say where the API is instead.
set -euo pipefail

if [ "$#" -ne 2 ]; then
    echo "Usage: bash submit-to-marketplace.sh <plugin-dir> <moodle-zip>" >&2
    exit 1
fi

plugin_dir="$(cd "$1" && pwd)"
zip_file="$(cd "$(dirname "$2")" && pwd)/$(basename "$2")"
[ -f "$zip_file" ] || { echo "No such file: $2" >&2; exit 1; }

if [ -z "${MOODLE_MARKETPLACE_TOKEN:-}" ]; then
    echo "::warning::MOODLE_MARKETPLACE_TOKEN is not available, so the release is not submitted to the Moodle Marketplace."
    exit 0
fi

# The component (the frankenstyle name the Marketplace knows the plugin by) and the tag, from composer.json.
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
' "$plugin_dir/composer.json")
tag="v${version}"

# The release notes are of the changelog of the plugin, which is the first one of these that there is. The Marketplace takes
# 10000 characters at most, so a longer changelog is cut, rather than the release being refused for it.
notes=""
for candidate in CHANGES.md CHANGES.txt CHANGES.html CHANGES CHANGELOG.md CHANGELOG.txt CHANGELOG.html CHANGELOG UPGRADING.md; do
    changelog="$(find "$plugin_dir" -maxdepth 1 -type f -iname "$candidate" -print -quit)"
    if [ -n "$changelog" ]; then
        echo "Taking the release notes from $(basename "$changelog")."
        notes="$(php -r 'echo mb_substr((string) file_get_contents($argv[1]), 0, 10000);' "$changelog")"
        if [ "$(php -r 'echo mb_strlen((string) file_get_contents($argv[1]));' "$changelog")" -gt 10000 ]; then
            echo "::warning::$(basename "$changelog") is longer than the 10000 characters that the Marketplace takes, so the release notes are cut."
        fi
        break
    fi
done
if [ -z "$notes" ]; then
    echo "::warning::The plugin has no changelog, so the version is submitted without release notes."
fi

endpoint="${MARKETPLACE_URL:-https://marketplace.moodle.com/api}/plugins/${component}/versions"
response="$(mktemp)"
trap 'rm -f "$response"' EXIT

echo "Submitting $(basename "$zip_file") as ${component} ${tag} to the Moodle Marketplace."
status="$(curl --silent --show-error --output "$response" --write-out '%{http_code}' --request POST \
    --header "Authorization: Bearer ${MOODLE_MARKETPLACE_TOKEN}" \
    --form "file=@${zip_file};type=application/zip" \
    --form-string "releaseNotes=${notes}" \
    --form-string "vcsRepositoryUrl=${GITHUB_SERVER_URL:-https://github.com}/${GITHUB_REPOSITORY}" \
    --form-string "vcsBranch=${GITHUB_REF_NAME}" \
    --form-string "vcsTag=${tag}" \
    "$endpoint")" || status=000

if [ "$status" != 201 ]; then
    echo "::error::The Moodle Marketplace answered with the status ${status} for ${component} ${tag}."
    jq -r '(.detail // .title // empty), (.violations[]? | "  \(.propertyPath): \(.message)")' "$response" 2>/dev/null || cat "$response"
    exit 1
fi

echo "Submitted ${component} ${tag}, as version $(jq -r '.id // "?"' "$response" 2>/dev/null) (build $(jq -r '.version // "?"' "$response" 2>/dev/null), status $(jq -r '.status // "?"' "$response" 2>/dev/null))."
