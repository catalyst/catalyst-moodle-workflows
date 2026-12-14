#!/usr/bin/env python3
"""Turn phplint / codechecker output into GitHub annotations and a job summary section.

Usage: static-annotate.py <title> <tool> <output-file>
"""
import os
import re
import sys

MAX_ANNOTATIONS = 10
PLUGIN_PATH = re.compile(r'/plugin/(.+)$')


def escape_data(value):
    return value.replace('%', '%25').replace('\r', '%0D').replace('\n', '%0A')


def escape_property(value):
    return escape_data(value).replace(':', '%3A').replace(',', '%2C')


def repo_relative(path):
    """Tools print the plugin as /plugin/..., as an absolute path under PLUGIN_DIR, or relative to MOODLE_DIR."""
    path = path.strip()
    match = PLUGIN_PATH.search(path)
    if match:
        return match.group(1)
    plugin_dir = os.environ.get('PLUGIN_DIR', '').rstrip('/')
    if plugin_dir and path.startswith(plugin_dir + '/'):
        return path[len(plugin_dir) + 1:]
    moodle_dir = os.environ.get('MOODLE_DIR', '').rstrip('/')
    if plugin_dir and moodle_dir and plugin_dir.startswith(moodle_dir + '/'):
        relative_plugin = plugin_dir[len(moodle_dir) + 1:] + '/'
        if path.startswith(relative_plugin):
            return path[len(relative_plugin):]
    return None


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


def parse_grunt(lines):
    """ESLint and stylelint both print a file path line followed by indented 'line:col  level  message  rule' rows."""
    found = []
    current = None
    for line in lines:
        if re.match(r'^\S.*\.(js|css|scss|less)$', line):
            current = line.strip()
            continue
        item = re.match(r'^\s+(\d+):\d+\s+(error|warning|✖|⚠)\s+(.*?)(?:\s{2,}(\S+))?\s*$', line)
        if item and current:
            level = 'ERROR' if item.group(2) in ('error', '✖') else 'WARNING'
            message = item.group(3) + (' (%s)' % item.group(4) if item.group(4) else '')
            found.append((current, int(item.group(1)), message, level))
    return found


def main():
    title, tool, path = sys.argv[1:4]
    with open(path, errors='replace') as handle:
        lines = handle.read().split('\n')

    if tool == 'phplint':
        problems = [(f, n, m, 'ERROR') for f, n, m in parse_phplint(lines)]
    elif tool == 'codechecker':
        problems = parse_codechecker(lines)
    elif tool == 'grunt':
        problems = parse_grunt(lines)
    else:
        problems = []

    # GitHub shows at most 10 annotations of each level per step, so one annotation per line keeps the useful ones.
    grouped = {}
    for filename, line, message, level in problems:
        key = (filename, line)
        if key in grouped:
            grouped[key][0].append(message)
            if level == 'ERROR':
                grouped[key][1] = 'ERROR'
        else:
            grouped[key] = [[message], level]
    # Never show a partial list: if any level would exceed the cap, skip annotations and rely on the full output below.
    levels = [level for _, level in grouped.values()]
    if levels.count('ERROR') > MAX_ANNOTATIONS or levels.count('WARNING') > MAX_ANNOTATIONS:
        grouped = {}
    emitted = 0
    for (filename, line), (messages, level) in grouped.items():
        relative = repo_relative(filename)
        kind = 'warning' if level == 'WARNING' else 'error'
        location = 'title=%s' % escape_property(title)
        if relative:
            location = 'file=%s,line=%d,%s' % (escape_property(relative), line, location)
        print('::%s %s::%s' % (kind, location, escape_data('; '.join(messages))))
        emitted += 1

    summary = os.environ.get('GITHUB_STEP_SUMMARY')
    if summary and problems:
        with open(summary, 'a') as out:
            out.write('\n<details><summary>%s: %d problem(s)</summary>\n\n' % (title, len(problems)))
            for filename, line, message, level in problems:
                out.write('- `%s:%d` %s\n' % (repo_relative(filename) or filename, line, message))
            out.write('\n</details>\n\n')

    # Non-zero when nothing could be annotated, so the caller can add a generic error instead.
    sys.exit(0 if emitted else 3)


if __name__ == '__main__':
    main()
