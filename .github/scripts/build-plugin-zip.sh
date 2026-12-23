#!/usr/bin/env bash
# Usage: bash build-plugin-zip.sh <plugin-dir> <output-dir> [--composer-source]
# Builds the Moodle plugin ZIP of a release: the plugin, without development files such as .github, in a folder named after
# the plugin. With --composer-source, the plugin is defined by its composer.json, so its version.php and
# thirdpartylibs.xml are made from it, and its production dependencies are in vendor/, installed from its composer.lock.
# That fails if there is no composer.lock, or it cannot install composer.json. Without it, the plugin is as it is. The
# result is <output-dir>/moodle-plugin.zip. The plugin itself is not changed. Needs moodle-plugin-ci, php, rsync and zip
# on the PATH, and composer for --composer-source.
set -euo pipefail

composer_source=""
if [ "$#" -eq 3 ] && [ "$3" = "--composer-source" ]; then
    composer_source="$3"
elif [ "$#" -ne 2 ]; then
    echo "Usage: bash build-plugin-zip.sh <plugin-dir> <output-dir> [--composer-source]" >&2
    exit 1
fi

source_dir="$(cd "$1" && pwd)"
output_dir="$(mkdir -p "$2" && cd "$2" && pwd)"
case "$output_dir/" in
    "$source_dir/"*) echo "Output directory must be outside the plugin directory." >&2; exit 1 ;;
esac
if [ -e "$output_dir/zip-stage" ] || [ -e "$output_dir/moodle-plugin.zip" ]; then
    echo "Output directory already contains release files." >&2
    exit 1
fi

read -r _ _ _ plugin_name < <(php "$(dirname "${BASH_SOURCE[0]}")/release-info.php" "$source_dir" $composer_source)
stage_dir="$output_dir/zip-stage/$plugin_name"
mkdir -p "$stage_dir"
if [ -n "$composer_source" ]; then
    # Anything that is only a dependency of a build is left out, as the dependencies are resolved again.
    rsync -a --exclude=.git --exclude=/vendor "$source_dir/" "$stage_dir/"
else
    rsync -a --exclude=.git "$source_dir/" "$stage_dir/"
fi
moodle-plugin-ci clean "$stage_dir"
if [ -n "$composer_source" ]; then
    # --force, because a version.php that is committed is made again from composer.json, along with thirdpartylibs.xml.
    # The dependencies are installed from the composer.lock of the plugin, and it exits with 3 when that cannot be done.
    moodle-plugin-ci composer-build --force --vendor "$stage_dir"
fi
(cd "$output_dir/zip-stage" && zip -qry "$output_dir/moodle-plugin.zip" "$plugin_name")
