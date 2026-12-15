#!/bin/sh
# Lists the files a local change touches, one per line, for `make test-changed` and
# `make check-changed`. Runs on the host, where git is: the containers only see src/.
#
# Usage, from the core's root:
#   sh src/scripts/changed-files.sh            the core: paths from the core's root (src/…)
#   sh src/scripts/changed-files.sh <module>   src/modules/<module>: paths from the module's root
#
# The change is everything since the branch left origin/main (its merge base), committed or not,
# plus new files git does not ignore. Deleted files are listed too: the tests that name them are
# the ones a deletion breaks. Without origin/main (a module never fetched) it falls back to HEAD,
# that is, only what is not committed yet.

set -eu

MODULE="${1:-}"
case "$MODULE" in
    '') DIR=. ;;
    *[!a-z0-9-]*)
        echo "Invalid module name: '$MODULE'" >&2
        exit 1
        ;;
    *) DIR="src/modules/$MODULE" ;;
esac

if ! git -C "$DIR" rev-parse --git-dir > /dev/null 2>&1; then
    echo "$DIR is not a git repository" >&2
    exit 1
fi

if BASE="$(git -C "$DIR" merge-base HEAD origin/main 2> /dev/null)"; then
    :
else
    echo "No origin/main in $DIR: only the changes not committed yet are listed" >&2
    BASE=HEAD
fi

{
    git -C "$DIR" diff --name-only "$BASE"
    git -C "$DIR" ls-files --others --exclude-standard
} | sort -u
