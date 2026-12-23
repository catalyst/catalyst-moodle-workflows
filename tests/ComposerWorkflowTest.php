<?php

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * The structure of .github/workflows/ci.yml for plugins that are defined by their composer.json. The scripts that it
 * runs have their own tests.
 */
class ComposerWorkflowTest extends TestCase {
    private array $workflow;

    protected function setUp(): void {
        $this->workflow = Yaml::parseFile(__DIR__ . '/../.github/workflows/ci.yml');
    }

    private function stepNames(string $job): array {
        return array_map(fn(array $step): string => $step['name'] ?? '', $this->workflow['jobs'][$job]['steps']);
    }

    private function step(string $job, string $name): array {
        $index = array_search($name, $this->stepNames($job), true);
        $this->assertNotFalse($index, "$job has no step '$name'");
        return $this->workflow['jobs'][$job]['steps'][$index];
    }

    public function test_the_composer_source_is_opt_in_and_prepares_the_test_checkouts(): void {
        $this->assertFalse($this->workflow['on']['workflow_call']['inputs']['composer_source']['default']);
        foreach (['static', 'grunt', 'phpunit', 'behat'] as $job) {
            $setup = array_values(array_filter(
                $this->workflow['jobs'][$job]['steps'],
                fn(array $step): bool => ($step['uses'] ?? '') === './ci/.github/plugin/setup'
            ));
            $this->assertCount(1, $setup);
            $this->assertSame('${{ inputs.composer_source }}', $setup[0]['with']['composer_source']);
        }
        // The version.php that is committed is made again, so the tests are of what composer.json says.
        $this->assertStringContainsString('composer-build --force', $this->step('prepare_matrix', 'Generate plugin version')['run']);
        $this->assertStringContainsString('composer-build --force head', $this->step('static', 'Generate versions for PR comparison')['run']);
    }

    // Tests are of the pull request. After a merge there is only a release.
    public function test_tests_only_run_on_pull_requests(): void {
        foreach (['static', 'grunt', 'phpunit', 'behat'] as $job) {
            $this->assertStringContainsString("github.event_name == 'pull_request'", $this->workflow['jobs'][$job]['if'], $job);
        }
    }

    public function test_a_push_only_runs_for_the_branches_that_are_released_from(): void {
        $condition = $this->workflow['jobs']['prepare_matrix']['if'];

        $this->assertStringContainsString("github.event_name == 'pull_request'", $condition);
        $this->assertStringContainsString("endsWith(github.ref, '_STABLE')", $condition);
        $this->assertStringContainsString("github.ref == 'refs/heads/main'", $condition);
        $this->assertStringContainsString('inputs.release_branches', $condition);
        // No other push does anything, whether or not the branch is protected.
        $this->assertStringNotContainsString('ref_protected', $condition);
        $this->assertStringNotContainsString('-catalyst', $condition);
        $this->assertStringNotContainsString('master', $condition);
    }

    // A fork releases too, whatever its mode: that is a tag and a GitHub release, and only reaches the Marketplace with a token.
    public function test_a_fork_releases_in_either_mode(): void {
        $step = $this->step('prepare_matrix', 'Check if currently on a publishable branch');

        $this->assertStringNotContainsString('fork', $step['run']);
        $this->assertStringNotContainsString('composer_source', $step['run']);
    }

    public function test_pull_requests_commit_the_generated_files_back(): void {
        $job = $this->workflow['jobs']['generate_files'];

        $this->assertStringContainsString("github.event_name == 'pull_request'", $job['if']);
        $this->assertSame('write', $job['permissions']['contents']);
        $checkout = $this->step('generate_files', 'Check out plugin')['with'];
        $this->assertSame('${{ github.event.pull_request.head.ref }}', $checkout['ref']);
        $this->assertSame('${{ github.event.pull_request.head.repo.full_name }}', $checkout['repository']);
        $this->assertFalse($checkout['persist-credentials'], 'The token is only given to the push.');

        $update = $this->step('generate_files', 'Update generated files');
        $this->assertSame('${{ secrets.AUTO_COMMIT_TOKEN || github.token }}', $update['env']['GH_TOKEN']);
        $this->assertSame('${{ github.event.pull_request.head.ref }}', $update['env']['PUSH_BRANCH']);
        // A pull request of a fork cannot be pushed to, so it is only checked.
        $this->assertStringContainsString("== github.repository && '--commit' || '--check'", $update['env']['MODE']);
        $this->assertStringContainsString('update-generated-files.sh plugin', $update['run']);
        $this->assertArrayHasKey('AUTO_COMMIT_TOKEN', $this->workflow['on']['workflow_call']['secrets']);

        $this->assertLessThan(
            array_search('Update generated files', $this->stepNames('generate_files'), true),
            array_search('Install moodle-plugin-ci', $this->stepNames('generate_files'), true)
        );
    }

    // The release is of what was tested in the pull request, so it needs no tests of its own. A plugin that is defined by its
    // composer.json also needs the generated files to be what composer.json says.
    public function test_the_release_checks_the_generated_files_and_attaches_the_zip(): void {
        $job = $this->workflow['jobs']['release'];

        $this->assertSame('prepare_matrix', $job['needs']);
        $this->assertSame('write', $job['permissions']['contents']);
        $this->assertStringContainsString("release_required == 'true'", $job['if']);
        $this->assertStringNotContainsString('composer_source', $job['if'], 'Every plugin is released.');
        $this->assertSame("\${{ inputs.composer_source && '--composer-source' || '' }}", $job['env']['COMPOSER_SOURCE_FLAG']);

        $names = $this->stepNames('release');
        $order = array_map(fn(string $name) => array_search($name, $names, true), [
            'Install moodle-plugin-ci',
            'Check the generated files are up to date',
            'Build Moodle ZIP',
            'Upload Moodle ZIP',
            'Create GitHub release',
        ]);
        $this->assertNotContains(false, $order);
        $sorted = $order;
        sort($sorted);
        $this->assertSame($sorted, $order, 'The steps are in order.');

        $check = $this->step('release', 'Check the generated files are up to date');
        $this->assertSame('inputs.composer_source', $check['if']);
        $this->assertStringContainsString('update-generated-files.sh plugin --check', $check['run']);
        $this->assertStringContainsString('build-plugin-zip.sh plugin "${RUNNER_TEMP}/plugin-zip" ${COMPOSER_SOURCE_FLAG}', $this->step('release', 'Build Moodle ZIP')['run']);
        $release = $this->step('release', 'Create GitHub release');
        $this->assertStringContainsString('create-github-release.sh plugin "${RUNNER_TEMP}/plugin-zip/moodle-plugin.zip" ${COMPOSER_SOURCE_FLAG}', $release['run']);
        $this->assertSame('${{ github.token }}', $release['env']['GH_TOKEN']);
    }

    // The Marketplace gets the ZIP that was built for the release, not a ZIP that it makes of the tag.
    public function test_the_marketplace_gets_the_zip_of_the_release(): void {
        $job = $this->workflow['jobs']['marketplace_release'];

        $this->assertSame('release', $job['needs']);
        $this->assertSame("needs.release.result == 'success'", $job['if']);
        $this->assertArrayNotHasKey('uses', $job, 'The moodlehq workflow makes its own ZIP, without the dependencies.');
        $this->assertSame("\${{ inputs.composer_source && '--composer-source' || '' }}", $job['env']['COMPOSER_SOURCE_FLAG']);

        $download = $this->step('marketplace_release', 'Download Moodle ZIP');
        $this->assertSame('actions/download-artifact@v4', $download['uses']);
        // The artifact that the release uploaded.
        $upload = $this->step('release', 'Upload Moodle ZIP');
        $this->assertSame($upload['with']['name'], $download['with']['name']);

        $submit = $this->step('marketplace_release', 'Submit to the Moodle Marketplace');
        $this->assertSame('${{ secrets.MOODLE_MARKETPLACE_TOKEN }}', $submit['env']['MOODLE_MARKETPLACE_TOKEN']);
        $this->assertStringContainsString('submit-to-marketplace.sh plugin "${RUNNER_TEMP}/plugin-zip/moodle-plugin.zip" ${COMPOSER_SOURCE_FLAG}', $submit['run']);
        $this->assertArrayHasKey('MOODLE_MARKETPLACE_TOKEN', $this->workflow['on']['workflow_call']['secrets']);

        $names = $this->stepNames('marketplace_release');
        $this->assertLessThan(array_search('Submit to the Moodle Marketplace', $names, true), array_search('Download Moodle ZIP', $names, true));
    }

    // There is one release for every plugin, and composer_source only changes what is in it. The GitLab publish is the one
    // thing that is not for a plugin that is defined by its composer.json, as that goes to Packagist, which has no job as it
    // finds the new tag itself.
    public function test_there_is_one_release_and_only_the_gitlab_publish_depends_on_composer_source(): void {
        $jobs = $this->workflow['jobs'];

        foreach (['prepare_release', 'create_marketplace_tag'] as $legacy) {
            $this->assertArrayNotHasKey($legacy, $jobs);
        }
        $this->assertStringContainsString('inputs.composer_source == false', $jobs['composer_publish']['if']);

        $using = array_keys(array_filter($jobs, fn(array $job): bool => str_contains($job['if'] ?? '', 'composer_source')));
        sort($using);
        $this->assertSame(['composer_publish', 'generate_files'], $using);

        foreach (array_keys($jobs) as $name) {
            $this->assertStringNotContainsStringIgnoringCase('packagist', $name);
        }
    }

    // The plugin of a branch is what is released, so only the copy that becomes the ZIP is cleaned of development files.
    public function test_only_the_zip_is_cleaned(): void {
        $callers = [];
        foreach (glob(__DIR__ . '/../.github/{scripts/*.sh,workflows/*.yml,plugin/*/action.yml}', GLOB_BRACE) as $file) {
            if (preg_match('/moodle-plugin-ci clean\b/', preg_replace('/^\s*#.*$/m', '', file_get_contents($file)))) {
                $callers[] = basename($file);
            }
        }
        $this->assertSame(['build-plugin-zip.sh'], $callers);

        $script = file_get_contents(__DIR__ . '/../.github/scripts/build-plugin-zip.sh');
        $this->assertLessThan(strpos($script, 'composer-build'), strpos($script, 'moodle-plugin-ci clean "$stage_dir"'), 'Cleaned first, then the dependencies.');
        $this->assertGreaterThan(strpos($script, 'rsync'), strpos($script, 'moodle-plugin-ci clean'), 'Cleaned in the copy.');
    }

    // The commit is the release, so nothing is tagged apart from by the release.
    public function test_nothing_makes_a_tag_on_a_commit_that_is_not_released(): void {
        $this->assertFileDoesNotExist(__DIR__ . '/../.github/scripts/tag-composer-release.sh');
        $this->assertStringNotContainsString('tag-composer-release', file_get_contents(__DIR__ . '/../.github/workflows/ci.yml'));
        $this->assertArrayNotHasKey('composer_artifacts', $this->workflow['jobs']);
    }

    // Jobs that run without the snapshot image get moodle-plugin-ci from git, before they use it.
    public function test_jobs_without_snapshot_install_plugin_ci_before_using_it(): void {
        $uses = [
            'prepare_matrix' => 'composer-build',
            'generate_files' => 'update-generated-files.sh',
            'release' => 'update-generated-files.sh',
        ];
        foreach ($uses as $job => $script) {
            $names = $this->stepNames($job);
            $install = array_search('Install moodle-plugin-ci', $names, true);
            $this->assertNotFalse($install, $job);
            $this->assertSame('./ci/.github/plugin/install-plugin-ci', $this->workflow['jobs'][$job]['steps'][$install]['uses']);

            $users = array_keys(array_filter(
                $this->workflow['jobs'][$job]['steps'],
                fn(array $step): bool => str_contains($step['run'] ?? '', $script)
            ));
            $this->assertNotEmpty($users, $job);
            $this->assertGreaterThan($install, min($users), $job);
        }
    }
}
