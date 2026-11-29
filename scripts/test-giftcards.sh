#!/usr/bin/env bash
# Runs the picc_giftcard tests inside ddev, against a throwaway SQLite
# database. Never point SIMPLETEST_DB at the site's MariaDB database.
#
# Usage:
#   scripts/test-giftcards.sh                  all gift card tests
#   scripts/test-giftcards.sh --filter Cancel  only tests matching "Cancel"
#
# Core and contrib trigger a long list of deprecation notices. They're
# hidden here. Set SHOW_DEPRECATIONS=1 to see them.
set -uo pipefail
cmd="SIMPLETEST_DB=sqlite://localhost//tmp/picc-giftcard-test.sqlite SIMPLETEST_BASE_URL=http://localhost vendor/bin/phpunit -c html/core html/modules/custom/picc_giftcard/tests $*"
if [ "${SHOW_DEPRECATIONS:-0}" = "1" ]; then
  ddev exec "$cmd"
  exit $?
fi
ddev exec "$cmd" 2>&1 | awk '
  /tests? triggered [0-9]+ deprecations?:/ { skip = 1; next }
  /^(OK|FAILURES!|ERRORS!|Tests:)/ { skip = 0 }
  /^HTML output directory/ { next }
  !skip { print }
'
exit "${PIPESTATUS[0]}"
