<?php

use PHPUnit\Framework\TestCase;

/**
 * Runs .github/scripts/build-plugin-zip.sh with a fake moodle-plugin-ci, which logs its calls and does what clean and
 * composer-build --vendor would.
 */
class BuildPluginZipTest extends TestCase {
    private string $workspace;

    protected function setUp(): void {
        $this->workspace = sys_get_temp_dir() . '/plugin-zip-' . bin2hex(random_bytes(8));
        mkdir("{$this->workspace}/bin", 0777, true);
        mkdir("{$this->workspace}/plugin/.git", 0777, true);
        mkdir("{$this->workspace}/plugin/.github", 0777, true);
        mkdir("{$this->workspace}/plugin/vendor", 0777, true);

        file_put_contents("{$this->workspace}/bin/moodle-plugin-ci", <<<'SH'
#!/usr/bin/env bash
set -euo pipefail
echo "$*" >> "$CALLS"
case "$1" in
    clean) rm -rf "$2/.github" "$2/.gitignore" ;;
    composer-build)
        [ "$2" = --force ] && [ "$3" = --vendor ]
        [ "${LOCK_FAILS:-0}" = 1 ] && exit 3
        mkdir -p "$4/vendor"
        echo libs > "$4/thirdpartylibs.xml"
        echo '<?php // regenerated' > "$4/version.php" ;;
    *) exit 1 ;;
esac
SH);
        chmod("{$this->workspace}/bin/moodle-plugin-ci", 0755);

        file_put_contents("{$this->workspace}/plugin/composer.json", json_encode([
            'type' => 'moodle-mod',
            'version' => '20261223.9',
            'extra' => ['installer-name' => 'cms'],
        ]));
        file_put_contents("{$this->workspace}/plugin/version.php", '<?php // committed');
        file_put_contents("{$this->workspace}/plugin/.git/config", 'not for release');
        file_put_contents("{$this->workspace}/plugin/.github/ci.yml", 'development file');
        file_put_contents("{$this->workspace}/plugin/.gitignore", 'development file');
        file_put_contents("{$this->workspace}/plugin/vendor/old.txt", 'old dependency');
        file_put_contents("{$this->workspace}/plugin/composer.lock", 'the locked dependencies');
        file_put_contents("{$this->workspace}/plugin/.hidden", 'included');
    }

    protected function tearDown(): void {
        exec('rm -rf ' . escapeshellarg($this->workspace));
    }

    private function build(string $env = '', string $flag = '--composer-source'): array {
        $command = sprintf(
            '%sPATH=%s:$PATH CALLS=%s bash %s %s %s %s 2>&1',
            $env,
            escapeshellarg("{$this->workspace}/bin"),
            escapeshellarg("{$this->workspace}/calls"),
            escapeshellarg(__DIR__ . '/../.github/scripts/build-plugin-zip.sh'),
            escapeshellarg("{$this->workspace}/plugin"),
            escapeshellarg("{$this->workspace}/output"),
            $flag
        );
        exec($command, $output, $status);
        return [$status, implode("\n", $output)];
    }

    public function test_builds_the_zip_without_modifying_the_plugin(): void {
        [$status, $output] = $this->build();
        $this->assertSame(0, $status, $output);

        // The ZIP is the plugin in a folder named after it, cleaned, with its dependencies.
        exec(sprintf('unzip -Z1 %s', escapeshellarg("{$this->workspace}/output/moodle-plugin.zip")), $entries);
        $this->assertContains('cms/composer.json', $entries);
        $this->assertContains('cms/.hidden', $entries);
        $this->assertContains('cms/version.php', $entries);
        $this->assertContains('cms/composer.lock', $entries);
        $this->assertContains('cms/thirdpartylibs.xml', $entries);
        $this->assertNotContains('cms/vendor/old.txt', $entries);
        $this->assertNotContains('cms/.git/config', $entries);
        $this->assertNotContains('cms/.github/ci.yml', $entries);
        $this->assertNotContains('cms/.gitignore', $entries);
        exec(sprintf('unzip -p %s cms/version.php', escapeshellarg("{$this->workspace}/output/moodle-plugin.zip")), $version);
        $this->assertSame('<?php // regenerated', $version[0], 'A committed version.php is made again.');

        // The development files go first, then the dependencies, without any more cleaning.
        $stage = "{$this->workspace}/output/zip-stage/cms";
        $this->assertSame(["clean $stage", "composer-build --force --vendor $stage"], file("{$this->workspace}/calls", FILE_IGNORE_NEW_LINES));

        // The dependencies are installed from the lock of the plugin, so it is in the ZIP as it is, and the plugin keeps it.
        exec(sprintf('unzip -p %s cms/composer.lock', escapeshellarg("{$this->workspace}/output/moodle-plugin.zip")), $lock);
        $this->assertSame('the locked dependencies', $lock[0]);
        $this->assertSame('<?php // committed', file_get_contents("{$this->workspace}/plugin/version.php"));
        $this->assertSame('the locked dependencies', file_get_contents("{$this->workspace}/plugin/composer.lock"));
        $this->assertSame('old dependency', file_get_contents("{$this->workspace}/plugin/vendor/old.txt"));
        $this->assertSame('development file', file_get_contents("{$this->workspace}/plugin/.gitignore"));
        $this->assertFileExists("{$this->workspace}/plugin/.github/ci.yml");
    }

    // A plugin that is not defined by its composer.json is released as it is, in a folder named after its component, without
    // making anything from composer.json, and with the vendor/ that it has.
    public function test_a_plugin_that_is_not_defined_by_composer_json_is_zipped_as_it_is(): void {
        unlink("{$this->workspace}/plugin/composer.json");
        file_put_contents("{$this->workspace}/plugin/version.php", "<?php\n\$plugin->component = 'mod_cms';\n\$plugin->version = 2026122309;\n");

        [$status, $output] = $this->build('', '');
        $this->assertSame(0, $status, $output);

        exec(sprintf('unzip -Z1 %s', escapeshellarg("{$this->workspace}/output/moodle-plugin.zip")), $entries);
        $this->assertContains('cms/version.php', $entries);
        $this->assertContains('cms/vendor/old.txt', $entries);
        $this->assertNotContains('cms/.github/ci.yml', $entries);
        $this->assertNotContains('cms/.git/config', $entries);
        $this->assertNotContains('cms/thirdpartylibs.xml', $entries);
        exec(sprintf('unzip -p %s cms/version.php', escapeshellarg("{$this->workspace}/output/moodle-plugin.zip")), $version);
        $this->assertStringContainsString('2026122309', implode("\n", $version));

        // Only cleaned. composer-build is for a plugin that composer.json defines.
        $this->assertSame(["clean {$this->workspace}/output/zip-stage/cms"], file("{$this->workspace}/calls", FILE_IGNORE_NEW_LINES));
    }

    // A lock that cannot install composer.json is not made again, as the ZIP would have dependencies that were not tested.
    public function test_a_lock_that_cannot_install_fails_without_a_zip(): void {
        [$status] = $this->build('LOCK_FAILS=1 ');

        $this->assertNotSame(0, $status);
        $this->assertFileDoesNotExist("{$this->workspace}/output/moodle-plugin.zip");
        $this->assertStringNotContainsString('--update-lock', implode("\n", file("{$this->workspace}/calls", FILE_IGNORE_NEW_LINES)));
    }

    public function test_does_not_overwrite_an_existing_zip(): void {
        [$status] = $this->build();
        $this->assertSame(0, $status);

        [$status, $output] = $this->build();
        $this->assertNotSame(0, $status);
        $this->assertStringContainsString('already contains release files', $output);
    }

    public function test_output_inside_the_plugin_is_refused(): void {
        exec(sprintf(
            'PATH=%s:$PATH CALLS=%s bash %s %s %s 2>&1',
            escapeshellarg("{$this->workspace}/bin"),
            escapeshellarg("{$this->workspace}/calls"),
            escapeshellarg(__DIR__ . '/../.github/scripts/build-plugin-zip.sh'),
            escapeshellarg("{$this->workspace}/plugin"),
            escapeshellarg("{$this->workspace}/plugin/out")
        ), $output, $status);

        $this->assertNotSame(0, $status);
        $this->assertStringContainsString('must be outside the plugin directory', implode("\n", $output));
    }
}
