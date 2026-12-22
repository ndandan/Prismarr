#!/usr/bin/env bash
# Runs the Playwright smoke suite in a throwaway stack (see smoke/README.md).
#   bash smoke/run.sh                 # whole suite
#   bash smoke/run.sh tests/unifi.spec.ts --headed   # args go to `playwright test`
#   SMOKE_KEEP=1 bash smoke/run.sh    # leave the stack up afterwards
set -euo pipefail
cd "$(dirname "$0")"
export MSYS_NO_PATHCONV=1
# Test-only password for the throwaway database; never a real credential.
export SMOKE_PASSWORD="${SMOKE_PASSWORD:-smoke-only-password-1}"

smoke() { docker compose -p prismarr-smoke -f docker-compose.smoke.yml "$@"; }

# Also on an early failure (build, seed, npm ci), not only after the tests.
cleanup() {
  if [ -z "${SMOKE_KEEP:-}" ]; then smoke --profile run down -v --remove-orphans; fi
}
trap cleanup EXIT

# Always start from an empty database: no leftover users, no login throttling.
smoke --profile run down -v --remove-orphans
# --pull: a stale cached base image can fall below the Dockerfile's PHP floor.
smoke build --pull prismarr
smoke run --rm certs 2>/dev/null
smoke up -d --wait prismarr stub
bash seed.sh

smoke run --rm deps

set +e
# Arguments go to `playwright test` as they are (the runner's entrypoint).
smoke run --rm runner "$@"
rc=$?
# The coverage test is skipped when an earlier test failed; print the stub's
# misses anyway, since a missing fixture is often why that test failed.
missing=$(smoke exec -T stub wget -qO- http://localhost:8080/__smoke/unmatched || true)
if [ -n "$missing" ] && [ "$missing" != "[]" ]; then
  echo "stub: no fixture for: $missing"
fi
set -e

exit $rc
