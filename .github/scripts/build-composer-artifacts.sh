#!/usr/bin/env bash
# Usage: bash build-composer-artifacts.sh <plugin-dir> <output-dir>
# Builds the Composer release and the ZIP release of a plugin that is defined by its composer.json. Needs
# moodle-plugin-ci, composer, rsync and zip on the PATH.
set -euo pipefail

if [ "$#" -ne 2 ]; then
    echo "Usage: bash build-composer-artifacts.sh <plugin-dir> <output-dir>" >&2
    exit 1
fi

source_dir="$(cd "$1" && pwd)"
output_dir="$(mkdir -p "$2" && cd "$2" && pwd)"
case "$output_dir/" in
    "$source_dir/"*) echo "Output directory must be outside the plugin directory." >&2; exit 1 ;;
esac
if [ -e "$output_dir/composer-release" ] || [ -e "$output_dir/zip-stage" ] || [ -e "$output_dir/moodle-plugin.zip" ]; then
    echo "Output directory already contains release files." >&2
    exit 1
fi

# The Composer release: the source with a version.php, without development files, and without anything that is only a
# dependency of a build.
mkdir "$output_dir/composer-release"
rsync -a --exclude=.git --exclude=/vendor --exclude=/composer.lock \
    "$source_dir/" "$output_dir/composer-release/"
moodle-plugin-ci clean "$output_dir/composer-release"
moodle-plugin-ci composer-build "$output_dir/composer-release"

# The ZIP release: the Composer release with its dependencies, in a folder named after the plugin.
plugin_name="$(php -r '
    $metadata = json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
    echo $metadata["extra"]["installer-name"];
' "$output_dir/composer-release/composer.json")"
mkdir -p "$output_dir/zip-stage/$plugin_name"
rsync -a "$output_dir/composer-release/" "$output_dir/zip-stage/$plugin_name/"
moodle-plugin-ci composer-build --vendor "$output_dir/zip-stage/$plugin_name"
(cd "$output_dir/zip-stage" && zip -qry "$output_dir/moodle-plugin.zip" "$plugin_name")
