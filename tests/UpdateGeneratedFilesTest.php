<?php

use PHPUnit\Framework\TestCase;

/**
 * Runs .github/scripts/update-generated-files.sh with real git, and a fake moodle-plugin-ci that records its calls and
 * behaves as composer-build does: --vendor installs what composer.lock has, and stops with the exit code 3 when there is
 * none, or it cannot install composer.json. Only --update-lock changes which dependencies there are. The remote is a bare
 * repository.
 */
class UpdateGeneratedFilesTest extends TestCase {
    private string $workspace;
    private string $remote;
    private string $plugin;

    protected function setUp(): void {
        $this->workspace = sys_get_temp_dir() . '/generated-files-' . bin2hex(random_bytes(8));
        $this->remote = "{$this->workspace}/remote.git";
        $this->plugin = "{$this->workspace}/plugin";
        mkdir("{$this->workspace}/bin", 0777, true);

        // The lock has the dependencies (DEPS says which are the newest) and a hash, that is made again for every version.
        // LOCK_STALE says the lock cannot install composer.json.
        file_put_contents("{$this->workspace}/bin/moodle-plugin-ci", <<<'SH'
#!/usr/bin/env bash
set -euo pipefail
echo "$*" >> "$CALLS"
[ "$1" = composer-build ]
shift
vendor=0
update=0
while [ "${1#--}" != "$1" ]; do
    case "$1" in
        --vendor) vendor=1 ;;
        --update-lock) vendor=1; update=1 ;;
    esac
    shift
done
dir="$1"
lock="$dir/composer.lock"
strict_fails=0
if [ "$vendor" = 1 ] && [ "$update" = 0 ] && { [ ! -f "$lock" ] || [ "${LOCK_STALE:-0}" = 1 ]; }; then strict_fails=1; fi
strip=$vendor
[ "$strict_fails" = 1 ] && strip=0
version="$(php -r '
    $f = $argv[1] . "/composer.json";
    $c = json_decode(file_get_contents($f), true);
    $c["provide"]["moodle-plugin/mod_example"] = $c["version"];
    if ($argv[2] === "1") { unset($c["require"]["moodle/lms"]); }
    file_put_contents($f, json_encode($c, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    file_put_contents($argv[1] . "/version.php", "<?php // version " . $c["version"] . "\n");
    echo $c["version"];
' "$dir" "$strip")"
if [ "$strict_fails" = 1 ]; then exit 3; fi
if [ "$vendor" = 1 ]; then
    if [ "$update" = 1 ]; then deps="${DEPS:-1}"; else deps="$(sed -n 's/^deps=//p' "$lock")"; fi
    printf 'deps=%s\nhash=%s\n' "$deps" "$version" > "$lock"
    mkdir -p "$dir/vendor"
    echo "<libraries>dependencies $deps</libraries>" > "$dir/thirdpartylibs.xml"
fi
SH);
        chmod("{$this->workspace}/bin/moodle-plugin-ci", 0755);

        $seed = "{$this->workspace}/seed";
        mkdir($seed);
        file_put_contents("$seed/composer.json", $this->composerJson('20261223.0'));
        file_put_contents("$seed/lib.php", '<?php // source');
        file_put_contents("$seed/.gitignore", "version.php\nthirdpartylibs.xml\nvendor/\ncomposer.lock\n");
        $this->shell('git init -q --bare -b MOODLE_503_STABLE ' . escapeshellarg($this->remote));
        $this->shell("cd $seed && git init -q -b MOODLE_503_STABLE && git add -A && git -c user.name=dev -c user.email=dev@example.com commit -q -m source"
            . ' && git remote add origin ' . escapeshellarg($this->remote) . ' && git push -q origin MOODLE_503_STABLE');
        $this->shell('git clone -q --depth 1 ' . escapeshellarg('file://' . $this->remote) . ' ' . escapeshellarg($this->plugin));
    }

    protected function tearDown(): void {
        exec('rm -rf ' . escapeshellarg($this->workspace));
    }

    private function composerJson(string $version): string {
        return json_encode([
            'name' => 'catalyst/moodle-mod_example',
            'version' => $version,
            'require' => ['moodle/lms' => '>= 5.3 <= 5.3'],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    }

    private function shell(string $command): string {
        exec($command . ' 2>&1', $output, $status);
        $this->assertSame(0, $status, $command . "\n" . implode("\n", $output));
        return implode("\n", $output);
    }

    private function update(string $option = '', array $env = []): array {
        $env += [
            'PATH' => "{$this->workspace}/bin:" . getenv('PATH'),
            'CALLS' => "{$this->workspace}/calls",
            'GITHUB_REPOSITORY' => 'catalyst/moodle-mod_example',
            'REMOTE_URL' => 'file://' . $this->remote,
            'PUSH_BRANCH' => 'MOODLE_503_STABLE',
        ];
        $assignments = '';
        foreach ($env as $name => $value) {
            $assignments .= $name . '=' . escapeshellarg($value) . ' ';
        }
        exec(sprintf(
            '%sbash %s %s %s 2>&1',
            $assignments,
            escapeshellarg(__DIR__ . '/../.github/scripts/update-generated-files.sh'),
            escapeshellarg($this->plugin),
            $option
        ), $output, $status);
        return [$status, implode("\n", $output)];
    }

    /** What was run, with the temporary directory of the dependencies made anonymous. */
    private function calls(): array {
        $calls = file_exists("{$this->workspace}/calls") ? file("{$this->workspace}/calls", FILE_IGNORE_NEW_LINES) : [];
        return array_map(fn(string $call): string => str_replace($this->plugin, 'PLUGIN', preg_replace('#/tmp/tmp\.\w+#', 'WORK', $call)), $calls);
    }

    private function resetCalls(): void {
        @unlink("{$this->workspace}/calls");
    }

    private function remoteGit(string $arguments): string {
        return trim($this->shell('git --git-dir=' . escapeshellarg($this->remote) . ' ' . $arguments));
    }

    private function plugin(string $arguments): string {
        return trim($this->shell('git -C ' . escapeshellarg($this->plugin) . ' ' . $arguments));
    }

    private function lock(string $ref = 'MOODLE_503_STABLE'): string {
        return $this->remoteGit("show $ref:composer.lock");
    }

    /** A pull request that changes the version of the plugin. */
    private function bump(string $version): void {
        file_put_contents("{$this->plugin}/composer.json", $this->composerJson($version));
        $this->plugin('add composer.json');
        $this->plugin('-c user.name=dev -c user.email=dev@example.com commit -q -m bump');
        $this->plugin('push -q origin HEAD:MOODLE_503_STABLE');
    }

    public function test_update_regenerates_the_files_without_the_dependencies_or_a_commit(): void {
        [$status, $output] = $this->update();
        $this->assertSame(0, $status, $output);

        $this->assertSame("<?php // version 20261223.0\n", file_get_contents("{$this->plugin}/version.php"));
        $this->assertSame("<libraries>dependencies 1</libraries>\n", file_get_contents("{$this->plugin}/thirdpartylibs.xml"));
        $this->assertSame("deps=1\nhash=20261223.0\n", file_get_contents("{$this->plugin}/composer.lock"));
        $composer = json_decode(file_get_contents("{$this->plugin}/composer.json"), true);
        $this->assertSame('20261223.0', $composer['provide']['moodle-plugin/mod_example']);
        $this->assertArrayHasKey('moodle/lms', $composer['require'], 'Moodle stays in composer.json.');
        $this->assertDirectoryDoesNotExist("{$this->plugin}/vendor");
        $this->assertSame(1, (int) $this->plugin('rev-list --count HEAD'));
    }

    // Without a lock there is nothing to install, so the dependencies are resolved, once, and the lock is kept.
    public function test_a_missing_lock_is_made(): void {
        [$status, $output] = $this->update();

        $this->assertSame(0, $status, $output);
        $this->assertStringContainsString('::notice::composer.lock is missing', $output);
        $this->assertSame([
            'composer-build --force PLUGIN',
            'composer-build --force --vendor WORK',
            'composer-build --force --update-lock WORK',
        ], $this->calls());
    }

    // The locked dependencies are installed, whatever is newer, so the versions are the same every time.
    public function test_a_lock_that_is_there_is_installed_not_updated(): void {
        $this->update('--commit');
        $this->resetCalls();

        [$status, $output] = $this->update('--commit', ['DEPS' => '2']);

        $this->assertSame(0, $status, $output);
        $this->assertSame(['composer-build --force PLUGIN', 'composer-build --force --vendor WORK'], $this->calls());
        $this->assertStringNotContainsString('update-lock', implode("\n", $this->calls()));
        $this->assertSame("deps=1\nhash=20261223.0\n", $this->lock() . "\n");
        $this->assertStringContainsString('The generated files are up to date.', $output);
    }

    public function test_commit_pushes_only_the_generated_files(): void {
        file_put_contents("{$this->plugin}/lib.php", '<?php // changed, but not committed');

        [$status, $output] = $this->update('--commit');
        $this->assertSame(0, $status, $output);

        $this->assertSame(2, (int) $this->remoteGit('rev-list --count MOODLE_503_STABLE'));
        $files = explode("\n", $this->remoteGit('show --name-only --format=%an MOODLE_503_STABLE'));
        $this->assertSame('github-actions[bot]', $files[0]);
        $changed = array_values(array_filter(array_slice($files, 1)));
        sort($changed);
        $this->assertSame(['composer.json', 'composer.lock', 'thirdpartylibs.xml', 'version.php'], $changed, 'The files are added although they are ignored.');
        $this->assertSame('<?php // source', $this->remoteGit('show MOODLE_503_STABLE:lib.php'));
        $this->assertSame($this->remoteGit('rev-parse MOODLE_503_STABLE'), $this->plugin('rev-parse HEAD'));
        $this->assertSame('M lib.php', $this->plugin('status --porcelain'), 'Nothing else is committed.');
    }

    public function test_commit_with_nothing_changed_pushes_nothing(): void {
        $this->update('--commit');
        $tip = $this->remoteGit('rev-parse MOODLE_503_STABLE');

        [$status, $output] = $this->update('--commit');

        $this->assertSame(0, $status, $output);
        $this->assertStringContainsString('The generated files are up to date.', $output);
        $this->assertSame($tip, $this->remoteGit('rev-parse MOODLE_503_STABLE'));
    }

    // A new version of the plugin changes the hash of the lock, and the versions of the dependencies stay as they are.
    public function test_a_new_version_only_changes_the_hash_of_the_lock(): void {
        $this->update('--commit');
        $this->bump('20261224.0');
        $this->resetCalls();

        [$status, $output] = $this->update('--commit', ['DEPS' => '2']);

        $this->assertSame(0, $status, $output);
        $this->assertSame('<?php // version 20261224.0', $this->remoteGit('show MOODLE_503_STABLE:version.php'));
        $this->assertSame("deps=1\nhash=20261224.0\n", $this->lock() . "\n");
        $this->assertSame('<libraries>dependencies 1</libraries>', $this->remoteGit('show MOODLE_503_STABLE:thirdpartylibs.xml'));
        $this->assertStringNotContainsString('update-lock', implode("\n", $this->calls()));
    }

    // A lock that cannot install composer.json is made again, which is when the versions change.
    public function test_a_lock_that_cannot_install_is_made_again(): void {
        $this->update('--commit');
        $this->resetCalls();

        [$status, $output] = $this->update('--commit', ['LOCK_STALE' => '1', 'DEPS' => '2']);

        $this->assertSame(0, $status, $output);
        $this->assertContains('composer-build --force --update-lock WORK', $this->calls());
        $this->assertSame("deps=2\nhash=20261223.0\n", $this->lock() . "\n");
        $this->assertSame('<libraries>dependencies 2</libraries>', $this->remoteGit('show MOODLE_503_STABLE:thirdpartylibs.xml'));
        // The retry is of the same copy, so Moodle must have been put back in its composer.json for the version.php.
        $this->assertArrayHasKey('moodle/lms', json_decode($this->remoteGit('show MOODLE_503_STABLE:composer.json'), true)['require']);
    }

    public function test_commit_fails_when_the_branch_has_new_commits(): void {
        $other = "{$this->workspace}/other";
        $this->shell('git clone -q ' . escapeshellarg('file://' . $this->remote) . ' ' . escapeshellarg($other));
        $this->shell("cd $other && echo x > other.txt && git add -A && git -c user.name=dev -c user.email=dev@example.com commit -q -m other && git push -q origin MOODLE_503_STABLE");

        [$status, $output] = $this->update('--commit');

        $this->assertNotSame(0, $status);
        $this->assertStringContainsString('Failed to push the generated files to MOODLE_503_STABLE', $output);
    }

    public function test_commit_says_when_the_default_token_was_used(): void {
        [, $output] = $this->update('--commit', ['AUTO_COMMIT_TOKEN_SET' => 'false']);
        $this->assertStringContainsString('::notice::Pushed with the default token', $output);

        $this->setUp();
        [, $output] = $this->update('--commit', ['AUTO_COMMIT_TOKEN_SET' => 'true']);
        $this->assertStringNotContainsString('::notice::Pushed with the default token', $output);
    }

    public function test_check_passes_when_the_files_are_committed_and_current(): void {
        $this->update('--commit');
        $this->resetCalls();

        [$status, $output] = $this->update('--check', ['DEPS' => '2']);

        $this->assertSame(0, $status, $output);
        $this->assertStringContainsString('The generated files are up to date.', $output);
        $this->assertSame(['composer-build --force PLUGIN', 'composer-build --force --vendor WORK'], $this->calls(), 'Nothing is resolved.');
    }

    // A release is of dependencies that were locked and tested, so a lock that is not usable fails, and is not made again.
    public function test_check_fails_when_there_is_no_usable_lock(): void {
        [$status, $output] = $this->update('--check');

        $this->assertNotSame(0, $status);
        $this->assertStringContainsString('composer.lock is missing, or cannot install composer.json', $output);
        $this->assertStringNotContainsString('update-lock WORK', implode("\n", $this->calls()));
    }

    public function test_check_fails_when_the_lock_cannot_install(): void {
        $this->update('--commit');
        $this->resetCalls();

        [$status, $output] = $this->update('--check', ['LOCK_STALE' => '1']);

        $this->assertNotSame(0, $status);
        $this->assertStringContainsString('composer.lock is missing, or cannot install composer.json', $output);
        $this->assertSame(['composer-build --force PLUGIN', 'composer-build --force --vendor WORK'], $this->calls());
    }

    public function test_check_fails_when_a_generated_file_is_stale(): void {
        $this->update('--commit');
        file_put_contents("{$this->plugin}/composer.json", $this->composerJson('20261224.0'));
        $this->plugin('add composer.json');
        $this->plugin('-c user.name=dev -c user.email=dev@example.com commit -q -m bump');

        // The version was bumped without the pull request making the files again.
        [$status, $output] = $this->update('--check');

        $this->assertNotSame(0, $status);
        $this->assertStringContainsString('out of date with composer.json', $output);
        $this->assertStringContainsString('version 20261224.0', $output, 'The difference is shown.');
    }

    public function test_check_fails_when_thirdpartylibs_is_stale(): void {
        $this->update('--commit');
        $this->plugin('pull -q origin MOODLE_503_STABLE');
        file_put_contents("{$this->plugin}/thirdpartylibs.xml", '<libraries>edited by hand</libraries>');
        $this->plugin('add thirdpartylibs.xml');
        $this->plugin('-c user.name=dev -c user.email=dev@example.com commit -q -m edit');

        [$status, $output] = $this->update('--check');

        $this->assertNotSame(0, $status);
        $this->assertStringContainsString('out of date with composer.json', $output);
    }

    public function test_unknown_option_fails(): void {
        [$status, $output] = $this->update('--nope');
        $this->assertNotSame(0, $status);
        $this->assertStringContainsString('Unknown option', $output);
    }
}
