#!/usr/bin/env bash
# Usage: static-check.sh <title> <tool> <command...>
# Runs a static check in a collapsed log group, adds a pass/fail line with timing to the job summary, turns the
# output into file/line annotations (static-annotate.py) and re-prints the tail of the output on failure so the error
# is visible without expanding the step.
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
  # GitHub caps errors at 10 per step and the runner already adds one for the exit code, so only add ours if the
  # annotator found nothing to point at.
  if ! python3 "$(dirname "$0")/static-annotate.py" "$title" "$tool" "$output"; then
    echo "::error title=${title}::Failed with exit code ${status}"
  fi
  tail -n 30 "$output"
fi
if [ -n "${GITHUB_STEP_SUMMARY:-}" ]; then
  echo "- ${result} **${title}** (${elapsed}s)" >>"$GITHUB_STEP_SUMMARY"
fi
rm -f "$output"
exit "$status"
