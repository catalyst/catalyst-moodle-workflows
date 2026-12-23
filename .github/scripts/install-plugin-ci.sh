#!/usr/bin/env bash
# Usage: bash install-plugin-ci.sh <repository> <ref> [<overlay-dir>]
# Gets moodle-plugin-ci from a git branch or tag.
#
# Without an overlay dir it is installed from scratch into $RUNNER_TEMP/moodle-plugin-ci, and its bin dir is added to
# $GITHUB_PATH.
#
# With an overlay dir, which is an existing install such as the one from a snapshot image, only the code of the
# branch (src, bin and res) is put over it. That is quick, and keeps the dependencies of the install, so it is only
# right while the branch has the same dependencies.
set -euo pipefail

if [ "$#" -lt 2 ] || [ "$#" -gt 3 ]; then
    echo "Usage: bash install-plugin-ci.sh <repository> <ref> [<overlay-dir>]" >&2
    exit 1
fi
repository="$1"
ref="$2"
overlay="${3:-}"

if [ -z "$overlay" ]; then
    dir="${RUNNER_TEMP}/moodle-plugin-ci"
    git clone --quiet --depth 1 --branch "$ref" "$repository" "$dir"
    # The npm install script only prepares Moodle checks, which these jobs do not run.
    composer install -d "$dir" --no-dev --no-scripts --prefer-dist --no-progress --no-interaction
    echo "${dir}/bin" >> "${GITHUB_PATH}"
    exit 0
fi

[ -d "$overlay/src" ] || { echo "$overlay is not an install of moodle-plugin-ci." >&2; exit 1; }
work_dir="$(mktemp -d)"
trap 'rm -rf "$work_dir"' EXIT
git clone --quiet --depth 1 --branch "$ref" "$repository" "$work_dir/repo"

if [ -f "$work_dir/repo/composer.lock" ] && [ -f "$overlay/composer.lock" ] && ! cmp -s "$work_dir/repo/composer.lock" "$overlay/composer.lock"; then
    echo "::warning::${ref} has different dependencies than the install it is put over. Rebuild the install if it fails."
fi

# --delete, so files that the branch removed are gone too.
for part in src bin res; do
    rsync -a --delete "$work_dir/repo/$part/" "$overlay/$part/"
done
echo "Using moodle-plugin-ci ${ref} from ${repository}, over ${overlay}."
