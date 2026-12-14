#!/usr/bin/env bash
# Usage: static-check.sh <title> <tool> <command...>
# Runs a static check in a collapsed log group, adds a pass/fail line with timing to the job summary and, on failure,
# re-prints the full output unchanged except that each error/warning line gets a ::error::/::warning:: prefix so
# GitHub colours it in the log.
set -uo pipefail

title="$1"
tool="$2"
shift 2
output="$(mktemp)"

echo "::group::${title}"
start=$(date +%s)
# Some tools (eslint under grunt) print their own ::error lines without a usable file, so defuse them; we annotate ourselves.
"$@" 2>&1 | sed -u -E 's/^::(error|warning|notice)/[\1]/' | tee "$output"
status=${PIPESTATUS[0]}
elapsed=$(($(date +%s) - start))
echo "::endgroup::"

if [ "$status" -eq 0 ]; then
  result="✅ pass"
else
  result="❌ fail"
  awk '
    /\| ERROR   \|/ || /^(Parse|Fatal) error:/ || /^[ \t]+[0-9]+:[0-9]+[ \t]+(error|✖)[ \t]/ { level = "error"; print "::error::" $0; next }
    /\| WARNING \|/ || /^[ \t]+[0-9]+:[0-9]+[ \t]+(warning|⚠)[ \t]/ { level = "warning"; print "::warning::" $0; next }
    level != "" && /^[ \t]+\|[ \t]+\|/ { print "::" level "::" $0; next }
    { level = ""; print }
  ' "$output"
fi
if [ -n "${GITHUB_STEP_SUMMARY:-}" ]; then
  echo "- ${result} **${title}** (${elapsed}s)" >>"$GITHUB_STEP_SUMMARY"
fi
rm -f "$output"
exit "$status"
