#!/usr/bin/env python3
"""Turn a PHPUnit JUnit log into GitHub annotations and a job summary section.

Usage: phpunit-report.py <title> <junit.xml> <phpunit-exit-code>
"""
import os
import re
import sys
import xml.etree.ElementTree as ET

MAX_ANNOTATIONS = 40
MAX_SUMMARY_FAILURES = 20


def escape_data(value):
    return value.replace('%', '%25').replace('\r', '%0D').replace('\n', '%0A')


def escape_property(value):
    return escape_data(value).replace(':', '%3A').replace(',', '%2C')


def repo_relative(path):
    """Plugin files are relative to the plugin repo root; anything else cannot be annotated."""
    plugin_dir = os.environ.get('PLUGIN_DIR', '').rstrip('/')
    if plugin_dir and path.startswith(plugin_dir + '/'):
        return path[len(plugin_dir) + 1:]
    return None


def first_message(case, child):
    """PHPUnit repeats the test name on the first line of the detail, so use the first line after it."""
    lines = [line.strip() for line in (child.text or '').strip().split('\n') if line.strip()]
    name = '%s::%s' % (case.get('class') or case.get('classname') or '', case.get('name'))
    lines = [line for line in lines if line != name]
    return (child.get('message') or (lines[0] if lines else '') or child.tag).strip()


def failing_location(case, detail):
    """The line that actually failed, from the stack trace, rather than the test method declaration."""
    plugin_dir = os.environ.get('PLUGIN_DIR', '').rstrip('/')
    if plugin_dir:
        match = re.search(re.escape(plugin_dir) + r'/(\S+?):(\d+)', detail)
        if match:
            return match.group(1), match.group(2)
    relative = repo_relative(case.get('file') or '')
    return relative, case.get('line')


def collect(root):
    totals = {'tests': 0, 'assertions': 0, 'failures': 0, 'errors': 0, 'skipped': 0, 'time': 0.0}
    for suite in root.iter('testsuite'):
        if any(child.tag == 'testsuite' for child in suite):
            continue
        for key in ('tests', 'assertions', 'failures', 'errors', 'skipped'):
            totals[key] += int(suite.get(key, 0) or 0)
        totals['time'] += float(suite.get('time', 0) or 0)
    problems = []
    for case in root.iter('testcase'):
        for child in case:
            if child.tag in ('failure', 'error', 'warning', 'skipped'):
                problems.append((child.tag, case, child))
    return totals, problems


def annotate(problems):
    for kind, case, child in problems[:MAX_ANNOTATIONS]:
        name = '%s::%s' % (case.get('class') or case.get('classname') or '', case.get('name'))
        detail = (child.text or '').strip()
        message = first_message(case, child)
        command = {'failure': 'error', 'error': 'error', 'warning': 'warning', 'skipped': 'notice'}[kind]
        properties = ['title=%s' % escape_property('%s: %s' % (kind, name))]
        relative, line = failing_location(case, detail)
        if relative:
            properties.append('file=%s' % escape_property(relative))
            if line:
                properties.append('line=%s' % line)
        body = detail if kind != 'skipped' and detail else message
        print('::%s %s::%s' % (command, ','.join(properties), escape_data(body[:2000])))
    if len(problems) > MAX_ANNOTATIONS:
        print('::warning::%d more problems not annotated' % (len(problems) - MAX_ANNOTATIONS))


def summarise(title, totals, problems, status):
    path = os.environ.get('GITHUB_STEP_SUMMARY')
    if not path:
        return
    icon = ':white_check_mark:' if status == 0 else ':x:'
    lines = ['### %s %s' % (icon, title), '',
             '| Tests | Assertions | Failures | Errors | Skipped | Time |',
             '|---:|---:|---:|---:|---:|---:|',
             '| %(tests)d | %(assertions)d | %(failures)d | %(errors)d | %(skipped)d | %(time).1fs |' % totals, '']
    failing = [p for p in problems if p[0] in ('failure', 'error', 'warning')]
    for kind, case, child in failing[:MAX_SUMMARY_FAILURES]:
        message = first_message(case, child)
        lines.append('- **%s** `%s::%s` %s' % (kind, case.get('class') or '', case.get('name'), message[:200]))
    if len(failing) > MAX_SUMMARY_FAILURES:
        lines.append('- ... and %d more' % (len(failing) - MAX_SUMMARY_FAILURES))
    lines.append('')
    with open(path, 'a') as handle:
        handle.write('\n'.join(lines) + '\n')


def main():
    title, junit, status = sys.argv[1], sys.argv[2], int(sys.argv[3])
    if not os.path.exists(junit):
        print('::error title=%s::PHPUnit did not write a JUnit log (exit code %d)' % (escape_property(title), status))
        return
    try:
        root = ET.parse(junit).getroot()
    except ET.ParseError as error:
        print('::error title=%s::Could not parse the JUnit log: %s' % (escape_property(title), escape_data(str(error))))
        return
    totals, problems = collect(root)
    annotate(problems)
    summarise(title, totals, problems, status)


if __name__ == '__main__':
    main()
