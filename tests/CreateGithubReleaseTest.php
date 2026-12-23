<?php

use PHPUnit\Framework\TestCase;

/**
 * Runs .github/scripts/create-github-release.sh with a fake gh, which records what it was asked to do.
 */
class CreateGithubReleaseTest extends TestCase {
    private const SHA = '1111111111111111111111111111111111111111';

    private string $workspace;

    protected function setUp(): void {
        $this->workspace = sys_get_temp_dir() . '/github-release-' . bin2hex(random_bytes(8));
        mkdir("{$this->workspace}/bin", 0777, true);
        mkdir("{$this->workspace}/release/classes", 0777, true);
        mkdir("{$this->workspace}/zip", 0777, true);

        // Stands in for gh. TAG_REF and RELEASE_EXISTS say what GitHub already has.
        file_put_contents("{$this->workspace}/bin/gh", <<<'SH'
#!/usr/bin/env bash
echo "${*//$'\n'/ }" >> "$CALLS"
case "$1 $2" in
    "api repos/"*"/git/ref/tags/"*) [ -n "${TAG_REF:-}" ] && echo "$TAG_REF" || exit 1 ;;
    "api repos/"*"/git/tags/"*) echo "${TAG_TARGET:-}" ;;
    "release view") [ "${RELEASE_EXISTS:-}" = 1 ] ;;
    "release create"|"release upload")
        for arg in "$@"; do
            case "$arg" in *.zip) cp "$arg" "$ASSETS/$(basename "$arg")" ;; esac
        done ;;
esac
SH);
        chmod("{$this->workspace}/bin/gh", 0755);
        mkdir("{$this->workspace}/assets");

        file_put_contents("{$this->workspace}/release/composer.json", json_encode([
            'name' => 'catalyst/moodle-mod_cms',
            'version' => '20261223.9',
            'type' => 'moodle-mod',
            'extra' => ['installer-name' => 'cms'],
        ]));
        file_put_contents("{$this->workspace}/release/.hidden", 'hidden');
        file_put_contents("{$this->workspace}/release/classes/a.php", '<?php');
        file_put_contents("{$this->workspace}/moodle-plugin.zip", 'not really a zip');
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

    private function release(array $env = [], string $flag = '--composer-source'): array {
        $env += [
            'PATH' => "{$this->workspace}/bin:" . getenv('PATH'),
            'CALLS' => "{$this->workspace}/calls",
            'ASSETS' => "{$this->workspace}/assets",
            'GITHUB_REPOSITORY' => 'catalyst/moodle-mod_cms',
            'GITHUB_SHA' => self::SHA,
        ];
        $assignments = '';
        foreach ($env as $name => $value) {
            $assignments .= $name . '=' . escapeshellarg($value) . ' ';
        }
        exec(sprintf(
            '%sbash %s %s %s %s 2>&1',
            $assignments,
            escapeshellarg(__DIR__ . '/../.github/scripts/create-github-release.sh'),
            escapeshellarg("{$this->workspace}/release"),
            escapeshellarg("{$this->workspace}/moodle-plugin.zip"),
            $flag
        ), $output, $status);
        return [$status, implode("\n", $output)];
    }

    private function calls(): array {
        return file_exists("{$this->workspace}/calls") ? file("{$this->workspace}/calls", FILE_IGNORE_NEW_LINES) : [];
    }

    private function mutatingCalls(): array {
        return array_values(array_filter($this->calls(), fn(string $call): bool => preg_match('/^release (create|upload)/', $call) === 1));
    }

    public function test_creates_a_release_with_the_zip(): void {
        [$status, $output] = $this->release();
        $this->assertSame(0, $status, $output);

        $created = $this->mutatingCalls();
        $this->assertCount(1, $created);
        $this->assertStringStartsWith('release create v20261223.9 ', $created[0]);
        $this->assertStringContainsString('--target ' . self::SHA, $created[0]);
        $this->assertStringNotContainsString('--prerelease', $created[0]);
        $this->assertStringNotContainsString('--latest', $created[0]);
        $this->assertStringContainsString('--title mod_cms 20261223.9', $created[0]);
        $this->assertStringContainsString('--repo catalyst/moodle-mod_cms', $created[0]);

        // Only the ZIP is attached. The tag is the release for Composer.
        $assets = array_map('basename', glob("{$this->workspace}/assets/*"));
        $this->assertSame(['mod_cms-20261223.9.zip'], $assets);
        $this->assertSame('not really a zip', file_get_contents("{$this->workspace}/assets/mod_cms-20261223.9.zip"));
    }

    // A plugin that is not defined by its composer.json is released as its version.php says.
    public function test_a_plugin_that_is_not_defined_by_composer_json_is_released_as_its_version_php_says(): void {
        unlink("{$this->workspace}/release/composer.json");
        file_put_contents("{$this->workspace}/release/version.php", "<?php\n\$plugin->component = 'mod_cms';\n\$plugin->version = 2026122309;\n");

        [$status, $output] = $this->release([], '');

        $this->assertSame(0, $status, $output);
        $created = $this->mutatingCalls();
        $this->assertStringStartsWith('release create v2026122309 ', $created[0]);
        $this->assertStringContainsString('--title mod_cms 2026122309', $created[0]);
        $this->assertSame(['mod_cms-2026122309.zip'], array_map('basename', glob("{$this->workspace}/assets/*")));
    }

    // Building the same commit again replaces the file of its release.
    public function test_existing_release_on_the_same_commit_is_updated(): void {
        [$status, $output] = $this->release(['TAG_REF' => 'commit ' . self::SHA, 'RELEASE_EXISTS' => '1']);
        $this->assertSame(0, $status, $output);

        $calls = $this->mutatingCalls();
        $this->assertCount(1, $calls);
        $this->assertStringStartsWith('release upload v20261223.9 ', $calls[0]);
        $this->assertStringContainsString('--clobber', $calls[0]);

        // A release that an earlier version made as a pre-release becomes a normal one.
        $this->assertContains('release edit v20261223.9 --repo catalyst/moodle-mod_cms --prerelease=false', $this->calls());
    }

    public function test_tag_without_release_on_the_same_commit_is_released(): void {
        [$status, $output] = $this->release(['TAG_REF' => 'commit ' . self::SHA]);
        $this->assertSame(0, $status, $output);
        $this->assertStringStartsWith('release create', $this->mutatingCalls()[0]);
    }

    public function test_annotated_tag_on_the_same_commit_is_accepted(): void {
        [$status, $output] = $this->release(['TAG_REF' => 'tag abc', 'TAG_TARGET' => self::SHA]);
        $this->assertSame(0, $status, $output);
        $this->assertCount(1, $this->mutatingCalls());
    }

    // A tag on another commit means the version was not bumped, so nothing is released.
    public function test_tag_on_another_commit_fails_without_releasing(): void {
        [$status, $output] = $this->release(['TAG_REF' => 'commit ' . str_repeat('2', 40), 'RELEASE_EXISTS' => '1']);
        $this->assertNotSame(0, $status);
        $this->assertStringContainsString('Tag v20261223.9 already exists on another commit', $output);
        $this->assertSame([], $this->mutatingCalls());
    }

    public function test_invalid_composer_json_fails_without_releasing(): void {
        file_put_contents("{$this->workspace}/release/composer.json", json_encode(['version' => '1.2.3', 'type' => 'library']));

        [$status, $output] = $this->release();

        $this->assertNotSame(0, $status);
        $this->assertStringContainsString('composer.json needs', $output);
        $this->assertSame([], $this->calls());
    }
}
