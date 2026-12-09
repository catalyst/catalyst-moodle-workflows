#!/usr/bin/env bash
# Usage: group-run.sh <title> <command...>
# Runs a noisy command inside a collapsed log group, records how long it took in the job summary, and on failure
# re-prints the tail of its output outside the group so the error is visible without expanding anything.
set -uo pipefail

title="$1"
shift
output="$(mktemp)"

echo "::group::${title}"
start=$(date +%s)
"$@" 2>&1 | tee "$output"
status=${PIPESTATUS[0]}
elapsed=$(($(date +%s) - start))
echo "::endgroup::"

if [ -n "${GITHUB_STEP_SUMMARY:-}" ]; then
  echo "- ${title}: ${elapsed}s" >>"$GITHUB_STEP_SUMMARY"
fi
echo "${title} took ${elapsed}s"

if [ "$status" -ne 0 ]; then
  tail -n 40 "$output"
  echo "::error title=${title}::Failed with exit code ${status}"
fi
rm -f "$output"
exit "$status"
