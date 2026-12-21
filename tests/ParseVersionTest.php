<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Runs .github/actions/parse-version/script.php against a throwaway workspace and checks the generated matrix.
 */
class ParseVersionTest extends TestCase {
    private const SCRIPT_DIR = __DIR__ . '/../.github/actions/parse-version';

    // 500 and 501 are deliberately absent from the matrix.
    private const MATRIX = <<<YAML
include:
  - { moodle-branch: 'main', php: '8.4', node: '22', pgsql-ver: '17', database: 'pgsql' }
  - { moodle-branch: 'MOODLE_503_STABLE', php: '8.4', node: '22', pgsql-ver: '17', database: 'pgsql' }
  - { moodle-branch: 'MOODLE_502_STABLE', php: '8.4', node: '22', pgsql-ver: '16', database: 'pgsql' }
  - { moodle-branch: 'MOODLE_405_STABLE', php: '8.3', node: '22', pgsql-ver: '13', database: 'pgsql' }
  - { moodle-branch: 'MOODLE_401_STABLE', php: '8.0', node: '22', pgsql-ver: '12', database: 'pgsql' }
YAML;

    private string $workspace;
    private string $cacheFile;
    private bool $createdCache = false;

    protected function setUp(): void {
        $this->workspace = sys_get_temp_dir() . '/parse-version-' . bin2hex(random_bytes(4));
        mkdir("{$this->workspace}/plugin", 0777, true);
        mkdir("{$this->workspace}/ci/.github/actions/matrix", 0777, true);
        file_put_contents("{$this->workspace}/ci/.github/actions/matrix/matrix_includes.yml", self::MATRIX);

        // The script reads the Moodle updates cache from next to itself; CI downloads it, so fake it if missing.
        $this->cacheFile = self::SCRIPT_DIR . '/moodle-updates-cache.json';
        if (!file_exists($this->cacheFile)) {
            file_put_contents($this->cacheFile, json_encode(['updates' => ['core' => []]]));
            $this->createdCache = true;
        }
    }

    protected function tearDown(): void {
        if ($this->createdCache) {
            unlink($this->cacheFile);
        }
        foreach (['plugin/version.php', 'plugin/tests/behat/example.feature', 'output.txt', 'ci/.github/actions/matrix/matrix_includes.yml'] as $file) {
            @unlink("{$this->workspace}/$file");
        }
        foreach (['plugin/tests/behat', 'plugin/tests', 'plugin', 'ci/.github/actions/matrix', 'ci/.github/actions', 'ci/.github', 'ci', ''] as $dir) {
            @rmdir(rtrim("{$this->workspace}/$dir", '/'));
        }
    }

    /**
     * Runs the script for a plugin with the given $plugin->supported range and returns the tested branches, as short
     * names (e.g. '405', 'main') in sorted order.
     */
    private function branches_for_supported(int $lower, int $upper): array {
        file_put_contents(
            "{$this->workspace}/plugin/version.php",
            "<?php\n\$plugin->component = 'mod_example';\n\$plugin->supported = [$lower, $upper];\n"
        );
        $output = "{$this->workspace}/output.txt";
        $command = sprintf(
            'GITHUB_WORKSPACE=%s GITHUB_OUTPUT=%s php %s 2>&1',
            escapeshellarg($this->workspace),
            escapeshellarg($output),
            escapeshellarg(self::SCRIPT_DIR . '/script.php')
        );
        exec($command, $lines, $status);
        $this->assertSame(0, $status, implode("\n", $lines));

        preg_match('/^matrix=(.*)$/m', file_get_contents($output), $m);
        $matrix = json_decode($m[1], true);
        $branches = array_map(
            fn($branch) => preg_replace('/^MOODLE_(\d+)_STABLE$/', '$1', $branch),
            array_unique(array_column($matrix['include'], 'moodle-branch'))
        );
        sort($branches);
        return $branches;
    }

    /**
     * Each case: [$plugin->supported lower, upper, expected branches in the matrix (sorted)].
     */
    public static function supported_range_provider(): array {
        return [
            'upper range not in matrix' => [405, 500, ['405']],
            'upper range not in matrix, spanning multiple branches' => [401, 501, ['401', '405']],
            'range fully in matrix' => [405, 503, ['405', '502', '503']],
            'single version in matrix' => [502, 502, ['502']],
            'single version not in matrix' => [501, 501, []],
            'lower range not in matrix, upper range beyond all branches' => [501, 600, ['502', '503', 'main']],
            'range entirely beyond all branches' => [700, 800, ['main']],
        ];
    }

    #[DataProvider('supported_range_provider')]
    public function test_supported_range(int $lower, int $upper, array $expected): void {
        $this->assertSame($expected, $this->branches_for_supported($lower, $upper));
    }

    /**
     * Behat runs once per branch, always on PostgreSQL: the highest PHP, except the oldest branch which uses its lowest.
     */
    public function test_behat_matrix_runs_once_per_branch(): void {
        file_put_contents("{$this->workspace}/ci/.github/actions/matrix/matrix_includes.yml", <<<YAML
include:
  - { moodle-branch: 'main', php: '8.5', node: '22', pgsql-ver: '17', database: 'pgsql' }
  - { moodle-branch: 'MOODLE_503_STABLE', php: '8.4', node: '22', mariadb-ver: '11.4', database: 'mariadb' }
  - { moodle-branch: 'MOODLE_503_STABLE', php: '8.4', node: '22', pgsql-ver: '17', database: 'pgsql' }
  - { moodle-branch: 'MOODLE_503_STABLE', php: '8.3', node: '22', pgsql-ver: '17', database: 'pgsql' }
  - { moodle-branch: 'MOODLE_502_STABLE', php: '8.4', node: '22', mariadb-ver: '10.11', database: 'mariadb' }
  - { moodle-branch: 'MOODLE_502_STABLE', php: '8.4', node: '22', pgsql-ver: '16', database: 'pgsql' }
  - { moodle-branch: 'MOODLE_502_STABLE', php: '8.3', node: '22', pgsql-ver: '16', database: 'pgsql' }
  - { moodle-branch: 'MOODLE_405_STABLE', php: '8.3', node: '22', mariadb-ver: '10.6', database: 'mariadb' }
  - { moodle-branch: 'MOODLE_405_STABLE', php: '8.3', node: '22', pgsql-ver: '13', database: 'pgsql' }
  - { moodle-branch: 'MOODLE_405_STABLE', php: '8.1', node: '22', mariadb-ver: '10.6', database: 'mariadb' }
  - { moodle-branch: 'MOODLE_405_STABLE', php: '8.1', node: '22', pgsql-ver: '13', database: 'pgsql' }
YAML);
        mkdir("{$this->workspace}/plugin/tests/behat", 0777, true);
        touch("{$this->workspace}/plugin/tests/behat/example.feature");

        $behat = $this->behat_matrix_for_supported(405, 600);

        $this->assertSame(
            [
                'main php8.5 pgsql',
                'MOODLE_503_STABLE php8.4 pgsql',
                'MOODLE_502_STABLE php8.4 pgsql',
                'MOODLE_405_STABLE php8.1 pgsql',
            ],
            array_map(fn($e) => "{$e['moodle-branch']} php{$e['php']} {$e['database']}", $behat['include'])
        );
    }

    private function behat_matrix_for_supported(int $lower, int $upper): array {
        file_put_contents(
            "{$this->workspace}/plugin/version.php",
            "<?php\n\$plugin->component = 'mod_example';\n\$plugin->supported = [$lower, $upper];\n"
        );
        $output = "{$this->workspace}/output.txt";
        exec(sprintf(
            'GITHUB_WORKSPACE=%s GITHUB_OUTPUT=%s php %s 2>&1',
            escapeshellarg($this->workspace),
            escapeshellarg($output),
            escapeshellarg(self::SCRIPT_DIR . '/script.php')
        ), $lines, $status);
        $this->assertSame(0, $status, implode("\n", $lines));

        preg_match('/^behat_matrix=(.*)$/m', file_get_contents($output), $m);
        return json_decode($m[1], true);
    }
}
