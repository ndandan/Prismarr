#!/usr/bin/env bash
# Seeds the smoke stack's fresh database: setup done, one admin user, one
# Radarr and one Sonarr instance and the UniFi settings, all pointing at the
# stub. Called by run.sh after `prismarr` is healthy. Raw SQL on purpose: the app
# has no console command that creates users or instances, and the suite must
# not add test-only code to symfony/.
set -euo pipefail
cd "$(dirname "$0")"
: "${SMOKE_PASSWORD:?run via run.sh}"

app() { docker compose -p prismarr-smoke -f docker-compose.smoke.yml exec -T -u www-data -w /var/www/html prismarr "$@"; }
sql() { app php bin/console dbal:run-sql --no-interaction "$1" >/dev/null; }

STUB=http://stub:8080
# The `auto` hasher verifies any password_hash() bcrypt hash.
HASH=$(app env P="$SMOKE_PASSWORD" php -r 'echo password_hash(getenv("P"), PASSWORD_BCRYPT);')

sql "INSERT INTO setting (name, value, updated_at) VALUES
  ('setup_completed', '1', datetime('now')),
  ('unifi_url', '$STUB/unifi', datetime('now')),
  ('unifi_api_key', 'smoke-key', datetime('now')),
  ('unifi_site', 'default', datetime('now'))"

sql "INSERT INTO \"user\" (email, roles, password, display_name, created_at) VALUES
  ('smoke@example.test', '[\"ROLE_ADMIN\"]', '$HASH', 'Smoke', datetime('now'))"

sql "INSERT INTO service_instance (type, slug, name, url, api_key, is_default, enabled, position, created_at, updated_at) VALUES
  ('radarr', 'radarr-1', 'Radarr', '$STUB/radarr', 'smoke-key', 1, 1, 0, datetime('now'), datetime('now')),
  ('sonarr', 'sonarr-1', 'Sonarr', '$STUB/sonarr', 'smoke-key', 1, 1, 0, datetime('now'), datetime('now'))"

# The app booted (and may have warmed caches) before these rows existed.
app php bin/console cache:pool:clear --all --no-interaction >/dev/null
echo "seed: done"
