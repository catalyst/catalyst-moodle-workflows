<?php

use PHPUnit\Framework\TestCase;

/**
 * Runs .github/scripts/tag-composer-release.sh with real git. The remote is a bare repository, and the plugin is a
 * shallow clone of it, as the checkout of a workflow is.
 */
class TagComposerReleaseTest extends TestCase {
    private string $workspace;
    private string $remote;
    private string $plugin;
    private string $release;
    private string $sha;

    protected function setUp(): void {
        $this->workspace = sys_get_temp_dir() . '/tag-release-' . bin2hex(random_bytes(8));
        $this->remote = "{$this->workspace}/remote.git";
        $this->plugin = "{$this->workspace}/plugin";
        $this->release = "{$this->workspace}/release";
        mkdir($this->workspace);

        $seed = "{$this->workspace}/seed";
        mkdir($seed);
        file_put_contents("$seed/lib.php", '<?php // source');
        file_put_contents("$seed/.gitignore", "version.php\nvendor/\n");
        $this->shell("git init -q --bare -b main " . escapeshellarg($this->remote));
        $this->shell("cd $seed && git init -q -b main && git add -A && git -c user.name=dev -c user.email=dev@example.com commit -q -m source"
            . ' && git remote add origin ' . escapeshellarg($this->remote) . ' && git push -q origin main');
        $this->shell('git clone -q --depth 1 ' . escapeshellarg('file://' . $this->remote) . ' ' . escapeshellarg($this->plugin));
        $this->sha = trim($this->shell('git -C ' . escapeshellarg($this->plugin) . ' rev-parse HEAD'));

        // What the build leaves: the source, without development files, with a version.php that the source ignores.
        mkdir($this->release);
        file_put_contents("{$this->release}/lib.php", '<?php // source');
        file_put_contents("{$this->release}/version.php", '<?php // generated');
        file_put_contents("{$this->release}/.hidden", 'hidden');
        file_put_contents("{$this->release}/.gitignore", "version.php\n");
        file_put_contents("{$this->release}/composer.json", json_encode(['version' => '20261223.9.2']));
    }

    protected function tearDown(): void {
        exec('rm -rf ' . escapeshellarg($this->workspace));
    }

    private function shell(string $command): string {
        exec($command . ' 2>&1', $output, $status);
        $this->assertSame(0, $status, $command . "\n" . implode("\n", $output));
        return implode("\n", $output);
    }

    private function tag(array $env = []): array {
        $env += [
            'GITHUB_SHA' => $this->sha,
            'GITHUB_REPOSITORY' => 'catalyst/moodle-mod_cms',
            'REMOTE_URL' => 'file://' . $this->remote,
            'GITHUB_OUTPUT' => "{$this->workspace}/output",
        ];
        $assignments = '';
        foreach ($env as $name => $value) {
            $assignments .= $name . '=' . escapeshellarg($value) . ' ';
        }
        exec(sprintf(
            '%sbash %s %s %s 2>&1',
            $assignments,
            escapeshellarg(__DIR__ . '/../.github/scripts/tag-composer-release.sh'),
            escapeshellarg($this->plugin),
            escapeshellarg($this->release)
        ), $output, $status);
        return [$status, implode("\n", $output)];
    }

    private function remoteGit(string $arguments): string {
        return trim($this->shell('git --git-dir=' . escapeshellarg($this->remote) . ' ' . $arguments));
    }

    public function test_tags_a_commit_of_the_release_that_is_on_no_branch(): void {
        $branches = $this->remoteGit('for-each-ref refs/heads');

        [$status, $output] = $this->tag();
        $this->assertSame(0, $status, $output);

        $commit = $this->remoteGit('rev-parse refs/tags/v20261223.9.2');
        $this->assertSame($commit, $this->outputValue('commit'));
        $this->assertSame('v20261223.9.2', $this->outputValue('tag'));

        // The tag has everything of the release, and nothing of the source that is not in it.
        $files = explode("\n", $this->remoteGit("ls-tree -r --name-only $commit"));
        sort($files);
        $this->assertSame(['.gitignore', '.hidden', 'composer.json', 'lib.php', 'version.php'], $files);
        $this->assertSame('<?php // generated', $this->remoteGit("show $commit:version.php"), 'Ignored files are in the release.');

        // It builds on the commit of the plugin, and is on no branch, so the branches have not changed.
        $this->assertSame($this->sha, $this->remoteGit("rev-parse $commit^"));
        $this->assertSame('', $this->remoteGit("branch --contains $commit"));
        $this->assertSame($branches, $this->remoteGit('for-each-ref refs/heads'));
        $this->assertSame('github-actions[bot]', $this->remoteGit("log -1 --format=%an $commit"));
    }

    // The checkout of the plugin is not changed by making the commit.
    public function test_the_plugin_checkout_is_untouched(): void {
        [$status, $output] = $this->tag();
        $this->assertSame(0, $status, $output);

        $this->assertSame('', trim($this->shell('git -C ' . escapeshellarg($this->plugin) . ' status --porcelain --ignored')));
        $this->assertSame($this->sha, trim($this->shell('git -C ' . escapeshellarg($this->plugin) . ' rev-parse HEAD')));
        $this->assertFileDoesNotExist("{$this->plugin}/version.php");
    }

    // The same release is the same commit, so building it again is not a problem.
    public function test_running_again_is_the_same_commit(): void {
        [$status, $output] = $this->tag();
        $this->assertSame(0, $status, $output);
        $first = $this->outputValue('commit');

        [$status, $output] = $this->tag();

        $this->assertSame(0, $status, $output);
        $this->assertStringContainsString('is already on', $output);
        $this->assertSame($first, $this->outputValue('commit'));
        $this->assertSame($first, $this->remoteGit('rev-parse refs/tags/v20261223.9.2'));
    }

    // A tag on another commit means the version was not bumped, or the release is not what it was.
    public function test_a_different_release_with_the_same_version_fails(): void {
        $this->tag();
        $tagged = $this->remoteGit('rev-parse refs/tags/v20261223.9.2');
        file_put_contents("{$this->release}/lib.php", '<?php // changed');

        [$status, $output] = $this->tag();

        $this->assertNotSame(0, $status);
        $this->assertStringContainsString('Tag v20261223.9.2 already exists on another commit', $output);
        $this->assertSame($tagged, $this->remoteGit('rev-parse refs/tags/v20261223.9.2'));
    }

    public function test_a_tag_on_the_source_commit_fails(): void {
        $this->shell('git -C ' . escapeshellarg($this->plugin) . ' push -q ' . escapeshellarg('file://' . $this->remote) . ' HEAD:refs/tags/v20261223.9.2');

        [$status, $output] = $this->tag();

        $this->assertNotSame(0, $status);
        $this->assertStringContainsString('already exists on another commit', $output);
    }

    public function test_an_invalid_version_pushes_nothing(): void {
        file_put_contents("{$this->release}/composer.json", json_encode(['version' => '1.2.3']));

        [$status, $output] = $this->tag();

        $this->assertNotSame(0, $status);
        $this->assertStringContainsString('composer.json needs a YYYYMMDD.XX[.YY] version', $output);
        $this->assertSame('', $this->remoteGit('tag'));
    }

    private function outputValue(string $name): string {
        preg_match('/^' . $name . '=(.*)$/m', file_get_contents("{$this->workspace}/output"), $matches);
        return $matches[1] ?? '';
    }
}
