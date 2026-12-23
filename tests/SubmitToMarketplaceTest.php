<?php

use PHPUnit\Framework\TestCase;

/**
 * Runs .github/scripts/submit-to-marketplace.sh with a fake curl, which records its arguments and answers as it is told to:
 * FAKE_STATUS is the status of the response, FAKE_BODY the body, and FAKE_EXIT makes curl fail as it does when it cannot
 * connect.
 */
class SubmitToMarketplaceTest extends TestCase {
    private const DELIMITER = "\n---ARG---\n";
    private const TOKEN = 'secret-token-1234';

    private string $workspace;

    protected function setUp(): void {
        $this->workspace = sys_get_temp_dir() . '/marketplace-' . bin2hex(random_bytes(8));
        mkdir("{$this->workspace}/bin", 0777, true);
        mkdir("{$this->workspace}/plugin", 0777, true);

        file_put_contents("{$this->workspace}/bin/curl", <<<'SH'
#!/usr/bin/env bash
out=""
for arg in "$@"; do
    printf '%s\n---ARG---\n' "$arg" >> "$CALLS"
done
while [ "$#" -gt 0 ]; do
    [ "$1" = --output ] && out="$2"
    shift
done
printf '%s' "${FAKE_BODY:-}" > "$out"
if [ -n "${FAKE_EXIT:-}" ]; then printf '000'; exit "$FAKE_EXIT"; fi
printf '%s' "${FAKE_STATUS:-201}"
SH);
        chmod("{$this->workspace}/bin/curl", 0755);

        file_put_contents("{$this->workspace}/plugin/composer.json", json_encode([
            'type' => 'moodle-mod',
            'version' => '20261223.9',
            'extra' => ['installer-name' => 'cms'],
        ]));
        file_put_contents("{$this->workspace}/moodle-plugin.zip", 'not really a zip');
    }

    protected function tearDown(): void {
        exec('rm -rf ' . escapeshellarg($this->workspace));
    }

    private function submit(array $env = [], string $flag = '--composer-source'): array {
        $env += [
            'PATH' => "{$this->workspace}/bin:" . getenv('PATH'),
            'CALLS' => "{$this->workspace}/calls",
            'MOODLE_MARKETPLACE_TOKEN' => self::TOKEN,
            'GITHUB_REPOSITORY' => 'catalyst/moodle-mod_cms',
            'GITHUB_REF_NAME' => 'MOODLE_503_STABLE',
            'GITHUB_SHA' => str_repeat('1', 40),
            'FAKE_BODY' => json_encode(['id' => 871, 'version' => '2026122309', 'status' => 'in_testing']),
        ];
        $assignments = '';
        foreach ($env as $name => $value) {
            $assignments .= $name . '=' . escapeshellarg($value) . ' ';
        }
        exec(sprintf(
            '%sbash %s %s %s %s 2>&1',
            $assignments,
            escapeshellarg(__DIR__ . '/../.github/scripts/submit-to-marketplace.sh'),
            escapeshellarg("{$this->workspace}/plugin"),
            escapeshellarg("{$this->workspace}/moodle-plugin.zip"),
            $flag
        ), $output, $status);
        return [$status, implode("\n", $output)];
    }

    /** What curl was given, one value per argument. */
    private function args(): array {
        if (!file_exists("{$this->workspace}/calls")) {
            return [];
        }
        $args = explode(self::DELIMITER, file_get_contents("{$this->workspace}/calls"));
        array_pop($args);
        return $args;
    }

    private function formValue(string $name): ?string {
        foreach ($this->args() as $arg) {
            if (str_starts_with($arg, "$name=")) {
                return substr($arg, strlen($name) + 1);
            }
        }
        return null;
    }

    public function test_submits_the_zip_as_it_is_with_where_it_was_built_from(): void {
        [$status, $output] = $this->submit();
        $this->assertSame(0, $status, $output);

        $args = $this->args();
        $this->assertSame('https://marketplace.moodle.com/api/plugins/mod_cms/versions', end($args));
        $this->assertContains('--request', $args);
        $this->assertContains('POST', $args);
        $this->assertContains('Authorization: Bearer ' . self::TOKEN, $args);
        $this->assertContains("file={$this->workspace}/moodle-plugin.zip;type=application/zip", array_map(fn($a) => str_replace('@', '', $a), $args));
        $this->assertSame('v20261223.9', $this->formValue('vcsTag'));
        $this->assertSame('MOODLE_503_STABLE', $this->formValue('vcsBranch'));
        $this->assertSame('https://github.com/catalyst/moodle-mod_cms', $this->formValue('vcsRepositoryUrl'));
        $this->assertStringContainsString('Submitted mod_cms v20261223.9, as version 871 (build 2026122309, status in_testing).', $output);
    }

    // A plugin that is not defined by its composer.json is released as its version.php says.
    public function test_a_plugin_that_is_not_defined_by_composer_json_is_submitted_as_its_version_php_says(): void {
        unlink("{$this->workspace}/plugin/composer.json");
        file_put_contents("{$this->workspace}/plugin/version.php", "<?php\n\$plugin->component = 'mod_cms';\n\$plugin->version = 2026122309;\n");

        [$status, $output] = $this->submit([], '');

        $this->assertSame(0, $status, $output);
        $args = $this->args();
        $this->assertSame('https://marketplace.moodle.com/api/plugins/mod_cms/versions', end($args));
        $this->assertSame('v2026122309', $this->formValue('vcsTag'));
    }

    // Only the token is secret, and it must not be anywhere a log can show it.
    public function test_the_token_is_not_printed(): void {
        [, $output] = $this->submit();
        $this->assertStringNotContainsString(self::TOKEN, $output);

        [, $output] = $this->submit(['FAKE_STATUS' => '401', 'FAKE_BODY' => json_encode(['detail' => 'Bad token'])]);
        $this->assertStringNotContainsString(self::TOKEN, $output);
    }

    // A site without a Marketplace token has no Marketplace to release to.
    public function test_nothing_is_submitted_without_a_token(): void {
        [$status, $output] = $this->submit(['MOODLE_MARKETPLACE_TOKEN' => '']);

        $this->assertSame(0, $status, $output);
        $this->assertStringContainsString('::warning::MOODLE_MARKETPLACE_TOKEN is not available', $output);
        $this->assertSame([], $this->args());
    }

    public function test_a_rejected_archive_fails_and_says_why(): void {
        [$status, $output] = $this->submit([
            'FAKE_STATUS' => '422',
            'FAKE_BODY' => json_encode([
                'status' => 422,
                'title' => 'An error occurred',
                'detail' => 'file: The archive does not contain a valid version.php.',
                'violations' => [['propertyPath' => 'file', 'message' => 'The archive does not contain a valid version.php.']],
            ]),
        ]);

        $this->assertNotSame(0, $status);
        $this->assertStringContainsString('::error::The Moodle Marketplace answered with the status 422 for mod_cms v20261223.9.', $output);
        $this->assertStringContainsString('  file: The archive does not contain a valid version.php.', $output);
    }

    public function test_an_answer_that_is_not_json_fails_and_is_shown(): void {
        [$status, $output] = $this->submit(['FAKE_STATUS' => '502', 'FAKE_BODY' => '<html>Bad gateway</html>']);

        $this->assertNotSame(0, $status);
        $this->assertStringContainsString('status 502', $output);
        $this->assertStringContainsString('<html>Bad gateway</html>', $output);
    }

    public function test_a_failure_to_connect_fails(): void {
        [$status, $output] = $this->submit(['FAKE_EXIT' => '6']);

        $this->assertNotSame(0, $status);
        $this->assertStringContainsString('status 000', $output);
    }

    public function test_the_release_notes_are_of_the_changelog(): void {
        file_put_contents("{$this->workspace}/plugin/changelog.md", "## 1.2\n- A fix\n");

        [$status, $output] = $this->submit();

        $this->assertSame(0, $status, $output);
        $this->assertSame("## 1.2\n- A fix", $this->formValue('releaseNotes'), 'The name is matched whatever the case.');
        $this->assertStringContainsString('Taking the release notes from changelog.md.', $output);
        $this->assertStringNotContainsString('without release notes', $output);
    }

    public function test_the_first_changelog_in_the_order_is_used(): void {
        file_put_contents("{$this->workspace}/plugin/CHANGELOG.md", 'from CHANGELOG.md');
        file_put_contents("{$this->workspace}/plugin/CHANGES.md", 'from CHANGES.md');

        $this->submit();

        $this->assertSame('from CHANGES.md', $this->formValue('releaseNotes'));
    }

    public function test_a_plugin_without_a_changelog_is_submitted_without_release_notes(): void {
        [$status, $output] = $this->submit();

        $this->assertSame(0, $status, $output);
        $this->assertSame('', $this->formValue('releaseNotes'));
        $this->assertStringContainsString('::warning::The plugin has no changelog, so the version is submitted without release notes.', $output);
    }

    // The Marketplace refuses more than 10000 characters, so a long changelog is cut instead of the release being refused.
    public function test_a_long_changelog_is_cut(): void {
        file_put_contents("{$this->workspace}/plugin/CHANGELOG.md", str_repeat('é', 12000));

        [$status, $output] = $this->submit();

        $this->assertSame(0, $status, $output);
        $this->assertSame(10000, mb_strlen($this->formValue('releaseNotes')));
        $this->assertStringContainsString('is longer than the 10000 characters', $output);
    }

    public function test_an_invalid_composer_json_submits_nothing(): void {
        file_put_contents("{$this->workspace}/plugin/composer.json", json_encode(['type' => 'library', 'version' => '1.2.3']));

        [$status, $output] = $this->submit();

        $this->assertNotSame(0, $status);
        $this->assertStringContainsString('composer.json needs', $output);
        $this->assertSame([], $this->args());
    }
}
