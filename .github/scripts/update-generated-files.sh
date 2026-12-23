#!/usr/bin/env bash
# Usage: bash update-generated-files.sh <plugin-dir> [--check|--commit]
# Regenerates the files of a plugin that are made from its composer.json, using moodle-plugin-ci:
#
# * version.php, and the moodle-plugin/COMPONENT entry in the provide section of composer.json.
# * thirdpartylibs.xml, and the hash of composer.lock, which changes with every version of the plugin. They are made in a
#   copy of the plugin, so the plugin gets no vendor/, and Moodle stays in its composer.json. The dependencies that are
#   installed are the ones in composer.lock, with composer install, so they only depend on composer.json and the lock.
# * composer.lock, but only when there is none, or it cannot install composer.json (moodle-plugin-ci exits with 3), as
#   then the dependencies are resolved afresh with composer update. This is the only time that versions change.
#
# Without an option the files are only updated.
# --check   Fails if any of the files are not what they should be, and says what to run. A lock that cannot install
#           composer.json is a failure, and is not made again. The regenerated files are left in the checkout.
# --commit  Commits the files if they changed, and pushes the commit to the branch in PUSH_BRANCH. The plugin must be a
#           git checkout of that branch. Without a token that can start workflows, GitHub does not run any for the commit.
#           GH_TOKEN is used to push, and REMOTE_URL can say where to push to instead of GitHub. Needs GITHUB_REPOSITORY.
#
# Needs moodle-plugin-ci, composer, rsync and git on the PATH.
set -euo pipefail

mode=update
if [ "$#" -eq 2 ]; then
    case "$2" in
        --check) mode=check ;;
        --commit) mode=commit ;;
        *) echo "Unknown option: $2" >&2; exit 1 ;;
    esac
elif [ "$#" -ne 1 ]; then
    echo "Usage: bash update-generated-files.sh <plugin-dir> [--check|--commit]" >&2
    exit 1
fi
plugin_dir="$(cd "$1" && pwd)"
files=(version.php thirdpartylibs.xml composer.json composer.lock)

# Whether the given files differ from the last commit. Files that git does not know yet, or ignores, count as changes.
changed() {
    git -C "$plugin_dir" add -f --intent-to-add "$@"
    ! git -C "$plugin_dir" diff --quiet HEAD -- "$@"
}

# --force, because the version.php of the plugin is likely to exist, and is replaced when it is out of date.
moodle-plugin-ci composer-build --force "$plugin_dir"

work_dir="$(mktemp -d)"
trap 'rm -rf "$work_dir"' EXIT
rsync -a --exclude=.git --exclude=/vendor "$plugin_dir/" "$work_dir/"
status=0
moodle-plugin-ci composer-build --force --vendor "$work_dir" || status=$?
if [ "$status" -eq 3 ]; then
    if [ "$mode" = check ]; then
        echo "::error::composer.lock is missing, or cannot install composer.json. Run 'moodle-plugin-ci composer-build --force --update-lock' on the plugin, and commit it."
        exit 1
    fi
    echo "::notice::composer.lock is missing, or cannot install composer.json, so the dependencies are resolved afresh."
    moodle-plugin-ci composer-build --force --update-lock "$work_dir"
elif [ "$status" -ne 0 ]; then
    exit "$status"
fi
cp "$work_dir/thirdpartylibs.xml" "$work_dir/composer.lock" "$plugin_dir/"

if [ "$mode" = check ]; then
    if changed "${files[@]}"; then
        git -C "$plugin_dir" --no-pager diff HEAD -- "${files[@]}"
        echo "::error::The generated files are out of date with composer.json. Run 'moodle-plugin-ci composer-build --force --vendor' on a copy of the plugin, copy back ${files[*]}, and commit them. A pull request does this."
        exit 1
    fi
    echo "The generated files are up to date."
    exit 0
fi

if [ "$mode" = update ]; then
    exit 0
fi

: "${PUSH_BRANCH:?PUSH_BRANCH is needed to commit}"
if ! changed "${files[@]}"; then
    echo "The generated files are up to date."
    exit 0
fi

git -C "$plugin_dir" add -f -- "${files[@]}"
git -C "$plugin_dir" -c user.name="github-actions[bot]" -c user.email="41898282+github-actions[bot]@users.noreply.github.com" \
    commit --quiet -m "Update generated files from composer.json" -- "${files[@]}"

remote="${REMOTE_URL:-${GITHUB_SERVER_URL:-https://github.com}/${GITHUB_REPOSITORY}.git}"
if [ -n "${GH_TOKEN:-}" ]; then
    # The token is only given to the git command that uses the remote, so it is not left in the checkout.
    auth_header="AUTHORIZATION: basic $(printf 'x-access-token:%s' "${GH_TOKEN}" | base64 -w 0)"
    echo "::add-mask::${auth_header}"
    export GIT_CONFIG_COUNT=1 GIT_CONFIG_KEY_0="http.${GITHUB_SERVER_URL:-https://github.com}/.extraheader" GIT_CONFIG_VALUE_0="${auth_header}"
fi
if ! git -C "$plugin_dir" push --quiet "$remote" "HEAD:refs/heads/${PUSH_BRANCH}"; then
    echo "::error::Failed to push the generated files to ${PUSH_BRANCH}. The calling workflow most likely lacks 'permissions: contents: write', or the branch has new commits."
    exit 1
fi
if [ "${AUTO_COMMIT_TOKEN_SET:-}" = false ]; then
    echo "::notice::Pushed with the default token, so GitHub holds the checks for the new commit until someone approves them. Give the workflow an AUTO_COMMIT_TOKEN secret with a token that can push, to have them run as soon as it is pushed."
fi
echo "Pushed the generated files to ${PUSH_BRANCH}."
