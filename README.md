# Reusable Workflows

Thanks to the new GitHub Actions feature called "Reusable Workflows" we can now reference an existing workflow with a single line of configuration rather than copying and pasting from one workflow to another.

This massively reduces the amount of boilerplate setup in each plugin to the bare minimum and also means that we can maintain and revise our definition of best practice in one place and have all the Moodle plugins inherit improvements in lock step. Mostly these shared actions in turn wrap the Moodle plugin CI scripts:

https://moodlehq.github.io/moodle-plugin-ci/

## :rocket: Quick start

For most plugins, you'll want to go through this checklist:

1. Ensure branch section in `README.md` describes correct versions supported
2. Supported range in `version.php` has been configured correctly
3. Workflow file has been added `.github/workflows/ci.yml` and configured
4. CI badge has been properly added in the `README.md`

Some examples of usage: [tool_mfa](https://github.com/catalyst/moodle-tool_mfa#branches), [tool_dataflows](https://github.com/catalyst/moodle-tool_dataflows/#branches)


### Configure support range

Each plugin should have a measurable range of versions supported. It's recommended and ensures a predictable test range.

1. Open `version.php` in your plugin repository
2. Set the `$plugin->supported`* as the range the plugin supports, which then determines the versions the workflow tests for.

```php
# version.php
$plugin->supported = [35, 402];
```
This example will run a matrix of tests from `MOODLE_35_STABLE` to `MOODLE_402_STABLE` - [see full test matrix here](.github/actions/matrix/matrix_includes.yml).

Any number _greater_ than the [latest available stable branch](https://github.com/moodle/moodle/branches/active) will automatically include the [main branch](https://github.com/moodle/moodle/tree/main) for testing

\* For more info on the `$plugin->supported` field, please see https://docs.moodle.org/dev/version.php


### Add the workflow

For most cases, this following demonstrates how your workflow file would typically look.

Create `.github/workflows/ci.yml` with the below template in your plugin
repository.
```yaml
# .github/workflows/ci.yml
name: ci

on: [push, pull_request]

jobs:
  ci:
    uses: catalyst/catalyst-moodle-workflows/.github/workflows/ci.yml@main
    # Required if you plan to publish (uncomment the below)
    # secrets:
      # MOODLE_MARKETPLACE_TOKEN: ${{ secrets.MOODLE_MARKETPLACE_TOKEN }}
    with:
      # Any further options in this section
```
For how to set up the secret, please see the [_How does this automate releases_](#how-does-this-automate-releases) section below.

You can add extra options to disable checks that you might not want, or to add additional dependencies under the `with` field. For example:
```yaml
    with:
      disable_behat: true
      disable_grunt: true
      extra_plugin_runners: 'moodle-plugin-ci add-plugin catalyst/moodle-local_aws'
```


#### `with` options

Below lists the available inputs which are _all optional_:

| Inputs                   | Description                                                                                                                                                                              |
|--------------------------|------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------|
| codechecker_max_warnings | To fail on warnings, set this to 0                                                                                                                                                       |
| extra_plugin_runners     | Command to install more dependencies                                                                                                                                                     |
| disable_behat            | Set `true` to disable behat tests. Behat runs once per branch, on PostgreSQL, with the highest PHP (the lowest PHP for the oldest branch).                                                                |
| disable_phpdoc           | Set `true` to disable phpdoc tests.                                                                                                                                                      |
| disable_phpcs            | Set `true` to disable phpcs (codechecker) tests.                                                                                                                                         |
| disable_phplint          | Set `true` to disable phplint tests.                                                                                                                                                     |
| disable_phpunit          | Set `true` to disable phpunit tests. Without plugin test directories, plugin unit tests are skipped but privacy tests still run.                                                          |
| enable_mssql             | Set `true` to add SQL Server PHPUnit jobs. Disabled by default due to higher matrix cost and lower usage; uses SQL Server 2017 or 2019 according to the Moodle branch minimum. |
| enable_composer_publish  | Publish the Composer package after successful tests on pushes to protected `MOODLE_*_STABLE` or `*-catalyst` branches, and wait for the GitLab publish pipeline to pass (needs the `COMPOSER_BASE_URL`, `COMPOSER_PROJECT_ID`, `COMPOSER_TRIGGER_TOKEN` and `COMPOSER_API_TOKEN` secrets; the API token needs `read_api` on the target project, and the job fails if any secret is missing). Does nothing with `composer_source`, which is published to Packagist instead. Defaults to `true`. |
| composer_source | The plugin is defined by its `composer.json`: its `version.php`, `thirdpartylibs.xml` and `provide` entry are made from it and committed to pull requests, and the release ZIP has its `vendor/` dependencies in it. The GitLab publish is skipped, as Packagist serves the tag. Defaults to `false`. |
| disable_grunt            | Set `true` to disable grunt.                                                                                                                                                             |
| disable_mustache         | Set `true` to disable mustache.                                                                                                                                                          |
| disable_master           | If `true`, this will skip testing against moodle/master branch                                                                                                                           |
| disable_release          | If `true`, this will skip the release job                                                                                                                                                     |
| disable_ci_validate      | If `true`, this will skip moodle-plugin-ci validate checks                                                                                                                               |
| subplugin_version_policy | `bump_parent` (default) also requires a parent version bump when a subplugin changes. `individual` checks each plugin on its own. |
| release_version_policy | `none` or `match_version` (default), which requires `$plugin->release` to equal `$plugin->version` in each checked `version.php`. |
| disable_version_bump_check | If `true`, this will skip pull-request version bump enforcement checks                                                                                                                   |
| enable_phpmd             | If `true`, to enable phpmd                                                                                                                                                               |
| release_branches         | Name of the non-standardly named branch which should run the release job                                                                                                                 |
| moodle_branches          | Specify the MOODLE_XX_STABLE branch you specifically want to test against. This is _not_ recommended, and instead you should configuring a supported range.                              |
| min_php                  | The minimum php version to test. Set this to support the minimum php version supported by the plugin. Defaults to '7.4', however more recent Moodle branches only test higher versions.  |
| ignore_paths             | Specify custom paths for CI to ignore. Third party libraries are ignored by default. |

### Running with dependencies
If you'd require to run your workflow against specific versions of a plugin you depend on, then you can specify a branch you'd like to run each job against. Like following:   

```yaml
jobs:
  moodle41:
    uses: catalyst/catalyst-moodle-workflows/.github/workflows/ci.yml@main
    with:
      disable_phpunit: true
      moodle_branches: MOODLE_401_STABLE
      extra_plugin_runners:
        moodle-plugin-ci add-plugin danmarsden/moodle-mod_attendance --branch MOODLE_401_STABLE

  moodle42:
    uses: catalyst/catalyst-moodle-workflows/.github/workflows/ci.yml@main
    with:
      disable_phpunit: true
      moodle_branches: MOODLE_402_STABLE
      extra_plugin_runners:
        moodle-plugin-ci add-plugin danmarsden/moodle-mod_attendance --branch MOODLE_402_STABLE
```

An example can be found here - https://github.com/danmarsden/moodle-block_attendance/blob/main/.github/workflows/ci.yml

### Add CI badge

With badges, we will be able to see at a glance from the plugin's `README.md` whether or not the plugin is in a good state for usage.

```
[![ci](https://github.com/[user]/[plugin]/actions/workflows/ci.yml/badge.svg?branch=[branch])](https://github.com/[user]/[plugin]/actions/workflows/ci.yml?branch=[branch])
```

Please update `[USER]`, `[PLUGIN]` and `[BRANCH]` in the example above. This goes under the plugin title. Here is an example:

```
[![ci](https://github.com/catalyst/moodle-tool_excimer/actions/workflows/ci.yml/badge.svg?branch=MOODLE_35_STABLE)](https://github.com/catalyst/moodle-tool_excimer/actions/workflows/ci.yml?branch=MOODLE_35_STABLE)
</a>
```

which renders as:

[![ci](https://github.com/catalyst/moodle-tool_excimer/actions/workflows/ci.yml/badge.svg?branch=MOODLE_35_STABLE)](https://github.com/catalyst/moodle-tool_excimer/actions/workflows/ci.yml?branch=MOODLE_35_STABLE)

## How does this automate tests?
When you call the reusable ci, it will:
1. a check to see what versions of moodle should run, based on the `version.php` file included in the plugin repository.
2. This will then build out the combination of tests to run, performing the tests based on the __MOODLE_XX_STABLE__ version affected and will handle any version specific caveats and run a more optimally configured test suite for you.

To view or modify the full matrix, please see it here: [.github/actions/matrix/matrix_includes.yml](.github/actions/matrix/matrix_includes.yml)

With `composer_source: true`, the plugin is defined by its `composer.json`. Its `version.php`, its `thirdpartylibs.xml`, its
`composer.lock` and the `moodle-plugin/COMPONENT` entry in the `provide` section of `composer.json` are made from it by
[moodle-plugin-ci](https://github.com/catalyst/moodle-plugin-ci/blob/main-catalyst/docs/ComposerBuild.md)
(`composer-build`), which says which properties of `composer.json` it reads. They are committed to the plugin, and the
workflow keeps them up to date:

* **Pull requests** run the tests, and update the generated files. If they changed, they are committed to the branch of
  the pull request by the `generate_files` job. A commit that was pushed with the default token is attributed to
  `github-actions[bot]`, and GitHub holds the checks for it as `action_required` until someone approves them, so they do not
  run by themselves. To have them run as soon as the commit is pushed, give the workflow an `AUTO_COMMIT_TOKEN` secret,
  which is a token that can push to the branches (a personal access token with write access to the contents of the
  repository, or the token of a GitHub App). The commit is still authored by the bot, but the push is by the owner of the
  token, who is trusted. A pull request of a
  fork cannot be pushed to, so it fails when the files are out of date instead. The tests themselves always make
  `version.php` again from `composer.json` first, so they are of what `composer.json` says.
* **Pushes** do not run any tests, as they ran on the pull request. A push to a branch that is released from (a
  `MOODLE_*_STABLE` branch, `main`, or a branch that ends with `release_branches`) makes a release, if `composer.json`
  changed, and releases are enabled. A push to any other branch does nothing. Block pushes to the stable branches with
  branch protection, so they only get merges.

The dependencies are the ones in the `composer.lock` of the plugin, which is installed with `composer install`, so the
versions of a release are the ones that were tested in the pull request. They never change by themselves, and there is
nothing to drift: the same lock always gives the same `thirdpartylibs.xml`. The lock is made again with `composer update`
in exactly one case, when a pull request needs it because there is no lock, or it cannot install `composer.json` (a
requirement was added or changed). Its hash also changes with every version of the plugin, as it covers the `version` and
the `provide` entry, and that is made again without changing a package. The lock is of `composer.json` without `moodle/lms`,
which is not a package to install, so it is made in a copy of the plugin, and only the files that are generated are
copied back.

A release first checks that all of the generated files are what `composer.json` and the lock say, and fails when they are
not, or the lock cannot install `composer.json`. It does not make a lock, as the dependencies would not be the tested
ones. The commit is the release for Composer, so a Composer repository such as Packagist can serve it from its
`v<composer version>` tag, which is made on the commit that is released and is a tag like any other. The Moodle plugin ZIP
is built from the same commit, without development files such as `.github` (`moodle-plugin-ci clean`, which is only of the
copy that becomes the ZIP), and with its dependencies: the production `vendor/` dependencies of the lock, and a
`thirdpartylibs.xml` of those. It is uploaded as the `moodle-zip-release` workflow artifact, and attached to a GitHub
release of the tag, as `COMPONENT-VERSION.zip`. Building the same commit again replaces the file of the release, while a tag
that is on another commit fails the job, because the version was not bumped.

The calling workflow must grant `permissions: contents: write`, to push the generated files and to make the release.

The same ZIP is then sent to the Moodle Marketplace by the `marketplace_release` job, which downloads the
`moodle-zip-release` artifact and submits it as a new version of the plugin with the
[Marketplace API](https://moodledev.io/general/community/plugincontribution/marketplace-api/moodle-marketplace-api). The
ZIP is sent as it is, so the Marketplace gets the dependencies in it. This is why the `moodlehq/moodle-plugin-release`
workflow is not used: it makes its own ZIP of the tag with `git archive`, which has no `vendor/`. The Marketplace reads
the build number, release name, maturity and Moodle versions out of the `version.php` in the ZIP. The release notes are of
the changelog of the plugin (the first of `CHANGES.md`, `CHANGELOG.md` and the like, in the order of the plugin-release
workflow), cut to the 10000 characters that the Marketplace takes, and the tag, branch and repository of the release are
sent too. The job is separate from the GitHub release, so each can be run again on its own, but a version that the
Marketplace already has is refused, so the job fails when run again for it. It needs the `MOODLE_MARKETPLACE_TOKEN` secret,
and without it nothing is sent, with a warning.

Without `composer_source`, the release is the same, except that the plugin is as it is in the repository (with whatever
`vendor/` it has), the version is the `$plugin->version` of its `version.php` and the tag is `v<$plugin->version>`.

Nothing is published to the GitLab Composer repository for a plugin that is defined by its `composer.json`: the
`composer_publish` job only runs when `composer_source` is `false`. Packagist is the Composer repository instead. It has no
job, as it finds the new `v<composer version>` tag itself, through the webhook of the GitHub repository, once the package is
submitted to it.

moodle-plugin-ci is installed in the jobs that use the snapshot images by putting the code of the branch under test over
the copy in the snapshot, which is quick and needs no new snapshots. The other jobs install it from git with the
[install-plugin-ci](.github/plugin/install-plugin-ci/action.yml) action, which uses the `main-catalyst` branch unless it is
given another.

## How does this automate releases?

Every plugin is released the same way. Whenever the version changes on a release branch (e.g. __main__ / __MOODLE_XX_STABLE__) (`version.php`, or `composer.json` with `composer_source`), a `v<version>` git tag is created on the commit, a GitHub release of the tag is made with the Moodle plugin ZIP attached, and that same ZIP is sent to the Moodle Marketplace. The ZIP is the plugin without development files such as `.github`; with `composer_source` it also has its `vendor/` dependencies. Tests run only on pull requests (pre-merge); pushes only run releases.

The Composer package is published in one place only: to the GitLab Composer repository when `composer_source` is `false` (`enable_composer_publish`), and to Packagist, from the tag, when it is `true`.

The `MOODLE_MARKETPLACE_TOKEN` secret must be set to release to the Marketplace. Without it the GitHub release is still made, and the Marketplace step is skipped with a warning.

The calling workflow must grant `permissions: contents: write` so the tag and release can be created. If the tag already exists on a different commit (version not bumped), the release job fails.

To configure the secret, create a repository secret named `MOODLE_MARKETPLACE_TOKEN` in your plugin's **Settings > Secrets** section, holding your Moodle Marketplace access token.
* For the latest branch/stable releases on the Marketplace we **MUST** bump plugin version (e.g. by date).
* For the __older stables__ with closed groups, the version **MUST** be a <ins>**micro bump**</ins>.

## How does the version bump check work?
On pull requests targeting a `MOODLE_XX_STABLE` branch, the workflow runs `moodle-plugin-ci version` against the PR base and head code:
1. The policy is `latest` when the PR base is the highest `MOODLE_XX_STABLE` branch in the repository, otherwise `frozen`. Versions are compared by major (first digit) then minor (remaining digits), so `MOODLE_401_STABLE` is 4.1 and `MOODLE_311_STABLE` is 3.11.
2. The plugin is checked at the PR base and head commits, and the version bump is validated against the base.
3. Subplugins are detected automatically from `db/subplugins.json`: each subdirectory of a listed subplugin type path with a `version.php` is checked the same way. With `subplugin_version_policy: bump_parent` (default), a changed or removed subplugin also requires the parent plugin to be bumped. With `individual`, each plugin is checked on its own and removing a subplugin does not require a parent bump.
4. With `release_version_policy: match_version`, the `$plugin->release` value in each checked `version.php` must equal `$plugin->version`. The default is `match_version`.

## Common concerns / issues

### Core patches
If you need to apply core patches to the moodle code to allow the plugin to work on older versions missing API support, this can be achieved by outputting
an appliable diff to a file, in the `patch` directory in the top level of the repo. The version for a particular branch should be named `MOODLE_XX_STABLE.diff` in line with the naming of the branch. To generate a diff, these patches can be manually applied to the target branch, and a diff from the remote generated by doing `git format-patch MOODLE_XX_STABLE --stdout > my/plugin/path/patch/MOODLE_XX_STABLE.diff`.

### amd / grunt bundling issues

Depending on your supported range, you might encounter an issue which outputs something along the lines of `File is stale and needs to be rebuilt`. The brief reason for this, is that along the way, Moodle has updated the way it bundles JS/CSS files, which results in different outputs across Moodle versions.

To fix this, you'll need to rebundle the relevant files, on the <ins>highest supported version of Moodle</ins> for your plugin's support range. For example, if the plugin supports up to __Moodle 4.0__, you'll need to bundle the changes, while on the `MOODLE_400_STABLE` branch of Moodle, and then commit those changes.

__NOTE:__ This may involve having a clean copy of Moodle and installing the plugin code to run the necessary commands to rebuild the _stale_ files.

Grunt docs: https://docs.moodle.org/dev/Grunt#Running_grunt

### Testing changes
Changes can be tested by using another plugin repository that uses these workflows.

Simply change the repository/branch it pulls from:

```yml
uses: catalyst/catalyst-moodle-workflows/.github/workflows/ci.yml@my-custom-branch
```

and specify the same branch as a `with` parameter:

```yml
with:
  internal_workflow_branch: 'my-custom-branch'
```
