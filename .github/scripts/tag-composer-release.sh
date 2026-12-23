#!/usr/bin/env bash
# Usage: bash tag-composer-release.sh <plugin-dir> <composer-release-dir>
# Tags the Composer release, so that Composer repositories such as Packagist can serve it from the tag.
#
# A commit is made of the release, with the commit of the plugin as its parent, and the tag v<version> points at it. Only
# the tag is pushed. The commit is on no branch, so the branches of the plugin are not changed, and the tag is the only
# way to reach it. The commit is the same every time it is made from the same release, so it is safe to run again.
#
# <plugin-dir> is the git checkout of the plugin at $GITHUB_SHA. Needs git and php, and GITHUB_REPOSITORY and GITHUB_SHA
# set. GH_TOKEN is used to push, and REMOTE_URL can say where to push to instead of GitHub. The tag name is written to
# $GITHUB_OUTPUT as tag, and the commit as commit.
set -euo pipefail

if [ "$#" -ne 2 ]; then
    echo "Usage: bash tag-composer-release.sh <plugin-dir> <composer-release-dir>" >&2
    exit 1
fi

git_dir="$(cd "$1" && git rev-parse --absolute-git-dir)"
release_dir="$(cd "$2" && pwd)"
remote="${REMOTE_URL:-${GITHUB_SERVER_URL:-https://github.com}/${GITHUB_REPOSITORY}.git}"

version="$(php -r '
    $composer = json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
    $version = $composer["version"] ?? "";
    if (!preg_match("/^\d{8}\.(0|[1-9]\d?)(\.(0|[1-9]\d?))?$/D", $version)) {
        fwrite(STDERR, "composer.json needs a YYYYMMDD.XX[.YY] version.\n");
        exit(1);
    }
    echo $version, "\n";
' "$release_dir/composer.json")"
tag="v${version}"

# The files of the release, without a checkout or the index of the plugin being touched. Ignore rules do not apply:
# the release is everything in its directory.
index="$(mktemp -u)"
trap 'rm -f "$index"' EXIT
export GIT_INDEX_FILE="$index"
tree="$(cd "$release_dir" && git --git-dir="$git_dir" --work-tree="$release_dir" add -A -f . && git --git-dir="$git_dir" write-tree)"
unset GIT_INDEX_FILE

# The author and the date are those of the plugin commit, so the same release is always the same commit.
source_date="$(git --git-dir="$git_dir" log -1 --format=%cI "$GITHUB_SHA")"
commit="$(
    GIT_AUTHOR_NAME="github-actions[bot]" GIT_AUTHOR_EMAIL="41898282+github-actions[bot]@users.noreply.github.com" GIT_AUTHOR_DATE="$source_date" \
    GIT_COMMITTER_NAME="github-actions[bot]" GIT_COMMITTER_EMAIL="41898282+github-actions[bot]@users.noreply.github.com" GIT_COMMITTER_DATE="$source_date" \
    git --git-dir="$git_dir" commit-tree "$tree" -p "$GITHUB_SHA" -m "Composer release ${version}"
)"

if [ -n "${GH_TOKEN:-}" ]; then
    # The token is only given to the git commands that use the remote, so it is not left in the checkout.
    auth_header="AUTHORIZATION: basic $(printf 'x-access-token:%s' "${GH_TOKEN}" | base64 -w 0)"
    echo "::add-mask::${auth_header}"
    export GIT_CONFIG_COUNT=1 GIT_CONFIG_KEY_0="http.${GITHUB_SERVER_URL:-https://github.com}/.extraheader" GIT_CONFIG_VALUE_0="${auth_header}"
fi

# A tag on another commit means the plugin version was not bumped, or the release is not the same as it was.
remote_tag="$(git --git-dir="$git_dir" ls-remote --tags "$remote" "refs/tags/${tag}" "refs/tags/${tag}^{}" | awk '{print $1}' | tail -n 1)"
if [ -n "$remote_tag" ] && [ "$remote_tag" != "$commit" ]; then
    echo "::error::Tag ${tag} already exists on another commit. Bump the plugin version to release."
    exit 1
fi

if [ -z "$remote_tag" ]; then
    git --git-dir="$git_dir" update-ref "refs/tags/${tag}" "$commit"
    if ! git --git-dir="$git_dir" push --quiet "$remote" "refs/tags/${tag}:refs/tags/${tag}"; then
        echo "::error::Failed to push tag ${tag}. The calling workflow most likely lacks 'permissions: contents: write'."
        exit 1
    fi
    echo "Tagged ${tag} as ${commit}."
else
    echo "Tag ${tag} is already on ${commit}."
fi

if [ -n "${GITHUB_OUTPUT:-}" ]; then
    echo "tag=${tag}" >> "$GITHUB_OUTPUT"
    echo "commit=${commit}" >> "$GITHUB_OUTPUT"
fi
