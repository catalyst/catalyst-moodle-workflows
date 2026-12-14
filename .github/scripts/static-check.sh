#!/usr/bin/env bash
# Usage: static-check.sh <title> <tool> <command...>
# Runs a static check, streaming its output unchanged except that each error/warning line gets a ::error::/::warning::
# prefix so GitHub colours it in the log, and adds a pass/fail line with timing to the job summary. There is no
# collapsed group, so every problem is visible in the step log without expanding anything.
set -uo pipefail

title="$1"
shift 2

start=$(date +%s)
# Some tools (eslint under grunt) print their own ::error lines without a usable file, so defuse them first.
"$@" 2>&1 | sed -u -E 's/^::(error|warning|notice)/[\1]/' | awk '
  /\| ERROR   \|/ || /^(Parse|Fatal) error:/ || /^[ \t]+[0-9]+:[0-9]+[ \t]+(error|✖)[ \t]/ { level = "error"; print "::error::" $0; fflush(); next }
  /\| WARNING \|/ || /^[ \t]+[0-9]+:[0-9]+[ \t]+(warning|⚠)[ \t]/ { level = "warning"; print "::warning::" $0; fflush(); next }
  level != "" && /^[ \t]+\|[ \t]+\|/ { print "::" level "::" $0; fflush(); next }
  { level = ""; print; fflush() }
'
status=${PIPESTATUS[0]}
elapsed=$(($(date +%s) - start))

if [ "$status" -eq 0 ]; then
  result="✅ pass"
else
  result="❌ fail"
fi
if [ -n "${GITHUB_STEP_SUMMARY:-}" ]; then
  echo "- ${result} **${title}** (${elapsed}s)" >>"$GITHUB_STEP_SUMMARY"
fi
exit "$status"
