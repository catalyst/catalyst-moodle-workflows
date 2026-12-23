#!/usr/bin/env bash
# Usage: bash build-plugin-zip.sh <plugin-dir> <output-dir>
# Builds the Moodle plugin ZIP of a plugin that is defined by its composer.json: the plugin, without development files such
# as .github, and with its production dependencies in vendor/, which are installed from its composer.lock, in a folder
# named after the plugin. It fails if there is no composer.lock, or it cannot install composer.json. The result is
# <output-dir>/moodle-plugin.zip. The plugin itself is not changed. Needs moodle-plugin-ci, composer, rsync and zip on the
# PATH.
set -euo pipefail

if [ "$#" -ne 2 ]; then
    echo "Usage: bash build-plugin-zip.sh <plugin-dir> <output-dir>" >&2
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

plugin_name="$(php -r '
    $metadata = json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
    echo $metadata["extra"]["installer-name"];
' "$source_dir/composer.json")"
stage_dir="$output_dir/zip-stage/$plugin_name"
mkdir -p "$stage_dir"
# Anything that is only a dependency of a build is left out, as the dependencies are resolved again.
rsync -a --exclude=.git --exclude=/vendor "$source_dir/" "$stage_dir/"
moodle-plugin-ci clean "$stage_dir"
# --force, because a version.php that is committed is made again from composer.json, along with thirdpartylibs.xml.
# The dependencies are installed from the composer.lock of the plugin, and it exits with 3 when that cannot be done.
moodle-plugin-ci composer-build --force --vendor "$stage_dir"
(cd "$output_dir/zip-stage" && zip -qry "$output_dir/moodle-plugin.zip" "$plugin_name")
