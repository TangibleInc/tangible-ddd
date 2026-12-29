#!/usr/bin/env bash
# Release artifact check of tangible/ddd (register 1.1, 1.5 and section 8
# wave 4, packaging):
#
#   tests/Compat/release-artifact.sh [ref]     (default HEAD)
#
# Lists `git archive <ref> | tar t` of the repository in the CURRENT directory
# and fails when the archive a consumer would vendor carries a development
# path (tests, docs, tools, examples, ddd-symfony, ddd-conformance, any
# package's tests; of docs/ and .claude/ only the consumer documents a consumer's
# AGENTS.md links to may ship), or lacks a runtime path: the root manifest and plugin
# file, the version-unique loader entry, the winner autoloader and load
# diagnostics, the compat alias map, the self-consume shim, and the matched
# ddd-core + ddd-wp pair (sources, manifests and ddd-core's MySQL schema).
#
# Needs git and tar; no network, no PHP.

set -euo pipefail

REF="${1:-HEAD}"
git rev-parse --verify -q "$REF^{commit}" >/dev/null || { echo "FAIL $REF is not a commit"; exit 1; }

LIST="$(git archive --format=tar "$REF" | tar -tf -)"
fail=0

# The version-unique loader entry is named after the plugin header's version.
version="$(git show "$REF:tangible-ddd.php" 2>/dev/null \
  | sed -n 's/^[[:space:]]*\*[[:space:]]*Version:[[:space:]]*\([^[:space:]]*\).*/\1/p' | head -1)"
slug="${version//./_}"

# Only the consumer skill and its guides ship.
leaks="$(printf '%s\n' "$LIST" | grep -E '^(tests|docs|tools|examples|\.github|\.claude)/|^packages/(ddd-symfony|ddd-conformance)/|^packages/[^/]+/tests/' | grep -v '/$' | grep -v -x -E 'docs/(agents|modeling-rules|consumer-design-interview|eventing-lanes|consistency-and-recovery|consumer-modules|wiring-a-consumer|declared-behaviours|intents)\.md|\.claude/skills/tangible-ddd/SKILL\.md' || true)"
if [ -n "$leaks" ]; then
  while IFS= read -r path; do
    echo "FAIL shipped: $path"
  done <<< "$leaks"
  fail=1
else
  echo "ok   no tests/, tools/, examples/, packages/ddd-symfony/, packages/ddd-conformance/ or packages/*/tests/ in the archive, and of docs/ and .claude/ only the consumer guides"
fi

required=(
  tangible-ddd.php
  composer.json
  "loader/tangible-ddd-${slug:-MISSING_VERSION}.php"
  loader/winner-autoloader.php
  loader/load-diagnostics.php
  compat/aliases.php
  ddd-wordpress/self/index.php
  packages/ddd-core/composer.json
  packages/ddd-core/src/
  packages/ddd-core/schema/mysql8/
  packages/ddd-wp/composer.json
  packages/ddd-wp/src/
  packages/ddd-wp/wordpress/
  docs/agents.md
  docs/consumer-design-interview.md
  docs/consistency-and-recovery.md
  docs/eventing-lanes.md
  docs/consumer-modules.md
  docs/wiring-a-consumer.md
  docs/declared-behaviours.md
  docs/intents.md
  docs/modeling-rules.md
  .claude/skills/tangible-ddd/SKILL.md
)
for path in "${required[@]}"; do
  if [ "${path%/}" != "$path" ]; then
    # a directory: at least one file under it
    if printf '%s\n' "$LIST" | awk -v p="$path" 'index($0, p) == 1 && $0 !~ /\/$/ { found = 1 } END { exit !found }'; then
      echo "ok   $path"
    else
      echo "FAIL missing: $path"
      fail=1
    fi
  elif grep -q -x -F -- "$path" <<< "$LIST"; then
    # (a here-string, not `printf | grep -q`: grep -q exits at the first
    # match, printf then dies of SIGPIPE, and pipefail made a hit a miss)
    echo "ok   $path"
  else
    echo "FAIL missing: $path"
    fail=1
  fi
done

if [ "$fail" -ne 0 ]; then
  echo "release artifact of $REF: FAIL"
  exit 1
fi
echo "release artifact of $REF: ok ($(printf '%s\n' "$LIST" | grep -c -v '/$') files)"
