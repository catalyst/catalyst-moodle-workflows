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
"$@" 2>&1 | tee "$output"
status=${PIPESTATUS[0]}
elapsed=$(($(date +%s) - start))
echo "::endgroup::"

if [ "$status" -eq 0 ]; then
  result="✅ pass"
else
  result="❌ fail"
  python3 "$(dirname "$0")/static-annotate.py" "$title" "$tool" "$output" || true
  tail -n 30 "$output"
  echo "::error title=${title}::Failed with exit code ${status}"
fi
if [ -n "${GITHUB_STEP_SUMMARY:-}" ]; then
  echo "- ${result} **${title}** (${elapsed}s)" >>"$GITHUB_STEP_SUMMARY"
fi
rm -f "$output"
exit "$status"
