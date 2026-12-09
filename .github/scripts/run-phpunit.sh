#!/usr/bin/env bash
# Usage: run-phpunit.sh <title> <phpunit args...>   (run from the Moodle root)
# Runs phpunit with CI friendly output (no progress dots, colours, deprecation and warning details where the
# installed PHPUnit supports them), then turns the JUnit log into inline annotations and a job summary section.
set -uo pipefail

title="$1"
shift
script_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
junit="${RUNNER_TEMP:-/tmp}/junit-$(echo "$title" | tr -c 'a-zA-Z0-9\n' '-').xml"
rm -f "$junit"

# Older PHPUnit versions (e.g. Moodle 4.1) do not support all of these options.
help_text="$(vendor/bin/phpunit --help 2>&1 || true)"
flags=()
for flag in --colors --no-progress --display-deprecations --display-warnings; do
  if grep -q -- "$flag" <<<"$help_text"; then
    flags+=("$flag")
  fi
done
flags=("${flags[@]/--colors/--colors=always}")

echo "vendor/bin/phpunit ${flags[*]} $*"
start=$(date +%s)
vendor/bin/phpunit "${flags[@]}" --log-junit "$junit" "$@"
status=$?
echo "${title} took $(($(date +%s) - start))s (exit code ${status})"

python3 "${script_dir}/phpunit-report.py" "$title" "$junit" "$status" || true
exit "$status"
