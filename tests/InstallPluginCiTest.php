<?php

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Runs .github/scripts/install-plugin-ci.sh against a local git repository standing in for moodle-plugin-ci.
 */
class InstallPluginCiTest extends TestCase {
    private string $workspace;
    private string $source;

    protected function setUp(): void {
        $this->workspace = sys_get_temp_dir() . '/install-plugin-ci-' . bin2hex(random_bytes(8));
        $this->source = "{$this->workspace}/source";
        mkdir("{$this->source}/src", 0777, true);
        mkdir("{$this->source}/bin");
        mkdir("{$this->source}/res");
        file_put_contents("{$this->source}/src/New.php", '<?php // new');
        file_put_contents("{$this->source}/bin/moodle-plugin-ci", '#!/usr/bin/env php');
        file_put_contents("{$this->source}/res/config.txt", 'new config');
        file_put_contents("{$this->source}/composer.json", '{}');
        file_put_contents("{$this->source}/composer.lock", 'new lock');
        $this->git('init -q -b test-ref');
        $this->git('add -A');
        $this->git('-c user.name=test -c user.email=test@example.com commit -q -m source');
    }

    protected function tearDown(): void {
        exec('rm -rf ' . escapeshellarg($this->workspace));
    }

    private function git(string $arguments): void {
        exec(sprintf('git -C %s %s 2>&1', escapeshellarg($this->source), $arguments), $output, $status);
        $this->assertSame(0, $status, implode("\n", $output));
    }

    /** A copy of moodle-plugin-ci as a snapshot image has it: older code, with its dependencies installed. */
    private function snapshot(string $lock): string {
        $dir = "{$this->workspace}/m-ci";
        mkdir("$dir/src", 0777, true);
        mkdir("$dir/bin");
        mkdir("$dir/res");
        mkdir("$dir/vendor/dep", 0777, true);
        file_put_contents("$dir/src/Old.php", '<?php // removed by the branch');
        file_put_contents("$dir/bin/moodle-plugin-ci", 'old');
        file_put_contents("$dir/vendor/dep/dep.php", '<?php // dependency');
        file_put_contents("$dir/composer.lock", $lock);
        return $dir;
    }

    private function install(array $arguments): array {
        mkdir("{$this->workspace}/runner", 0777, true);
        touch("{$this->workspace}/path");
        $command = sprintf(
            'RUNNER_TEMP=%s GITHUB_PATH=%s bash %s %s test-ref %s 2>&1',
            escapeshellarg("{$this->workspace}/runner"),
            escapeshellarg("{$this->workspace}/path"),
            escapeshellarg(__DIR__ . '/../.github/scripts/install-plugin-ci.sh'),
            escapeshellarg('file://' . $this->source),
            implode(' ', array_map('escapeshellarg', $arguments))
        );
        exec($command, $output, $status);
        return [$status, implode("\n", $output)];
    }

    public function test_overlay_replaces_the_code_and_keeps_the_dependencies(): void {
        $snapshot = $this->snapshot('new lock');

        [$status, $output] = $this->install([$snapshot]);

        $this->assertSame(0, $status, $output);
        $this->assertFileExists("$snapshot/src/New.php");
        $this->assertFileDoesNotExist("$snapshot/src/Old.php");
        $this->assertSame('#!/usr/bin/env php', file_get_contents("$snapshot/bin/moodle-plugin-ci"));
        $this->assertSame('new config', file_get_contents("$snapshot/res/config.txt"));
        $this->assertFileExists("$snapshot/vendor/dep/dep.php");
        $this->assertStringNotContainsString('::warning::', $output);
    }

    public function test_overlay_warns_when_the_dependencies_differ(): void {
        $snapshot = $this->snapshot('lock of the snapshot');

        [$status, $output] = $this->install([$snapshot]);

        $this->assertSame(0, $status, $output);
        $this->assertStringContainsString('::warning::test-ref has different dependencies', $output);
        $this->assertFileExists("$snapshot/src/New.php");
    }

    public function test_overlay_needs_an_existing_install(): void {
        mkdir("{$this->workspace}/empty");

        [$status, $output] = $this->install(["{$this->workspace}/empty"]);

        $this->assertNotSame(0, $status);
        $this->assertStringContainsString('is not an install of moodle-plugin-ci', $output);
    }

    public function test_unknown_ref_fails(): void {
        $snapshot = $this->snapshot('new lock');
        mkdir("{$this->workspace}/runner", 0777, true);
        exec(sprintf(
            'bash %s %s no-such-ref %s 2>&1',
            escapeshellarg(__DIR__ . '/../.github/scripts/install-plugin-ci.sh'),
            escapeshellarg('file://' . $this->source),
            escapeshellarg($snapshot)
        ), $output, $status);

        $this->assertNotSame(0, $status);
        $this->assertFileExists("$snapshot/src/Old.php");
    }

    public function test_install_from_scratch_adds_it_to_the_path(): void {
        // Only the overlay tests need a lock file, and the fake one is not a real lock.
        $this->git('rm -q composer.lock');
        $this->git('-c user.name=test -c user.email=test@example.com commit -q -m "no lock"');

        [$status, $output] = $this->install([]);

        $this->assertSame(0, $status, $output);
        $dir = "{$this->workspace}/runner/moodle-plugin-ci";
        $this->assertFileExists("$dir/src/New.php");
        $this->assertFileExists("$dir/vendor/autoload.php");
        $this->assertSame("$dir/bin\n", file_get_contents("{$this->workspace}/path"));
    }

    // Every job gets the branch over its snapshot copy, before the binaries are used.
    public function test_setup_action_overlays_before_using_the_binaries(): void {
        $action = Yaml::parseFile(__DIR__ . '/../.github/plugin/setup/action.yml');
        $names = array_map(fn(array $step): string => $step['name'] ?? '', $action['runs']['steps']);

        $extract = array_search('Pull snapshot Docker image and extract artifacts', $names, true);
        $overlay = array_search('Use the moodle-plugin-ci under test', $names, true);
        $path = array_search('Add moodle-plugin-ci binaries to PATH', $names, true);
        $generate = array_search('Generate plugin version and install dependencies', $names, true);
        $this->assertNotFalse($extract);
        $this->assertGreaterThan($extract, $overlay);
        $this->assertGreaterThan($overlay, $path);
        $this->assertGreaterThan($path, $generate);
        $this->assertSame('./ci/.github/plugin/install-plugin-ci', $action['runs']['steps'][$overlay]['uses']);
        $this->assertSame('${{ github.workspace }}/m-ci', $action['runs']['steps'][$overlay]['with']['overlay']);
    }

    // moodle-plugin-ci fails on a thirdpartylibs.xml that lists a vendor/ which is not there, and the plugin loads its
    // autoloader, so the checks and the tests need the dependencies.
    public function test_setup_action_installs_the_dependencies_of_a_plugin_of_composer_json(): void {
        $action = Yaml::parseFile(__DIR__ . '/../.github/plugin/setup/action.yml');
        $step = array_values(array_filter(
            $action['runs']['steps'],
            fn(array $step): bool => ($step['name'] ?? '') === 'Generate plugin version and install dependencies'
        ))[0];

        $this->assertSame("\${{ inputs.composer_source == 'true' }}", $step['if']);
        $this->assertStringContainsString('composer-build --force --vendor "$GITHUB_WORKSPACE/plugin"', $step['run']);
        // The locked ones are installed, and only when they cannot be (the exit code 3) are they resolved.
        $this->assertStringContainsString('-eq 3', $step['run']);
        $this->assertStringContainsString('composer-build --force --update-lock "$GITHUB_WORKSPACE/plugin"', $step['run']);
        $this->assertStringContainsString('exit "$status"', $step['run'], 'Any other failure fails the job.');

        $php = array_values(array_filter($action['runs']['steps'], fn(array $step): bool => str_starts_with($step['name'] ?? '', 'Setup PHP')))[0];
        $this->assertStringContainsString(' dom,', $php['with']['extensions'], 'thirdpartylibs.xml is made with it.');
    }
}
