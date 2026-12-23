<?php
// Usage: php release-info.php <plugin-dir> [--composer-source]
// Prints "<component> <version> <tag> <folder>" of the plugin that is released, on one line. The folder is the one the
// plugin is in, in its ZIP.
//
// A plugin that is defined by its composer.json (--composer-source) has them in it, and its tag is v<composer version>.
// Any other plugin has them in its version.php, and its tag is v<$plugin->version>.

if ($argc < 2 || $argc > 3 || ($argc === 3 && $argv[2] !== '--composer-source')) {
    fwrite(STDERR, "Usage: php release-info.php <plugin-dir> [--composer-source]\n");
    exit(1);
}

$dir = rtrim($argv[1], '/');

if ($argc === 3) {
    $composer = json_decode((string) @file_get_contents("$dir/composer.json"), true);
    $type = is_array($composer) ? ($composer['type'] ?? '') : '';
    $name = is_array($composer) ? ($composer['extra']['installer-name'] ?? '') : '';
    $version = is_array($composer) ? ($composer['version'] ?? '') : '';
    if (!preg_match('/^moodle-([a-z][a-z0-9_]*)$/D', $type, $m) || !preg_match('/^[a-z][a-z0-9_]*$/D', $name)
        || !preg_match('/^\d{8}\.\d{1,2}(\.\d{1,2})?$/D', $version)) {
        fwrite(STDERR, "composer.json needs a Moodle type, extra.installer-name and a YYYYMMDD.XX[.YY] version.\n");
        exit(1);
    }
    echo "{$m[1]}_{$name} {$version} v{$version} {$name}\n";
    exit(0);
}

$code = (string) @file_get_contents("$dir/version.php");
if (!preg_match('/^\s*\$plugin->component\s*=\s*[\'"]([a-z][a-z0-9]*)_([a-z][a-z0-9_]*)[\'"]\s*;/m', $code, $component)
    || !preg_match('/^\s*\$plugin->version\s*=\s*(\d{10})\s*;/m', $code, $version)) {
    fwrite(STDERR, "version.php needs a \$plugin->component and a \$plugin->version of 10 digits.\n");
    exit(1);
}
echo "{$component[1]}_{$component[2]} {$version[1]} v{$version[1]} {$component[2]}\n";
