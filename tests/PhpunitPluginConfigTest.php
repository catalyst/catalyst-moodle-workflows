<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

class PhpunitPluginConfigTest extends TestCase {
    private string $workspace;
    private string $plugin;
    private array $steps;

    protected function setUp(): void {
        $this->workspace = sys_get_temp_dir() . '/phpunit-config-' . bin2hex(random_bytes(8));
        $this->plugin = $this->workspace . '/moodle/local/example';
        mkdir($this->plugin, 0777, true);
        mkdir($this->workspace . '/ci/.github/scripts', 0777, true);
        file_put_contents($this->plugin . '/version.php', "<?php\n\$plugin->component = 'local_example';\n");
        file_put_contents($this->workspace . '/moodle/phpunit.xml.dist', <<<'XML'
<phpunit>
  <testsuites>
    <testsuite name="core_privacy_testsuite"><directory>core/tests</directory></testsuite>
    <!--@plugin_suites_start@--><!--@plugin_suites_end@-->
  </testsuites>
</phpunit>
XML);
        foreach (['phpunit-plugin-config.sh', 'phpunit-test-dirs.sh'] as $script) {
            $destination = $this->workspace . '/ci/.github/scripts/' . $script;
            copy(__DIR__ . '/../.github/scripts/' . $script, $destination);
            chmod($destination, 0755);
        }
        $runner = $this->workspace . '/ci/.github/scripts/run-phpunit.sh';
        file_put_contents($runner, "#!/usr/bin/env bash\nprintf '%s\\n' \"\$*\" >> \"\$PHPUNIT_CALLS\"\n");
        chmod($runner, 0755);
        $workflow = Yaml::parseFile(__DIR__ . '/../.github/workflows/ci.yml');
        foreach ($workflow['jobs']['phpunit']['steps'] as $step) {
            if (isset($step['name'], $step['run'])) {
                $this->steps[$step['name']] = $step['run'];
            }
        }
    }

    protected function tearDown(): void {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->workspace, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->workspace);
    }

    private function runStep(string $name, ?string $plugin = null): array {
        $command = sprintf(
            'cd %s && GITHUB_WORKSPACE=%s PLUGIN_DIR=%s PHPUNIT_CALLS=%s bash -e -o pipefail -c %s 2>&1',
            escapeshellarg($this->workspace . '/moodle'),
            escapeshellarg($this->workspace),
            escapeshellarg($plugin ?? $this->plugin),
            escapeshellarg($this->workspace . '/calls'),
            escapeshellarg($this->steps[$name])
        );
        exec($command, $output, $status);
        return [$status, implode("\n", $output)];
    }

    public static function directories(): array {
        return [
            'no tests' => [false, false],
            'plugin tests only' => [true, false],
            'subplugin tests only' => [false, true],
            'plugin and subplugin tests' => [true, true],
        ];
    }

    #[DataProvider('directories')]
    public function test_plugin_and_privacy_steps(bool $mainTests, bool $subpluginTests): void {
        if ($mainTests) {
            mkdir($this->plugin . '/tests');
        }
        if ($subpluginTests) {
            mkdir($this->plugin . '/sub/example/tests', 0777, true);
            file_put_contents($this->plugin . '/sub/example/version.php', '<?php');
        }

        [$status, $output] = $this->runStep('Run plugin unit tests');
        $this->assertSame(0, $status, $output);
        $config = file_get_contents($this->workspace . '/moodle/phpunit-ci.xml');
        $this->assertStringContainsString('core_privacy_testsuite', $config);
        if ($mainTests || $subpluginTests) {
            $this->assertStringContainsString('name="plugin_ci"', $config);
            $this->assertStringContainsString('Plugin unit tests --configuration phpunit-ci.xml --testsuite plugin_ci', file_get_contents($this->workspace . '/calls'));
        } else {
            $this->assertStringNotContainsString('name="plugin_ci"', $config);
            $this->assertStringContainsString('skipping plugin unit tests', $output);
            $this->assertFileDoesNotExist($this->workspace . '/calls');
        }
        if ($mainTests) {
            $this->assertStringContainsString($this->plugin . '/tests</directory>', $config);
        }
        if ($subpluginTests) {
            $this->assertStringContainsString($this->plugin . '/sub/example/tests</directory>', $config);
        }

        [$status, $output] = $this->runStep('Run privacy unit tests');
        $this->assertSame(0, $status, $output);
        $this->assertStringContainsString('Privacy unit tests --configuration phpunit-ci.xml', file_get_contents($this->workspace . '/calls'));
    }

    public function test_missing_plugin_directory_fails(): void {
        [$status, $output] = $this->runStep('Run plugin unit tests', $this->plugin . '/missing');
        $this->assertNotSame(0, $status, $output);
        $this->assertStringContainsString('No such file or directory', $output);
        $this->assertFileDoesNotExist($this->workspace . '/calls');
    }

    public function test_core_suite_runs_without_plugin_tests(): void {
        mkdir($this->workspace . '/moodle/core/tests', 0777, true);
        file_put_contents($this->workspace . '/moodle/core/tests/ExampleTest.php', <<<'PHP'
<?php
class ExampleTest extends \PHPUnit\Framework\TestCase {
    public function test_core(): void {
        $this->assertTrue(true);
    }
}
PHP);
        [$status, $output] = $this->runStep('Run plugin unit tests');
        $this->assertSame(0, $status, $output);
        $command = sprintf(
            'cd %s && %s %s --configuration phpunit-ci.xml --testsuite core_privacy_testsuite 2>&1',
            escapeshellarg($this->workspace . '/moodle'),
            escapeshellarg(PHP_BINARY),
            escapeshellarg(realpath(__DIR__ . '/../vendor/bin/phpunit'))
        );
        exec($command, $lines, $status);
        $this->assertSame(0, $status, implode("\n", $lines));
        $this->assertStringContainsString('OK (1 test, 1 assertion)', implode("\n", $lines));
    }
}
