#!/usr/bin/env bash
# Usage: phpunit-plugin-config.sh <plugin-dir> <output-file>
# Run from the Moodle root. Builds a phpunit config from phpunit.xml.dist, equivalent to what util.php --buildconfig
# generates (which is slow as it scans every plugin), but with the plugin suites replaced by a single suite covering
# the tests dirs of the plugin and its subplugins. The core suites (e.g. core_privacy_testsuite) are kept.
# Prints true if plugin test directories were found, otherwise false.
set -euo pipefail

plugin_dir="$1"
output="$2"
script_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

"${script_dir}/phpunit-test-dirs.sh" "${plugin_dir}" | python3 -c '
import os, random, re, sys
dirs = [line.strip() for line in sys.stdin if line.strip()]
suite = ""
if dirs:
    suite = "    <testsuite name=\"plugin_ci\">\n"
    for d in dirs:
        suite += "      <directory suffix=\"_test.php\">%s</directory>\n" % d
    suite += "    </testsuite>\n"
xml = open("phpunit.xml.dist").read()
xml = re.sub(r"<!--@plugin_suites_start@-->.*<!--@plugin_suites_end@-->", lambda m: suite, xml, count=1, flags=re.S)
xml = xml.replace("<!--@coveragelist@-->", "")
xml = xml.replace("<const name=\"PHPUNIT_SEQUENCE_START\" value=\"\"/>", "<const name=\"PHPUNIT_SEQUENCE_START\" value=\"%d\"/>" % (100000 + random.randint(0, 99) * 1000))
xml = xml.replace("@root@", os.getcwd() + "/")
open(sys.argv[1], "w").write(xml)
print("true" if dirs else "false")
' "${output}"
