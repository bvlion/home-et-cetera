#!/usr/bin/env bash

set -euo pipefail

if [[ "$RELEASE_TAG" != cadence-xs-v?* ]] ||
    ! git check-ref-format "refs/tags/$RELEASE_TAG"; then
    echo 'Specify a valid cadence-xs-v* release tag.' >&2
    exit 1
fi

if [[ "$GITHUB_EVENT_NAME" == push ]]; then
    printf 'ref=%s\n' "$PUSHED_COMMIT" >> "$GITHUB_OUTPUT"
else
    printf 'ref=refs/tags/%s\n' "$RELEASE_TAG" >> "$GITHUB_OUTPUT"
fi
