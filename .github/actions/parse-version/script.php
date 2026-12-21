<?php

require __DIR__ . '../../../../vendor/autoload.php';

use Symfony\Component\Yaml\Yaml;

/**
 * Outputs a value and binds it to a name provided.
 *
 * Note that arrays/objects should be JSON encoded, and read via the fromJson
 * method as described here:
 * https://docs.github.com/en/actions/learn-github-actions/expressions#fromjson
 *
 * @param     string $name name of the output
 * @param     string $value value of the output - preferably JSON encoded if its an object/array
 * @author    Kevin Pham <kevinpham@catalyst-au.net>
 * @copyright Catalyst IT, 2022
 */
function output(string $name, string $value) {
    echo PHP_EOL;
    $outputfile = getenv('GITHUB_OUTPUT');
    if (false !== $outputfile) {
        file_put_contents($outputfile, "{$name}={$value}\n", FILE_APPEND);
        echo PHP_EOL;
    }
    echo "Setting output.. $name = $value";
    echo PHP_EOL;
}

// Greet the user.
echo "Hello from PHP!";
$workspace = $_SERVER['GITHUB_WORKSPACE'] ?? '';

// This check is only possible with the version.php file, so end early if it doesn't exist.
$versionFilePath = "$workspace/plugin/version.php";
if (!file_exists($versionFilePath)) {
    echo "version.php does not exist";
    exit(1);
}

// Some moodle constants to prevent errors when trying to require the version.php file.
define('MOODLE_INTERNAL', 1);
/** Software maturity level - internals can be tested using white box techniques. */
define('MATURITY_ALPHA',    50);
/** Software maturity level - feature complete, ready for preview and testing. */
define('MATURITY_BETA',     100);
/** Software maturity level - tested, will be released unless there are fatal bugs. */
define('MATURITY_RC',       150);
/** Software maturity level - ready for production deployment. */
define('MATURITY_STABLE',   200);
/** Any version - special value that can be used in $plugin->dependencies in version.php files. */
define('ANY_VERSION', 'any');

$plugin = new \stdClass();
require_once($versionFilePath);

// All supported matrix includes:
$matrixYaml = file_get_contents("$workspace/ci/.github/actions/matrix/matrix_includes.yml");
$matrix = Yaml::parse($matrixYaml);

// Version breakpoints are sourced from:
// https://download.moodle.org/api/1.3/updates.php?format=json&version=0.0&branch=$lowestSupportedBranch
//
// The response is cached weekly in moodle-updates-cache.json (committed to this repo and refreshed
// by the refresh-moodle-updates-cache workflow) to avoid hammering the flaky upstream API.
$cacheFile = __DIR__ . '/moodle-updates-cache.json';
if (!file_exists($cacheFile)) {
    echo "::error::Moodle updates cache file not found: $cacheFile — run the 'Refresh Moodle updates cache' workflow manually at https://github.com/catalyst/catalyst-moodle-workflows/actions/workflows/refresh-moodle-updates-cache.yml\n";
    exit(1);
}
$updatesJson = file_get_contents($cacheFile);
$updates = json_decode($updatesJson, true);
if (json_last_error() !== JSON_ERROR_NONE) {
    fwrite(STDERR, "Error: Failed to parse Moodle updates JSON: " . json_last_error_msg() . "\n");
    exit(1);
}
$updates = $updates['updates']['core'] ?? [];


// Helper to normalize container name
function container_image_name($moodle_branch, $php) {
    $repo = 'catalyst-moodle-workflows-'
        . str_replace('_', '-', strtolower($moodle_branch))
        . '-'
        . str_replace('_', '-', strtolower($php));
    return "ghcr.io/catalyst/$repo:latest";
}

// Read env var to see if we should run mssql.
$enableMssql = !empty($_SERVER['enable_mssql']) && $_SERVER['enable_mssql'] !== 'false';
$testDatabases = preg_split('/\s+/', trim($_SERVER['test_databases'] ?? ''), -1, PREG_SPLIT_NO_EMPTY);

//Resolve versions. See `tests/ParseVersionTest.php` for a hard-coded example of how the supported versions are determined.
$supportedVersions = null;
$supportedIncludesMain = false;
if (!empty($plugin->supported)) {
    [$lower, $upper] = array_map('intval', $plugin->supported);
    $stableVersions = [];
    foreach ($matrix['include'] as $row) {
        if (isset($row) && preg_match('/^MOODLE_(\d+)_STABLE$/', $row['moodle-branch'], $m)) {
            $stableVersions[(int) $m[1]] = true;
        }
    }
    $stableVersions = array_keys($stableVersions);

    $supportedVersions = array_values(array_filter($stableVersions, fn($v) => $lower <= $v && $v <= $upper));
    $supportedIncludesMain = $stableVersions === [] || $upper > max($stableVersions);
}

$preparedMatrix = array_filter($matrix['include'], function($entry) use($plugin, $updates, $matrix, $enableMssql, $testDatabases, $supportedVersions, $supportedIncludesMain) {

    if (!isset($entry)) {
        return false;
    }
    if (($entry['database'] ?? '') === 'mssql' && !$enableMssql) {
        return false;
    }
    if ($testDatabases !== [] && !in_array($entry['database'] ?? '', $testDatabases, true)) {
        return false;
    }

    // Regex and replacement templates - Partially generated from https://regex101.com/
    $re = '/MOODLE_(.*)_STABLE/m';
    $subst = '$1';
    $coreVersion = preg_replace(
        $re,
        $subst,
        $entry['moodle-branch'],
    );
    $disable_main = !empty($_SERVER['disable_master']) || !empty($_SERVER['disable_main']);

    // Check that the php version for the workflow is higher than the minimum set by the option.
    if (isset($_SERVER['min_php']) && $_SERVER['min_php'] > $entry['php']) {
        return false;
    }

    // Use the 'moodle_branches' supplied in the 'with:' options to specify the branches of Moodle that would be included in the test.
    // Example: MOODLE_35_STABLE MOODLE_36_STABLE
    // Note: They are space separated.
    if (!empty($_SERVER['filter'])) {
        $filter = $_SERVER['filter'];
        $filter = preg_split('/\s+/', $filter);
        // Otherwise if not defined, it should check if the 'filter' variable has been provided, and use the matching versions there instead.
        if (in_array($entry['moodle-branch'], $filter)) {
            return true;
        }

        // If they are NOT specified, do NOT run those branches in tests.
        return false;
    }

    // Determine whether or not to include the main/dev branch.
    if ($entry['moodle-branch'] === 'main' && $disable_main) {
        return false;
    }

    // If a fixed support range is set, use the branches resolved from it above.
    if ($supportedVersions !== null) {
        if ($entry['moodle-branch'] === 'main') {
            return $supportedIncludesMain;
        }
        return in_array((int) $coreVersion, $supportedVersions, true);
    }

    // If that hasn't been provided either, it should fallback and do a
    // requirement check on the version itself. Noting that this is probably the
    // worst option as it may need to go all the way down to version 3.3 to
    // support Totara and is probably wrong, as it also assumes the range is
    // open e.g. 35+
    if (!empty($plugin->requires)) {
        // Notes:
        // - $plugin->requires = lowest version supported
        // - Use $plugin->requires to ensure the version checked (matching based
        // on regex) is higher than the lowest supported, if so, include it in
        // the matrix.
        foreach ($updates as $apiVersion) {
            $branchValue = str_replace('.', '', $apiVersion['branch']);
            $branch = "MOODLE_{$branchValue}_STABLE";
            if ($entry['moodle-branch'] === $branch && $plugin->requires <= $apiVersion['version']) {
                return true;
            }
        }
    }

    return false;
});

// Fail when an explicit database filter leaves no matrix entries,
// rather than silently skipping the test jobs.
if ($testDatabases !== [] && $preparedMatrix === []) {
    fwrite(STDERR, "No CI matrix entries match test_databases and the other filters.\n");
    exit(1);
}

// Add container image name and short branch name to each entry
$finalMatrix = array_map(function($entry) {
    $entry['container'] = container_image_name($entry['moodle-branch'], $entry['php']);
    $entry['moodle-branch-short'] = preg_replace('/MOODLE_(.*)_STABLE/', '$1', $entry['moodle-branch']);
    return $entry;
}, array_values($preparedMatrix));

$jsonMatrix = json_encode(['include' => $finalMatrix], JSON_UNESCAPED_SLASHES);
output('matrix', $jsonMatrix);

// When behat or phpunit is disabled, output an empty matrix so no jobs appear in the UI at all.
$disableBehat = !empty($_SERVER['disable_behat']) && $_SERVER['disable_behat'] !== 'false';

// Auto-detect: if disable_behat was not explicitly set, check whether the plugin
// actually contains any Behat feature files. If none are found, skip the matrix.
if (!$disableBehat) {
    $featureFiles = glob("$workspace/plugin/tests/behat/*.feature");
    if (empty($featureFiles)) {
        echo "No Behat feature files found in tests/behat/ — skipping behat matrix automatically." . PHP_EOL;
        $disableBehat = true;
    }
}

// Behat is slow and its scenarios should not depend on the database or PHP version (that is what PHPUnit is for), so
// run it once per branch rather than for every PHP and database combination. Each branch uses PostgreSQL (the quickest
// to set up) and its highest PHP, except the oldest branch which uses its lowest PHP to cover the other end.
function behat_entries(array $entries): array {
    $byBranch = [];
    foreach ($entries as $entry) {
        $byBranch[$entry['moodle-branch']][] = $entry;
    }
    $oldest = null;
    foreach (array_keys($byBranch) as $branch) {
        if ($branch !== 'main' && ($oldest === null || strnatcmp($branch, $oldest) < 0)) {
            $oldest = $branch;
        }
    }

    $selected = [];
    foreach ($byBranch as $branch => $candidates) {
        $pgsql = array_values(array_filter($candidates, fn($e) => ($e['database'] ?? '') === 'pgsql'));
        $candidates = $pgsql ?: $candidates;
        usort($candidates, fn($x, $y) => version_compare($x['php'], $y['php']));
        $selected[] = $branch === $oldest ? reset($candidates) : end($candidates);
    }
    return $selected;
}

$behatMatrix = $disableBehat
    ? json_encode(['include' => []], JSON_UNESCAPED_SLASHES)
    : json_encode(['include' => behat_entries($finalMatrix)], JSON_UNESCAPED_SLASHES);
output('behat_matrix', $behatMatrix);

$disablePhpunit = !empty($_SERVER['disable_phpunit']) && $_SERVER['disable_phpunit'] !== 'false';
$phpunitMatrix = $disablePhpunit ? json_encode(['include' => []], JSON_UNESCAPED_SLASHES) : $jsonMatrix;
output('phpunit_matrix', $phpunitMatrix);

// Output the component / plugin name (which would be useful e.g. for a release)
output('component', $plugin->component);


// Output the highest available moodle branch in this set, which will be used to
// determine whether or not various tests/tasks will run, such as grunt.
$highestMoodleBranch = reset($preparedMatrix)['moodle-branch'] ?? '';
output('highest_moodle_branch', $highestMoodleBranch);

// Find the highest PHP and Node.js versions for the highest moodle branch
$phpVersions = [];
$nodeVersions = [];
foreach ($finalMatrix as $entry) {
    if ($entry['moodle-branch'] === $highestMoodleBranch) {
        $phpVersions[] = $entry['php'];
        if (isset($entry['node'])) {
            $nodeVersions[] = $entry['node'];
        }
    }
}
if (!empty($phpVersions)) {
    // Use version_compare to find the highest and lowest PHP version
    usort($phpVersions, 'version_compare');
    $highestPhp = end($phpVersions);
    output('highest_php', $highestPhp);
    // Find the container and node for this combo.
    // Prefer the pgsql entry when present so latest_pgsql_ver is reliably populated.
    $foundNode = '';
    $foundPgsqlVer = '';
    foreach ($finalMatrix as $entry) {
        if ($entry['moodle-branch'] === $highestMoodleBranch && $entry['php'] === $highestPhp) {
            output('latest_container', $entry['container']);
            if (isset($entry['node'])) {
                $foundNode = $entry['node'];
            }
            if (($entry['database'] ?? '') === 'pgsql' && isset($entry['pgsql-ver'])) {
                $foundPgsqlVer = $entry['pgsql-ver'];
                break;
            }
        }
    }

    // If no exact highest-php pgsql entry was found, fallback to any pgsql for the highest branch.
    if ($foundPgsqlVer === '') {
        foreach ($finalMatrix as $entry) {
            if ($entry['moodle-branch'] === $highestMoodleBranch && ($entry['database'] ?? '') === 'pgsql' && isset($entry['pgsql-ver'])) {
                $foundPgsqlVer = $entry['pgsql-ver'];
                break;
            }
        }
    }

    output('latest_pgsql_ver', $foundPgsqlVer);

    // If node version not found above, fallback to highest node version
    if (!$foundNode && !empty($nodeVersions)) {
        usort($nodeVersions, 'version_compare');
        $foundNode = end($nodeVersions);
    }
    output('highest_node', $foundNode);
} else {
    output('latest_container', '');
    output('latest_pgsql_ver', '');
    output('highest_php', '');
    output('highest_node', '');
}

// Find the lowest PHP version across all matrix entries (used for PHPCompatibility checks).
$allPhpVersions = array_column($finalMatrix, 'php');
if (!empty($allPhpVersions)) {
    usort($allPhpVersions, 'version_compare');
    output('lowest_php', reset($allPhpVersions));
} else {
    output('lowest_php', '');
}
