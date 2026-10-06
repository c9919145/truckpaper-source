#!/usr/bin/env bash
# Deploy TruckPaper to Render, end to end.
#
# These steps have to happen in a specific order, and running them by hand is
# how you end up with a full catalogue that nobody can sign in to. Running one
# script keeps the account import attached to the seed.
#
# Required in the environment:
#   RENDER_API_KEY       from https://render.com/docs/api
#   RENDER_SERVICE_ID    the service to deploy to (see: --list)
#   TP_DB_HOST TP_DB_PORT TP_DB_NAME TP_DB_USER TP_DB_PASS
#   R2_PUBLIC_BASE       optional; e.g. https://pub-xxxx.r2.dev
#
# Usage:
#   scripts/deploy.sh --list      list your Render services
#   scripts/deploy.sh --check     preflight only, changes nothing
#   scripts/deploy.sh             full deploy
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

RENDER_API="${RENDER_API:-https://api.render.com/v1}"

say() { printf '\n\033[1m==> %s\033[0m\n' "$*"; }
ok()  { printf '    \033[32mok\033[0m    %s\n' "$*"; }
bad() { printf '    \033[31mFAIL\033[0m  %s\n' "$*"; }
die() { bad "$*"; exit 1; }

need() { command -v "$1" >/dev/null 2>&1 || die "$1 is required ($2)"; }

render_get() {
  curl -sS -H "Authorization: Bearer ${RENDER_API_KEY:-}" -H 'Accept: application/json' "$RENDER_API/$1"
}

# ------------------------------------------------------------------ helpers

# schema.sql carries a CREATE DATABASE / USE pair that docker-compose needs and
# that managed MySQL rejects: Aiven, PlanetScale and friends provision the
# database themselves and the app user has no CREATE privilege. So the same
# file is reused, with just those two lines dropped.
strip_db_directives() {
  grep -vE '^[[:space:]]*(CREATE[[:space:]]+DATABASE|USE[[:space:]]+)' admin/inc/schema.sql
}

apply_schema() {
  need mysql "brew install mysql-client"
  say "6/8  Apply the schema to ${TP_DB_NAME}@${TP_DB_HOST}"
  strip_db_directives | mysql \
    --host="$TP_DB_HOST" --port="${TP_DB_PORT:-3306}" \
    --user="$TP_DB_USER" --password="$TP_DB_PASS" \
    --database="$TP_DB_NAME" \
    --default-character-set=utf8mb4
  ok "schema applied (CREATE DATABASE/USE stripped for managed MySQL)"
}

run_php() {
  # Runs a project PHP script against the REMOTE database.
  #
  # TP_DB_TRANSPORT=tcp is not optional: the local .env declares a unix socket,
  # and simply unsetting TP_DB_SOCKET is not enough because .env refills it.
  # Without this, a production seed silently writes to the database on this Mac
  # and reports success.
  env TP_DB_TRANSPORT=tcp TP_DB_SOCKET= \
    TP_DB_HOST="$TP_DB_HOST" \
    TP_DB_PORT="${TP_DB_PORT:-3306}" \
    TP_DB_NAME="$TP_DB_NAME" \
    TP_DB_USER="$TP_DB_USER" \
    TP_DB_PASS="$TP_DB_PASS" \
    php "$@"
}

migrate_data() {
  say "7/8  Seed listings and import accounts into ${TP_DB_NAME}"

  run_php admin/inc/seed.php
  ok "listings seeded (js/data.js regenerated from the live DB)"

  # Refuse to run an import that would leave production with no accounts.
  # The export is one REPLACE INTO per row, so that is what to count.
  local rows users admins resets
  rows=$(grep -c '^REPLACE INTO' deploy/accounts.sql 2>/dev/null || true)
  users=$(grep -c '^REPLACE INTO \`users\`' deploy/accounts.sql 2>/dev/null || true)
  admins=$(grep -c '^REPLACE INTO \`admin_users\`' deploy/accounts.sql 2>/dev/null || true)
  resets=$(grep -c '^REPLACE INTO \`password_resets\`' deploy/accounts.sql 2>/dev/null || true)

  if [ "${users:-0}" -lt 30 ] || [ "${admins:-0}" -lt 1 ]; then
    die "deploy/accounts.sql has only ${users:-0} users / ${admins:-0} admins. Regenerate it: php scripts/export_accounts.php"
  fi
  ok "account export present ($users users, $admins admins, ${resets:-0} resets)"

  run_php admin/inc/import_accounts.php deploy/accounts.sql
  ok "accounts imported"

  say "    accounts.sql is a plaintext password dump — delete it once verified"
  if [ "${KEEP_ACCOUNT_EXPORT:-0}" != "1" ]; then
    shred -u deploy/accounts.sql 2>/dev/null || rm -f deploy/accounts.sql
    ok "deploy/accounts.sql shredded"
  fi
}

# -------------------------------------------------------------------- steps

check_db() {
  need mysql "brew install mysql-client"
  say "3/8  Database reachable"
  if mysql --host="$TP_DB_HOST" --port="${TP_DB_PORT:-3306}" \
       --user="$TP_DB_USER" --password="$TP_DB_PASS" \
       -e 'SELECT 1' "$TP_DB_NAME" >/dev/null 2>&1; then
    ok "$TP_DB_USER@$TP_DB_HOST/$TP_DB_NAME accepts connections"
  else
    die "cannot reach $TP_DB_USER@$TP_DB_HOST/$TP_DB_NAME — check host, port, user, password and that your IP is allowed"
  fi
}

sync_env_to_render() {
  say "4/8  Push environment variables to Render"
  need jq "brew install jq"
  local group="${RENDER_ENV_GROUP:-$RENDER_SERVICE_ID}"
  local key val body code
  for entry in \
    "TP_DB_HOST:$TP_DB_HOST" \
    "TP_DB_PORT:${TP_DB_PORT:-3306}" \
    "TP_DB_NAME:$TP_DB_NAME" \
    "TP_DB_USER:$TP_DB_USER" \
    "TP_DB_PASS:$TP_DB_PASS" \
    "TP_SECURE_COOKIES:1" \
    "TP_IMAGE_BASE:${R2_PUBLIC_BASE:-}"
  do
    key="${entry%%:*}"; val="${entry#*:}"
    body=$(jq -nc --arg k "$key" --arg v "$val" '[{key:$k, value:$v}]')
    code=$(curl -sS -o /dev/null -w '%{http_code}' -X PUT \
      -H "Authorization: Bearer $RENDER_API_KEY" \
      -H 'Content-Type: application/json' \
      -d "$body" "$RENDER_API/env-vars/$group/$key")
    case "$code" in
      2*) ok "$key synced" ;;
      *)  bad "$key sync returned HTTP $code" ;;
    esac
  done
  note_site_url
}

# TP_SITE_URL is the origin Render gave the service, so cookies and canonical
# links agree. Set it after the first successful deploy.
note_site_url() {
  local url
  url=$(render_get "services/$RENDER_SERVICE_ID" | jq -r '.serviceDetails.url // empty')
  [ -n "$url" ] && [ "$url" != "null" ] && ok "public origin: $url"
}

trigger_and_wait() {
  say "5/8  Trigger deploy and wait for the build"
  local trigger status
  trigger=$(curl -sS -X POST \
    -H "Authorization: Bearer $RENDER_API_KEY" \
    -H 'Content-Type: application/json' \
    -d '{"clearCache":"do_not_clear"}' \
    "$RENDER_API/services/$RENDER_SERVICE_ID/deploys" | jq -r '.id // empty')

  if [ -z "$trigger" ]; then
    bad "could not create a deploy — Render should still pick up the push"
    return 0
  fi
  ok "deploy $trigger created"

  for _ in $(seq 1 120); do
    status=$(render_get "services/$RENDER_SERVICE_ID/deploys/$trigger" | jq -r '.status // "unknown"')
    case "$status" in
      live)
        ok "deploy is live"
        return 0 ;;
      build_failed|update_failed|canceled|deactivated)
        bad "deploy $status"
        render_get "services/$RENDER_SERVICE_ID/deploys/$trigger" \
          | jq -r '.deployStatus[]? | "      \(.when // ""): \(.text)"' | tail -25
        return 1 ;;
    esac
    printf '    %s\r' "$status"
    sleep 15
  done
  bad "timed out waiting for the build (last status: $status)"
  return 1
}

verify_public() {
  say "8/8  Verify the public origin"
  local url="${BASE_URL:-}"
  if [ -z "$url" ]; then
    url=$(render_get "services/$RENDER_SERVICE_ID" | jq -r '.serviceDetails.url // empty')
  fi
  url="${url%/}"
  [ -n "$url" ] && [ "$url" != "null" ] || { bad "could not determine the public URL"; return 1; }
  echo "    $url"
  php scripts/verify_deploy.php "$url"
  echo
  echo "    If TP_SITE_URL is not yet set to $url , re-run to make"
  echo "    secure cookies and canonical links agree with the origin."
}

preflight() {
  say "1/8  Local integrity"
  php scripts/audit_dockerfile.php | tail -2
  php scripts/validate_render_yaml.php | tail -2
  php scripts/verify_deploy.php "${BASE_URL:-http://localhost}" | tail -3

  say "2/8  Required environment"
  local v missing=0
  for v in RENDER_API_KEY RENDER_SERVICE_ID TP_DB_HOST TP_DB_NAME TP_DB_USER TP_DB_PASS; do
    if [ -n "${!v:-}" ]; then ok "$v is set"; else bad "$v is NOT set"; missing=1; fi
  done
  [ "$missing" -eq 0 ] || die "set the variables above, then re-run --check"

  need jq "brew install jq"
  if render_get "services/$RENDER_SERVICE_ID" | jq -e '.id' >/dev/null 2>&1; then
    ok "Render service $RENDER_SERVICE_ID reachable"
  else
    die "service $RENDER_SERVICE_ID not found — check the API key and service id"
  fi
  check_db
}

list_services() {
  say "Render services"
  need jq "brew install jq"
  render_get services | jq -r '.[] | [.id, .name, .type, (.serviceDetails.url // "-")] | @tsv' \
    | while IFS=$'\t' read -r id name type url; do
        printf '    %-22s %-10s %-38s %s\n' "$name" "$type" "$id" "$url"
      done
}

case "${1:-}" in
  --list) list_services ;;
  --check) preflight ;;
  "")
    preflight
    sync_env_to_render
    trigger_and_wait
    apply_schema
    migrate_data
    verify_public
    ;;
  *)
    echo "usage: $0 [--list|--check]" >&2
    exit 2
    ;;
esac