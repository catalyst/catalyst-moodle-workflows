<?php

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * The conversion itself is moodle-plugin-ci's composer-build command, which has its own tests. These cover how this
 * repository uses it: the script that builds the two releases, and the workflow wiring.
 */
class ComposerArtifactsTest extends TestCase {
    private string $workspace;

    protected function setUp(): void {
        $this->workspace = sys_get_temp_dir() . '/composer-artifacts-' . bin2hex(random_bytes(8));
        mkdir("{$this->workspace}/bin", 0777, true);
        mkdir("{$this->workspace}/plugin/.git", 0777, true);
        mkdir("{$this->workspace}/plugin/vendor", 0777, true);

        // Stands in for moodle-plugin-ci: logs its arguments, and does what clean and composer-build would.
        file_put_contents("{$this->workspace}/bin/moodle-plugin-ci", <<<'SH'
#!/usr/bin/env bash
set -euo pipefail
echo "$*" >> "$CALLS"
if [ "$1" = clean ]; then
    rm -rf "$2/.github" "$2/.gitignore"
    exit 0
fi
[ "$1" = composer-build ]
if [ "$2" = --vendor ]; then
    dir="$3"
    mkdir -p "$dir/vendor"
    echo lock > "$dir/composer.lock"
    echo libs > "$dir/thirdpartylibs.xml"
else
    dir="$2"
    echo '<?php // generated' > "$dir/version.php"
fi
SH);
        chmod("{$this->workspace}/bin/moodle-plugin-ci", 0755);

        file_put_contents("{$this->workspace}/plugin/composer.json", json_encode(['extra' => ['installer-name' => 'cms']]));
        file_put_contents("{$this->workspace}/plugin/.git/config", 'not for release');
        file_put_contents("{$this->workspace}/plugin/vendor/old.txt", 'old dependency');
        file_put_contents("{$this->workspace}/plugin/composer.lock", 'obsolete lock');
        file_put_contents("{$this->workspace}/plugin/.hidden", 'included');
        mkdir("{$this->workspace}/plugin/.github");
        file_put_contents("{$this->workspace}/plugin/.github/ci.yml", 'development file');
        file_put_contents("{$this->workspace}/plugin/.gitignore", 'development file');
    }

    protected function tearDown(): void {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->workspace, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->workspace);
    }

    private function build(): array {
        $command = sprintf(
            'PATH=%s:$PATH CALLS=%s bash %s %s %s 2>&1',
            escapeshellarg("{$this->workspace}/bin"),
            escapeshellarg("{$this->workspace}/calls"),
            escapeshellarg(__DIR__ . '/../.github/scripts/build-composer-artifacts.sh'),
            escapeshellarg("{$this->workspace}/plugin"),
            escapeshellarg("{$this->workspace}/output")
        );
        exec($command, $output, $status);
        return [$status, implode("\n", $output)];
    }

    public function test_builds_both_releases_without_modifying_source(): void {
        [$status, $output] = $this->build();
        $this->assertSame(0, $status, $output);

        $release = "{$this->workspace}/output/composer-release";
        $this->assertFileExists("$release/version.php");
        $this->assertFileExists("$release/.hidden");
        $this->assertFileDoesNotExist("$release/.git/config");
        $this->assertFileDoesNotExist("$release/.github");
        $this->assertFileDoesNotExist("$release/.gitignore");
        $this->assertFileDoesNotExist("$release/composer.lock");
        $this->assertDirectoryDoesNotExist("$release/vendor");

        // The ZIP is the Composer release plus the dependencies, in a folder named after the plugin.
        exec(sprintf('unzip -Z1 %s', escapeshellarg("{$this->workspace}/output/moodle-plugin.zip")), $entries);
        $this->assertContains('cms/version.php', $entries);
        $this->assertContains('cms/.hidden', $entries);
        $this->assertContains('cms/composer.lock', $entries);
        $this->assertContains('cms/thirdpartylibs.xml', $entries);
        $this->assertNotContains('cms/vendor/old.txt', $entries);
        $this->assertNotContains('cms/.git/config', $entries);
        $this->assertNotContains('cms/.github/ci.yml', $entries);

        // The Composer release is cleaned, then built, and the vendor step builds on it. The ZIP is not cleaned again.
        $calls = file("{$this->workspace}/calls", FILE_IGNORE_NEW_LINES);
        $this->assertSame(["clean $release", "composer-build $release", "composer-build --vendor {$this->workspace}/output/zip-stage/cms"], $calls);

        $this->assertFileDoesNotExist("{$this->workspace}/plugin/version.php");
        $this->assertSame('obsolete lock', file_get_contents("{$this->workspace}/plugin/composer.lock"));
        $this->assertSame('old dependency', file_get_contents("{$this->workspace}/plugin/vendor/old.txt"));
        $this->assertSame('development file', file_get_contents("{$this->workspace}/plugin/.gitignore"));
    }

    public function test_does_not_overwrite_existing_release_files(): void {
        [$status] = $this->build();
        $this->assertSame(0, $status);

        [$status, $output] = $this->build();
        $this->assertNotSame(0, $status);
        $this->assertStringContainsString('already contains release files', $output);
    }

    public function test_workflow_opt_in_prepares_test_checkouts_and_builds_artifacts(): void {
        $workflow = Yaml::parseFile(__DIR__ . '/../.github/workflows/ci.yml');
        $this->assertFalse($workflow['on']['workflow_call']['inputs']['composer_source']['default']);
        foreach (['static', 'grunt', 'phpunit', 'behat'] as $job) {
            $setup = array_values(array_filter(
                $workflow['jobs'][$job]['steps'],
                fn(array $step): bool => ($step['uses'] ?? '') === './ci/.github/plugin/setup'
            ));
            $this->assertCount(1, $setup);
            $this->assertSame('${{ inputs.composer_source }}', $setup[0]['with']['composer_source']);
        }
        $this->assertStringContainsString('inputs.composer_source == true', $workflow['jobs']['composer_artifacts']['if']);
    }

    // Jobs that run without the snapshot image get moodle-plugin-ci from git, before they use it.
    public function test_jobs_without_snapshot_install_plugin_ci_before_using_it(): void {
        $workflow = Yaml::parseFile(__DIR__ . '/../.github/workflows/ci.yml');
        foreach (['prepare_matrix' => 'composer-build', 'composer_artifacts' => 'build-composer-artifacts.sh'] as $job => $uses) {
            $names = array_map(fn(array $step): string => $step['name'] ?? '', $workflow['jobs'][$job]['steps']);
            $install = array_search('Install moodle-plugin-ci', $names, true);
            $this->assertNotFalse($install, $job);
            $this->assertSame('./ci/.github/plugin/install-plugin-ci', $workflow['jobs'][$job]['steps'][$install]['uses']);

            $users = array_keys(array_filter(
                $workflow['jobs'][$job]['steps'],
                fn(array $step): bool => str_contains($step['run'] ?? '', $uses)
            ));
            $this->assertNotEmpty($users, $job);
            $this->assertGreaterThan($install, min($users), $job);
        }
    }
}
