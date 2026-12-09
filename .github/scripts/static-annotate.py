#!/usr/bin/env python3
"""Turn phplint / codechecker output into GitHub annotations and a job summary section.

Usage: static-annotate.py <title> <tool> <output-file>
"""
import os
import re
import sys

MAX_ANNOTATIONS = 40
MAX_SUMMARY_LINES = 25
PLUGIN_PATH = re.compile(r'/plugin/(.+)$')


def escape_data(value):
    return value.replace('%', '%25').replace('\r', '%0D').replace('\n', '%0A')


def escape_property(value):
    return escape_data(value).replace(':', '%3A').replace(',', '%2C')


def repo_relative(path):
    match = PLUGIN_PATH.search(path.strip())
    return match.group(1) if match else None


def parse_phplint(lines):
    found = []
    for i, line in enumerate(lines):
        match = re.match(r'^(?:Parse|Fatal) error: (\S+):(\d+)', line)
        if match:
            message = next((l for l in reversed(lines[i + 1:i + 12]) if l.strip() and not l.startswith('##') and not re.match(r'^\s*>?\s*\d+\|', l)), 'Syntax error')
            found.append((match.group(1), int(match.group(2)), message.strip()))
    return found


def parse_codechecker(lines):
    found = []
    current = None
    entry = None
    for line in lines:
        file_match = re.match(r'^FILE: (.+)$', line)
        if file_match:
            current = file_match.group(1)
            entry = None
            continue
        item = re.match(r'^\s*(\d+) \| (ERROR|WARNING) \| (?:\[.\] )?(.*)$', line)
        if item and current:
            entry = [current, int(item.group(1)), item.group(3).strip(), item.group(2)]
            found.append(entry)
        elif entry and re.match(r'^\s+\| +\| +(.*)$', line):
            entry[2] += ' ' + re.match(r'^\s+\| +\| +(.*)$', line).group(1).strip()
    return [tuple(e) if len(e) == 4 else tuple(e) + ('ERROR',) for e in found]


def main():
    title, tool, path = sys.argv[1:4]
    with open(path, errors='replace') as handle:
        lines = handle.read().split('\n')

    if tool == 'phplint':
        problems = [(f, n, m, 'ERROR') for f, n, m in parse_phplint(lines)]
    elif tool == 'codechecker':
        problems = parse_codechecker(lines)
    else:
        problems = []

    for filename, line, message, level in problems[:MAX_ANNOTATIONS]:
        relative = repo_relative(filename)
        kind = 'warning' if level == 'WARNING' else 'error'
        location = 'title=%s' % escape_property(title)
        if relative:
            location = 'file=%s,line=%d,%s' % (escape_property(relative), line, location)
        print('::%s %s::%s' % (kind, location, escape_data(message)))

    summary = os.environ.get('GITHUB_STEP_SUMMARY')
    if summary and problems:
        with open(summary, 'a') as out:
            out.write('\n<details><summary>%s: %d problem(s)</summary>\n\n' % (title, len(problems)))
            for filename, line, message, level in problems[:MAX_SUMMARY_LINES]:
                out.write('- `%s:%d` %s\n' % (repo_relative(filename) or filename, line, message))
            if len(problems) > MAX_SUMMARY_LINES:
                out.write('- … and %d more\n' % (len(problems) - MAX_SUMMARY_LINES))
            out.write('\n</details>\n\n')


if __name__ == '__main__':
    main()
