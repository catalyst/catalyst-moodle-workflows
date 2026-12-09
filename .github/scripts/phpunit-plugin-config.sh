#!/usr/bin/env bash
# Usage: phpunit-plugin-config.sh <plugin-dir> <output-file>
# Writes a copy of Moodle's phpunit.xml (from the current dir) whose only testsuite covers the tests dirs of the
# plugin and its subplugins, so they all run in a single phpunit invocation and Moodle's bootstrap is paid once.
set -euo pipefail

plugin_dir="$1"
output="$2"
script_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

"${script_dir}/phpunit-test-dirs.sh" "${plugin_dir}" | python3 -c '
import re, sys
dirs = [line.strip() for line in sys.stdin if line.strip()]
if not dirs:
    sys.exit("No tests directories found")
suite = "<testsuites>\n    <testsuite name=\"plugin_ci\">\n"
for d in dirs:
    suite += "      <directory suffix=\"_test.php\">%s</directory>\n" % d
suite += "    </testsuite>\n  </testsuites>"
xml = open("phpunit.xml").read()
xml = re.sub(r"<testsuites>.*?</testsuites>", lambda m: suite, xml, count=1, flags=re.S)
open(sys.argv[1], "w").write(xml)
' "${output}"
