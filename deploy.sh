#!/usr/bin/env bash
#
# Phase G (G0b) — one-command deploy for a Cosmopolitan Governance App instance.
#
# Stands up a fresh instance from a code checkout: writes .env (unique container
# prefix + host ports, and a FRESH APP_KEY so a clone NEVER shares another
# instance's ballot-encryption / signed-URL keys), brings the Docker stack up,
# migrates, and — optionally — adopts a host as a read-only MIRROR in one step.
#
# Idempotent (safe to re-run) and clone-identity-safe (every fresh deploy mints
# its own APP_KEY, and `federation:init` mints its own Ed25519 server_id in its
# own database, so two instances are never the same identity).
#
# Examples:
#   ./deploy.sh                                    # default ports (8080/5432/5173)
#   ./deploy.sh --with-etl                         # a FOUNDER node that will import map data (incl. Raspberry Pi)
#   ./deploy.sh --public-url https://earth.example.org --with-etl   # a PUBLIC (cloud/VPS) node, TLS + Matrix
#   ./deploy.sh --prefix fcm --nginx-port 8082 --pg-port 5434 --vite-port 5175 \
#               --join http://host.docker.internal:8081 --key handle.secret
#
set -euo pipefail

PREFIX="fc"
NGINX_PORT="8080"
PG_PORT="5432"
VITE_PORT="5173"
SELF_URL=""
PROJECT=""
SEED=""
JOIN_URL=""
JOIN_KEY=""
CLONE_REKEY=""
WITH_ETL=""
PUBLIC_URL=""
MEDIA_IP=""
TLS_INTERNAL=""

usage() {
  sed -n '2,24p' "$0" | sed 's/^# \{0,1\}//'
}

while [[ $# -gt 0 ]]; do
  case "$1" in
    --prefix)      PREFIX="$2"; shift 2;;
    --nginx-port)  NGINX_PORT="$2"; shift 2;;
    --pg-port)     PG_PORT="$2"; shift 2;;
    --vite-port)   VITE_PORT="$2"; shift 2;;
    --self-url)    SELF_URL="$2"; shift 2;;
    --public-url)  PUBLIC_URL="$2"; shift 2;;
    --media-ip)    MEDIA_IP="$2"; shift 2;;
    --project)     PROJECT="$2"; shift 2;;
    --seed)        SEED="1"; shift;;
    --join)        JOIN_URL="$2"; shift 2;;
    --key)         JOIN_KEY="$2"; shift 2;;
    --clone-rekey) CLONE_REKEY="1"; shift;;
    --with-etl)    WITH_ETL="1"; shift;;
    --tls-internal) TLS_INTERNAL="1"; shift;;   # rehearsal: the box signs its own certificates
    -h|--help)     usage; exit 0;;
    *) echo "Unknown option: $1" >&2; usage; exit 1;;
  esac
done

# ── PUBLIC (cloud / VPS) MODE ────────────────────────────────────────────────
# --public-url turns a LAN-shaped deploy into an internet-facing one. It is the ONLY
# place the box's permanent public identity is set, because three of these values are
# LOCKED once the stack has booted once:
#   * MATRIX_DOMAIN      — Synapse writes it into every event; changing it orphans every
#                          @user:domain identity. There is no rename.
#   * FEDERATION_SELF_URL— peers PIN it at handshake; changing it re-handshakes the mesh.
#   * APP_URL            — MAS pins it as the OIDC issuer.
# Getting them right BEFORE the first boot is the whole reason this flag exists: a plain
# ./deploy.sh on a cloud box would burn MATRIX_DOMAIN=localhost permanently.
PUBLIC_HOST=""
if [[ -n "$PUBLIC_URL" ]]; then
  PUBLIC_URL="${PUBLIC_URL%/}"
  case "$PUBLIC_URL" in
    https://*) ;;
    http://*)  echo "ERROR: --public-url must be https:// (TLS is required for browser geolocation," >&2
               echo "       secure cookies, and Matrix federation). Got: $PUBLIC_URL" >&2; exit 1;;
    *)         echo "ERROR: --public-url must start with https:// — got: $PUBLIC_URL" >&2; exit 1;;
  esac
  PUBLIC_HOST="${PUBLIC_URL#https://}"
  PUBLIC_HOST="${PUBLIC_HOST%%/*}"
  PUBLIC_HOST="${PUBLIC_HOST%%:*}"
  if [[ -z "$PUBLIC_HOST" || "$PUBLIC_HOST" != *.* ]]; then
    echo "ERROR: --public-url needs a real hostname (e.g. https://earth.example.org)," >&2
    echo "       not an IP or a bare name — Let's Encrypt cannot issue for '$PUBLIC_HOST'." >&2
    exit 1
  fi
  # A public box must never be seeded with demo institutions: institutions:demo-e writes
  # residency confirmations, i.e. MANUFACTURED CONSENT, into an append-only ledger.
  if [[ -n "$SEED" ]]; then
    echo "ERROR: --seed cannot be combined with --public-url. --seed runs institutions:demo-e," >&2
    echo "       which fabricates residents on a public instance. Refusing." >&2
    exit 1
  fi
  # The dev time + role controls can advance constitutional deadlines and file ballots AS a
  # seated member. They are already refused on a federated or peered node, but a PUBLIC box
  # deployed with the key still on is the one path by which a fabricated vote could enter a
  # hash-chained record that other nodes take on trust. Refuse at the door, like --seed.
  # (docs/archive/2026-07/plans/playtest/DEV_TIME_AND_ROLE_CONTROLS.md §4.)
  if [[ -f .env ]] && grep -qiE '^CGA_DEV_TIME=[[:space:]]*(1|true|on|yes)[[:space:]]*$' .env; then
    echo "ERROR: CGA_DEV_TIME is enabled in .env and cannot be combined with --public-url." >&2
    echo "       The dev clock/role controls can file ballots as a seated member; on a public" >&2
    echo "       node that would put a fabricated vote into a record other nodes trust." >&2
    echo "       Set CGA_DEV_TIME=false and re-run." >&2
    exit 1
  fi
  if [[ -f .env ]] && grep -qiE '^CGA_IMPERSONATION=[[:space:]]*(1|true|on|yes)[[:space:]]*$' .env; then
    echo "ERROR: CGA_IMPERSONATION is enabled in .env and cannot be combined with --public-url." >&2
    echo "       Set CGA_IMPERSONATION=false and re-run." >&2
    exit 1
  fi
  # --self-url still wins if given explicitly (overlay transports pass it).
  [[ -z "$SELF_URL" ]] && SELF_URL="$PUBLIC_URL"
fi

# FEDERATION_SELF_URL: the callback URL peers reach THIS box at. `host.docker.internal` is a
# machine-RELATIVE alias — a remote peer resolves it to ITSELF, so it only works for two instances
# on ONE host. On a real machine, advertise this host's LAN IP instead, so a plain `./deploy.sh` on a
# LAN box (Box B) is reachable without anyone remembering --self-url. --self-url always wins (and
# bootstrap.sh passes it for an overlay transport — tailnet/yggdrasil/onion). Fallback stays
# host.docker.internal for a single-host box where no LAN IP is detectable.
detect_lan_ip() {
  local ip=""
  # Linux (iproute2): the source IP the kernel would use to reach the internet = the primary LAN NIC.
  ip=$(ip route get 1.1.1.1 2>/dev/null | awk '{for(i=1;i<=NF;i++) if($i=="src"){print $(i+1); exit}}')
  [[ -z "$ip" ]] && ip=$(hostname -I 2>/dev/null | awk '{print $1}')      # Linux fallback
  [[ -z "$ip" ]] && ip=$(ipconfig getifaddr en0 2>/dev/null)              # macOS fallback
  printf '%s' "$ip"
}
if [[ -z "$SELF_URL" ]]; then
  LAN_IP="$(detect_lan_ip)"
  if [[ -n "$LAN_IP" ]]; then
    SELF_URL="http://${LAN_IP}:${NGINX_PORT}"
  else
    SELF_URL="http://host.docker.internal:${NGINX_PORT}"
  fi
fi
echo "→ FEDERATION_SELF_URL = ${SELF_URL}   (peers reach this box here; override with --self-url)"

cd "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

# The compose PROJECT names the volumes + network. --project wins. Otherwise REUSE the project
# this checkout already runs under: the COMPOSE_PROJECT_NAME a prior run pinned in .env, else
# compose's own default — the directory basename — which is exactly what a bare `docker compose
# up` (get-started / the dev stack) used to build the world. Defaulting to the container PREFIX
# (fc) pointed deploy.sh at a DIFFERENT, empty set of volumes: the world looked gone.
# CONTAINER_PREFIX (container names) stays $PREFIX.
if [[ -z "$PROJECT" ]]; then
  if [[ -f .env ]] && grep -qE '^COMPOSE_PROJECT_NAME=' .env; then
    PROJECT="$(grep -E '^COMPOSE_PROJECT_NAME=' .env | head -1 | cut -d= -f2- | tr -d '"' | tr -d '\r')"
  fi
  # compose normalises the dir name: lowercase, [a-z0-9_-] only.
  PROJECT="${PROJECT:-$(basename "$PWD" | tr '[:upper:]' '[:lower:]' | sed -E 's/[^a-z0-9_-]//g')}"
fi
echo "→ compose project = ${PROJECT}   (volumes/network; override with --project)"

DC=(docker compose -p "$PROJECT")
art() { "${DC[@]}" exec -T app php artisan "$@"; }

# Check the stored Matrix identity BEFORE changing .env or starting any services.
# A different public hostname cannot rename a homeserver. Never erase its databases
# or volume as a deployment recovery step. The probe mounts existing state read-only.
MATRIX_EXISTING="fresh"
PUBLIC_MATRIX_IMAGE="ghcr.io/element-hq/synapse:latest"
if [[ -n "$PUBLIC_URL" ]]; then
  MATRIX_VOLUMES="$(docker volume ls --format '{{.Name}}')" || {
    echo "ERROR: Cannot inspect existing Matrix storage. No deployment changes made." >&2; exit 1;
  }
  if printf '%s\n' "$MATRIX_VOLUMES" | grep -Fxq "${PROJECT}_matrix_data"; then
    MATRIX_EXISTING="$(docker run --rm --network none --read-only --user 0:0 \
      --mount "type=volume,src=${PROJECT}_matrix_data,dst=/matrix-state,readonly" \
      --mount "type=bind,src=$PWD/scripts/deploy/check_public_matrix.py,dst=/deploy-check.py,readonly" \
      --entrypoint python "$PUBLIC_MATRIX_IMAGE" /deploy-check.py name \
      /matrix-state/homeserver.yaml "$PUBLIC_HOST")" || {
      echo "ERROR: Matrix identity check failed. Existing configuration and room data were preserved." >&2
      echo "       Re-run with the original public hostname or use a separate empty installation." >&2
      exit 1
    }
    case "$MATRIX_EXISTING" in
      fresh|existing) ;;
      *) echo "ERROR: Matrix identity inspection returned an unknown state. No deployment changes made." >&2; exit 1;;
    esac
  fi
fi

check_public_matrix_bundle() {
  docker run --rm --network none --read-only --user 0:0 \
    --mount "type=bind,src=$PWD/scripts/deploy/check_public_matrix.py,dst=/deploy-check.py,readonly" \
    --mount "type=bind,src=$1,dst=/bundle,readonly" \
    --entrypoint python "$PUBLIC_MATRIX_IMAGE" /deploy-check.py bundle /bundle "$PUBLIC_HOST" "$PUBLIC_URL"
}

# 1. .env from the template on a fresh checkout.
[[ -f .env ]] || cp .env.example .env

set_env() {
  local key="$1" val="$2"
  if grep -qE "^${key}=" .env; then
    sed -i.bak -E "s#^${key}=.*#${key}=${val}#" .env && rm -f .env.bak
  else
    printf '\n%s=%s\n' "$key" "$val" >> .env
  fi
}

# The database password (setup flow W-0770). .env.example leaves it blank and the compose file
# refuses to start the database without one. A blank value gets a random one chosen on this box.
# A value that is set is never changed: the database volume was made with it.
if [[ -z "$(grep -E '^[[:space:]]*DB_PASSWORD=' .env | tail -1 | cut -d= -f2- | sed 's/#.*//' | tr -d '"[:space:]')" ]]; then
  set_env DB_PASSWORD "$(od -An -N24 -tx1 /dev/urandom | tr -d ' \n')"
  echo "→ Chose a random database password (DB_PASSWORD in .env)."
fi

# The chat, sign-in and call config files hold secrets, so the code carries only their templates.
# A fresh clone needs them before the first start: with a file absent Docker makes an empty folder
# in its place, and the public bundle below has nothing to copy (found on a blank cloud machine,
# W-1040). An existing file is never changed.
for f in docker/livekit/livekit.yaml docker/matrix/appservice/registration.yaml docker/matrix/conf.d/10-cga.yaml docker/matrix/conf.d/20-mas.yaml docker/matrix/mas/config.yaml; do
  [[ ! -d "$f" ]] || rmdir "$f" 2>/dev/null || { echo "ERROR: $f is a folder. Remove it, then run this again." >&2; exit 1; }
done
if [[ -f scripts/ops/seed_node_config.py ]]; then
  python3 scripts/ops/seed_node_config.py --root . || { echo "ERROR: The chat config files were not made (python3 and openssl are needed)." >&2; exit 1; }
fi

set_env CONTAINER_PREFIX   "$PREFIX"
# Pin the compose project so the plain `docker compose exec/down` commands in
# docs/archive/2026-07/FRESH-NODE-START.md resolve to the SAME project this script brought up with `-p "$PROJECT"`.
# Without it, compose derives the project from the directory name and the doc's bare commands miss
# the just-deployed containers. (.env.example deliberately omits this so each git worktree still
# auto-derives its own per-dir project and they never collide.)
set_env COMPOSE_PROJECT_NAME "$PROJECT"
set_env NGINX_HOST_PORT    "$NGINX_PORT"
# Lane sec-box (W-0659): the database is for this node only, so its port always binds the
# local address. A value given with an address keeps only its port number.
PG_PORT="${PG_PORT##*:}"
set_env POSTGRES_HOST_PORT "127.0.0.1:${PG_PORT}"
set_env VITE_HOST_PORT     "$VITE_PORT"
set_env FEDERATION_SELF_URL "$SELF_URL"

if [[ -n "$PUBLIC_URL" ]]; then
  # A public node never carries the dev view-as tool (operator order 2026-09-18; WoS demo
  # box 2026-09-17). config/cga.php defaults cga.impersonation to ON when the key is absent,
  # so a fresh public deploy failed launch:assert-clean ("IMPERSONATION IS ON") although its
  # /dev routes cannot register outside APP_ENV=local. An explicit true was refused at the
  # door above; an absent key is written false here. A key the operator set is left alone.
  if ! grep -qE '^CGA_IMPERSONATION=' .env; then
    set_env CGA_IMPERSONATION false
  fi
  # The public identity. See the --public-url block above for why these are locked.
  set_env APP_URL "$PUBLIC_URL"
  set_env MATRIX_DOMAIN "$PUBLIC_HOST"
  # Matrix delegation: WellKnownController derives "<server_name>:<port>" from APP_URL's
  # port — and an https URL HAS no port, so it emits a bare hostname, which the Matrix spec
  # reads as port 8448, NOT 443. Set it explicitly or remote homeservers dial a closed port.
  set_env MATRIX_DELEGATE_SERVER "${PUBLIC_HOST}:443"
  set_env MATRIX_MAS_ISSUER "https://auth.${PUBLIC_HOST}/"
  set_env LIVEKIT_PUBLIC_URL "wss://rtc.${PUBLIC_HOST}"
  # LiveKit ICE on a cloud box: PIN the advertised media address to the public host's own
  # A-record (the address browsers reach), never STUN. Behind a cloud NAT the VM has no public
  # address on its NIC and STUN returns the OUTBOUND SNAT address, which never routes inbound:
  # "could not validate external IP", "Couldn't connect to the voice server" (WoS 2026-09-08,
  # STUN found 20.25.38.135, inbound is 20.124.10.190). The pin rides the base compose command
  # (--node-ip ${LIVEKIT_NODE_IP}); use_external_ip stays false (the two are mutually exclusive,
  # docs/operator/livekit.md). Derived here from DNS; --media-ip overrides. Idempotent.
  if [[ -z "$MEDIA_IP" ]]; then
    MEDIA_IP="$(getent ahostsv4 "$PUBLIC_HOST" 2>/dev/null | awk 'NR==1{print $1}')"
    [[ -z "$MEDIA_IP" ]] && MEDIA_IP="$(dig +short A "$PUBLIC_HOST" 2>/dev/null | grep -E '^[0-9.]+$' | head -1 || true)"
    [[ -z "$MEDIA_IP" ]] && MEDIA_IP="$(python3 -c "import socket,sys; print(socket.gethostbyname(sys.argv[1]))" "$PUBLIC_HOST" 2>/dev/null || true)"
  fi
  if [[ -n "$MEDIA_IP" ]]; then
    set_env LIVEKIT_NODE_IP "$MEDIA_IP"
    echo "→ LiveKit media address = ${MEDIA_IP}   (the A-record of ${PUBLIC_HOST}; override with --media-ip)"
  else
    echo "  ! Could not resolve ${PUBLIC_HOST} to an IPv4 address. Voice will advertise the default." >&2
    echo "    Re-run with --media-ip <the public address browsers reach> once DNS resolves." >&2
  fi
  if [[ -f docker/livekit/livekit.yaml ]]; then
    sed -i.bak -E 's/^([[:space:]]*use_external_ip:[[:space:]]*).*/\1false/' docker/livekit/livekit.yaml       && rm -f docker/livekit/livekit.yaml.bak
  fi
  # Every internal port binds LOOPBACK on a public box. The host half of a compose port
  # spec accepts a bind address, so this needs no compose edit. Postgres (fc_user/fc_password),
  # raw Synapse, raw MAS and the Vite dev port must never face the internet; the edge proxy
  # is the only public listener. NOTE: livekit's 7881 is hardcoded in docker-compose.yml and
  # cannot be rebound here — it is a media port and is expected to be reachable.
  set_env NGINX_HOST_PORT    "127.0.0.1:${NGINX_PORT}"
  set_env POSTGRES_HOST_PORT "127.0.0.1:${PG_PORT}"
  set_env VITE_HOST_PORT     "127.0.0.1:${VITE_PORT}"
  set_env MATRIX_HOST_PORT   "127.0.0.1:8008"
  set_env MAS_HOST_PORT      "127.0.0.1:8090"
  set_env LIVEKIT_HOST_PORT  "127.0.0.1:7880"
  set_env PUBLIC_HOSTNAME    "$PUBLIC_HOST"
  # A public box is a SERVING box (reads, rooms, login; no ingest, no drawing). Pin the closed
  # 'serving' memory profile so the next `./get-started.sh --rederive` sizes for it: the auto
  # profiles size for etl-led ingest or horizon-led drawing and starve app/postgres/matrix,
  # and 'open' uncaps everything (reclaim-livelock with swap=0; WoS 2026-09-08). An operator
  # pin of 'open' stands. deploy.sh itself never re-derives memory.
  cur_profile="$(grep -E '^CGA_MEM_PROFILE=' .env | head -1 | cut -d= -f2- | tr -d '"' || true)"
  if [[ "$cur_profile" != "open" && "$cur_profile" != "serving" ]]; then
    set_env CGA_MEM_PROFILE serving
    echo "→ Memory profile pinned to 'serving' (apply the caps with: ./get-started.sh --rederive)"
  fi
  set_env ACME_EMAIL         "${ACME_EMAIL:-admin@${PUBLIC_HOST#*.}}"
  # A rehearsal box signs its own certificates and asks no certificate service. A later run without
  # --tls-internal goes to real certificates.
  if [[ -n "$TLS_INTERNAL" ]]; then set_env EDGE_TLS_MODE local_certs; else set_env EDGE_TLS_MODE ""; fi
  # Make every bare `docker compose` command in the runbooks pick up the edge proxy too.
  set_env COMPOSE_FILE "docker-compose.yml:docker-compose.public.yml"
  export COMPOSE_FILE="docker-compose.yml:docker-compose.public.yml"
else
  set_env APP_URL "http://localhost:${NGINX_PORT}"
  # LAN / home box on Linux: LiveKit joins the host network so one box answers BOTH inside the
  # home network (LAN address) and outside it (public address through STUN). On the bridge
  # default a client inside the LAN could only try one pinned address, and a router without
  # NAT loopback drops the public one. Docker Desktop (Windows/macOS) keeps the bridge
  # default: host networking is the VM there. Idempotent.
  if [[ "$(uname -s)" == "Linux" ]]; then
    cur_cf="$(grep -E '^COMPOSE_FILE=' .env 2>/dev/null | head -1 | cut -d= -f2- | tr -d '"' || true)"
    if [[ "$cur_cf" != *docker-compose.livekit-host.yml* ]]; then
      new_cf="${cur_cf:-docker-compose.yml}:docker-compose.livekit-host.yml"
      set_env COMPOSE_FILE "$new_cf"
      export COMPOSE_FILE="$new_cf"
    fi
    set_env LIVEKIT_URL "http://host.docker.internal:7880"
    if [[ -f docker/livekit/livekit.yaml ]]; then
      sed -i.bak -E 's/^([[:space:]]*use_external_ip:[[:space:]]*).*/true/' docker/livekit/livekit.yaml && rm -f docker/livekit/livekit.yaml.bak
      # use_external_ip alone offers ONLY the public address. advertise_internal_ip adds the LAN addresses.
      grep -q 'advertise_internal_ip' docker/livekit/livekit.yaml || sed -i.bak -E 's/^([[:space:]]*)(use_external_ip:.*)$/
advertise_internal_ip: true/' docker/livekit/livekit.yaml && rm -f docker/livekit/livekit.yaml.bak
    fi
    # A box with two cards on one subnet (wired plus Wi-Fi) or Docker bridges offers addresses that
    # pass the ICE check but stall the secure handshake (seen on Defiant 2026-12-01). Offer only the
    # card that carries the default route. Derived from the host, never hard-coded.
    LK_IFACE="$(ip route show default 2>/dev/null | awk '/^default/ {for(i=1;i<=NF;i++) if($i=="dev"){print $(i+1); exit}}')"
    if [[ -n "$LK_IFACE" && -f docker/livekit/livekit.yaml ]] && ! grep -q '^[[:space:]]*interfaces:' docker/livekit/livekit.yaml; then
      sed -i.bak -E "s/^([[:space:]]*)(advertise_internal_ip:.*)$/\1\2\n\1interfaces:\n\1  includes:\n\1    - ${LK_IFACE}/" docker/livekit/livekit.yaml && rm -f docker/livekit/livekit.yaml.bak
    fi
    echo "→ LiveKit on the host network: it answers on the LAN address and the public address"
  fi
fi

# Architecture: the official postgis image is amd64-only; on arm64 (Pi, ARM
# servers, Apple Silicon) use the multi-arch rebuild. amd64 keeps the default.
case "$(uname -m)" in aarch64|arm64) set_env POSTGIS_IMAGE imresamu/postgis:17-3.5 ;; esac

# Matrix homeserver image (Phase K-3). Synapse is the verified default on EVERY arch
# (feature-complete: v12 immutable-creator + appservice + MAS; matrix-org/synapse was archived
# Apr 2024 → maintained image at element-hq, AGPLv3). The lighter Dendrite as the arm64/Pi
# default is DEFERRED to the K3-N rig spike (its v12 / appservice-sole-creator / whitelist support
# is unverified there); until it passes, deploy pulls Synapse everywhere. Override to test Dendrite.
set_env MATRIX_IMPL  synapse
set_env MATRIX_IMAGE ghcr.io/element-hq/synapse:latest
# MAS (the OIDC auth service fronting Synapse, Phase K-3). NOTE: a production deploy must run
# `php artisan matrix:setup` (K3-D) to regenerate the MAS config + the Synapse-shared secret BEFORE
# bringing MAS up — the committed docker/matrix/mas/config.yaml carries DEV-ONLY secrets. So this
# only sets the image; the `mas` service is brought up by matrix:setup, not here.
set_env MAS_IMAGE ghcr.io/element-hq/matrix-authentication-service:latest

# Deployed posture: production + debug off. deploy.sh produces a built-asset
# instance (no Vite/HMR) viewable from any machine on the network; a dev box uses
# `docker compose up` (local + HMR) instead — these .env values only steer the
# stack deploy.sh brings up.
set_env APP_ENV   production
set_env APP_DEBUG false

# The `database` cache store backstops the federation/mesh throttle limiter whenever
# CACHE_STORE ever resolves to `database`. Pin its connection to pgsql so it can never fall
# through to the sqlite default and 500 every /api/federation route. A fresh clone gets this
# from .env.example; setting it here also covers an IN-PLACE upgrade whose pre-existing .env
# predates the key (the cp .env.example above only runs when .env is absent).
set_env DB_CACHE_CONNECTION pgsql
# The queue's single home (same default get-started.sh writes). Set only when absent so an
# operator override stands.
grep -qE '^REDIS_QUEUE_HOST=' .env || set_env REDIS_QUEUE_HOST redis_queue

echo "→ Bringing up the stack (project=${PROJECT}, prefix=${PREFIX}, nginx :${NGINX_PORT})…"
# Explicit service list. Always omit `vite` (dev HMR — a deployed box serves the built
# assets produced at the end). `etl` (the geoBoundaries+WorldPop loader) is OPT-IN via
# --with-etl: a FOUNDING node that will import map data needs it (its image now builds on
# amd64 AND arm64/Raspberry Pi); a mirror ingests no geodata and skips it. nginx starts
# LAST (after the app is healthy + assets built) so compose never aborts the `up` waiting
# on a php-fpm still mid composer-install.
# redis_queue is the queue's single home (REDIS_QUEUE_HOST=redis_queue) and is NOT behind a
# profile, yet it was missing here: a --public-url deploy left it down, the app 500ed
# (getaddrinfo redis_queue) and Horizon looped until a manual `up -d` (WoS 2026-09-08).
SERVICES=(app postgres redis redis_queue horizon scheduler)
[[ -n "$WITH_ETL" ]] && SERVICES+=(etl)
"${DC[@]}" up -d --build "${SERVICES[@]}"

echo "→ Waiting for PostgreSQL…"
# Probe over TCP (-h 127.0.0.1), NOT the Unix socket. On a fresh `down -v` the postgres image runs initdb
# on a TRANSIENT temp-server that listens on the local SOCKET ONLY (listen_addresses='') while it runs
# /docker-entrypoint-initdb.d/init.sql — which CREATEs the matrix/matrix_auth DBs — THEN restarts into the
# real TCP server. A SOCKET probe (psql/pg_isready with no -h) clears on that temp-server BEFORE init.sql
# finishes, so the next step's matrix-DB guard races init.sql and double-CREATEs `matrix` ("duplicate key
# … datname=matrix already exists" → set -e aborts the cold deploy). A TCP probe is invisible to the
# socket-only temp-server, so it clears only once the REAL server is up AND past recovery — by which point
# init.sql has fully run and the matrix DBs already exist, so the guard below correctly skips them.
for _ in $(seq 1 90); do
  if "${DC[@]}" exec -T postgres pg_isready -h 127.0.0.1 -U fc_user -d fair_constitution >/dev/null 2>&1; then break; fi
  sleep 2
done

# Phase K-3: ensure the Matrix + MAS logical DBs exist before the homeserver boots. init.sql
# CREATE DATABASE runs ONLY on a fresh postgres volume; an in-place upgrade with a warm volume
# needs this idempotent guard. Synapse REQUIRES C collation (the server-wide --locale=C gives it).
echo "→ Ensuring the Matrix logical databases…"
for db in matrix matrix_auth; do
  if ! "${DC[@]}" exec -T postgres psql -U fc_user -d fair_constitution -tAc "SELECT 1 FROM pg_database WHERE datname='${db}'" | grep -q 1; then
    "${DC[@]}" exec -T postgres psql -U fc_user -d fair_constitution -c \
      "CREATE DATABASE ${db} WITH OWNER fc_user ENCODING 'UTF8' LC_COLLATE 'C' LC_CTYPE 'C' TEMPLATE template0"
  fi
done

# Bring the homeserver up now that its DB exists (it crash-loops if it boots first).
# NON-FATAL: Matrix is never on the web/cert critical path — nginx depends only on `app`
# and the edge only on nginx — so a Synapse hiccup (e.g. a box that booted once in local
# mode carries a localhost-baked server_name and refuses the new domain) must never abort
# the deploy before the interface + TLS edge come up. Matrix login is wired separately.
if [[ -z "$PUBLIC_URL" ]]; then
  echo "→ Starting the Matrix homeserver…"
  "${DC[@]}" up -d matrix || echo "  ! Matrix homeserver did not start — continuing (docs/operator/matrix.md)." >&2
fi

# Bring up the Matrix Auth Service (MAS) too. The committed docker/matrix/mas config carries DEV-ONLY
# secrets — fine for a LAN rig; a PUBLIC deploy should run `php artisan matrix:setup` first to regenerate
# them. Without this, a fresh founder gets NO Matrix login until `docker compose up -d mas` is run by hand
# (the gap Box B hit). The matrix_auth DB was ensured in the loop above.
# On a PUBLIC box we must NOT start MAS yet: the committed config carries dev-only secrets
# and a localhost issuer. It is started further down, after `matrix:setup` regenerates both.
if [[ -z "$PUBLIC_URL" ]]; then
  echo "→ Starting the Matrix Auth Service…"
  "${DC[@]}" up -d mas || echo "  ! MAS did not start — continuing (Matrix login only; not on the web/cert path)." >&2
fi

# The app entrypoint runs `composer install` on first boot (minutes on a Pi) and
# writes vendor/.installed-hash as its DONE marker. Wait for that STAMP — NOT
# vendor/autoload.php: on a from-scratch (`down -v`) in-container install the
# autoloader file appears BEFORE the framework is fully extracted, so gating on
# it fires the artisan chain against an incomplete vendor/ → a "class not found"
# fatal in key:generate, and nothing after it runs. The stamp is written only
# after `composer install` returns (docker/php/entrypoint.sh), so it reliably
# means "vendor is complete". ~20 min ceiling for a slow Pi cold install.
echo "→ Waiting for the app (composer install)…"
for _ in $(seq 1 240); do
  # Redirect BOTH streams: while the container is mid-init `docker compose exec` prints a
  # transient "FailedPrecondition: init process is not running" to STDOUT, which a lone
  # `2>/dev/null` misses — it then leaks into the deploy log and trips the doc's "copy the
  # error, tell your operator" guidance even though it self-clears on the next iteration.
  if "${DC[@]}" exec -T app test -f vendor/.installed-hash >/dev/null 2>&1; then break; fi
  sleep 5
done

# 2. A FRESH APP_KEY — clone-identity-safe (never reuse the repo's shared dev key).
#
#    CONDITIONAL, and this is load-bearing: APP_KEY is what encrypts
#    instance_settings.private_key_encrypted (the node's Ed25519 federation identity).
#    Rotating it on an ALREADY-KEYED box makes every Crypt::decryptString() throw "MAC is
#    invalid" — the identity is unrecoverable, there is no re-wrap path, and the only exit
#    is federation:init --rotate = a BRAND-NEW server_id that every peer must re-handshake.
#    So: mint a key only when the box has never had one of its own. Detection is exact —
#    a virgin .env carries the committed .env.example key verbatim, so "differs from the
#    example key" means "this box has already been keyed", and we leave it alone. That is
#    what makes re-running this script to update a live node safe.
EXAMPLE_APP_KEY="$(grep -E '^APP_KEY=' .env.example | head -1 | cut -d= -f2-)"
CURRENT_APP_KEY="$(grep -E '^APP_KEY=' .env | head -1 | cut -d= -f2-)"
if [[ -z "$CURRENT_APP_KEY" || "$CURRENT_APP_KEY" == "$EXAMPLE_APP_KEY" ]]; then
  echo "→ Generating a fresh APP_KEY…"
  art key:generate --force
  # A virgin box: no self-owned key yet, so this is a FIRST run. The join step below
  # therefore adopts (keyed cluster:join), never resume.
  HAD_EXISTING_APP_KEY=""
else
  echo "→ Preserving the existing APP_KEY (federation identity intact)."
  # This box already carries its own key = a RERUN of an already-keyed node. The join
  # step below resumes an existing membership first and only adopts if none exists —
  # never re-keying identity on an ordinary rerun.
  HAD_EXISTING_APP_KEY="1"
fi

# 2b. Public rooms start only with a validated matched bundle. Reuse a valid
# bundle on updates: regenerating MAS's encryption key would break existing auth
# records. A fresh install generates into a temporary directory and installs only
# after every sibling file passes; warnings from matrix:setup are not readiness.
if [[ -n "$PUBLIC_URL" ]]; then
  if check_public_matrix_bundle "$PWD"; then
    echo "→ Preserving the existing matched Matrix/MAS/LiveKit credentials."
  else
    if [[ "$MATRIX_EXISTING" == "existing" ]]; then
      echo "ERROR: Existing Matrix configuration needs repair. Its encryption keys and room data were preserved." >&2
      echo "       Restore the matched configuration from this installation before re-running deploy." >&2
      exit 1
    fi
    MATRIX_STAGE="$(mktemp -d "$PWD/.matrix-deploy.XXXXXX")"
    cleanup_matrix_stage() {
      case "${MATRIX_STAGE:-}" in "$PWD"/.matrix-deploy.*) rm -rf -- "$MATRIX_STAGE";; esac
    }
    trap cleanup_matrix_stage EXIT
    mkdir -p "$MATRIX_STAGE/docker/matrix/mas" "$MATRIX_STAGE/docker/matrix/appservice" \
      "$MATRIX_STAGE/docker/matrix/conf.d" "$MATRIX_STAGE/docker/livekit"
    cp .env "$MATRIX_STAGE/.env"
    cp docker/matrix/appservice/registration.yaml "$MATRIX_STAGE/docker/matrix/appservice/registration.yaml"
    cp docker/matrix/conf.d/20-mas.yaml "$MATRIX_STAGE/docker/matrix/conf.d/20-mas.yaml"
    cp docker/livekit/livekit.yaml "$MATRIX_STAGE/docker/livekit/livekit.yaml"
    MATRIX_CONTAINER_STAGE="/var/www/html/${MATRIX_STAGE##*/}"
    echo "→ Preparing the public Matrix/MAS/LiveKit configuration…"
    if ! art matrix:setup --server-name="$PUBLIC_HOST" --issuer="$PUBLIC_URL" \
        --mas-issuer="https://auth.${PUBLIC_HOST}/" \
        --env-path="$MATRIX_CONTAINER_STAGE/.env" \
        --mas-config-path="$MATRIX_CONTAINER_STAGE/docker/matrix/mas/config.yaml" \
        --registration-path="$MATRIX_CONTAINER_STAGE/docker/matrix/appservice/registration.yaml" \
        --mas-synapse-conf-path="$MATRIX_CONTAINER_STAGE/docker/matrix/conf.d/20-mas.yaml" \
        --livekit-config-path="$MATRIX_CONTAINER_STAGE/docker/livekit/livekit.yaml" \
        > "$MATRIX_STAGE/generate.log" 2>&1; then
      echo "ERROR: Public Matrix configuration generation failed. Matrix and MAS were not started." >&2
      exit 1
    fi
    if ! check_public_matrix_bundle "$MATRIX_STAGE"; then
      echo "ERROR: Public Matrix configuration did not pass validation. Matrix and MAS were not started." >&2
      exit 1
    fi
    cp "$MATRIX_STAGE/.env" .env
    cp "$MATRIX_STAGE/docker/matrix/mas/config.yaml" docker/matrix/mas/config.yaml
    cp "$MATRIX_STAGE/docker/matrix/appservice/registration.yaml" docker/matrix/appservice/registration.yaml
    cp "$MATRIX_STAGE/docker/matrix/conf.d/20-mas.yaml" docker/matrix/conf.d/20-mas.yaml
    cp "$MATRIX_STAGE/docker/livekit/livekit.yaml" docker/livekit/livekit.yaml
    cleanup_matrix_stage
    MATRIX_STAGE=""
  fi
fi

# Re-bake the config cache AFTER the last .env writer (key:generate, matrix:setup). A cached
# config overrides .env, and get-started bakes one — so without this the app kept the
# placeholder cga_dev_* tokens while .env and registration.yaml held the minted ones: every
# Matrix call 401 M_UNKNOWN_TOKEN, rooms with no channel (WoS 2026-09-08). Every artisan call
# below (migrate, federation:init, mesh:gates) and the worker restart in step 7 read this cache,
# so it is rebuilt here, before them.
echo "→ Re-baking the config cache with the final .env…"
art config:cache

if [[ -n "$PUBLIC_URL" ]]; then
  echo "→ Starting Synapse + MAS with the validated public configuration…"
  "${DC[@]}" up -d --force-recreate matrix mas
fi

echo "→ Migrating…"
art migrate --force
# Demo-session row capture (scale_demo boxes): a table added by a later migration
# needs the trigger too, so re-run the installer after every migrate. Non-fatal.
art demo:void-expired --install || echo "demo capture install skipped (command missing or failed)"

# A fresh instance needs the constitutional clock registry (CLK-01…21) seeded —
# the scheduler + federation:init's CLK-20 arming depend on it. (DatabaseSeeder
# does NOT include it; it is its own seeder.)
echo "→ Seeding the constitutional clock registry…"
art db:seed --class=ClockRegistrySeeder --force

# 3. Federation identity. EVERY deployed node is federation-capable — the mesh is the
#    point — so this runs UNCONDITIONALLY, not only on --join. A --self-url peer (the
#    discover→handshake path in docs/archive/2026-07/FRESH-NODE-START.md, now that mirror-join is retired)
#    needs it too: without it `federation_enabled` stays false, every /api/federation/*
#    404s, and `mesh:gates` reports "not ready to federate" with no step that fixes it.
#    `federation:init` is idempotent (reuses the existing server_id), mints the identity
#    under the APP_KEY generated above, enables the mesh endpoints, and arms CLK-20.
#    NEVER --rotate on an ordinary run OR on --join: rotating mints a brand-new server_id
#    that every peer must re-handshake, so a plain rerun of an already-admitted node would
#    silently lose its identity. `ensureIdentity()` is a no-op once minted, so plain init
#    is correct for a from-scratch peer, a --self-url peer, AND a --join rerun alike.
#    --rotate is ONLY reached through the explicit --clone-rekey flag: a box CLONED from
#    another carries in a keypair encrypted under the SOURCE's key and MUST re-key so two
#    peers never share an identity. That is an operator's deliberate one-time act, never the
#    packaged join command, so it is opt-in and prints a re-handshake warning.
echo "→ Minting the federation identity…"
if [[ -n "$CLONE_REKEY" ]]; then
  echo "  ! --clone-rekey: rotating the federation identity (new server_id + keypair)." >&2
  echo "    Every peer must RE-HANDSHAKE with this box; its old identity is discarded." >&2
  art federation:init --rotate
else
  art federation:init
fi

# Deploy-side readiness assertion — the backstop the command-level guard can't fully cover.
# mesh:gates exits non-zero on a hard FAIL (federation off / identity not minted), so `set -e`
# aborts HERE rather than shipping a node that 404s every peer. WARN gates (no transport/peer
# yet) do not abort. This is what makes "Step 4 green in one cold pass" enforced, not hoped for.
echo "→ Verifying federation readiness…"
art mesh:gates

# 4. Optional standing demo data.
[[ -n "$SEED" ]] && { echo "→ Seeding demo data…"; art institutions:demo-e || true; }

# 5. Optional join validated here; DISPATCHED in step 8, AFTER the workers reload and nginx
#    is up (see below). A --join needs a --key, so fail fast now rather than after the build.
if [[ -n "$JOIN_URL" ]]; then
  [[ -n "$JOIN_KEY" ]] || { echo "ERROR: --join requires --key handle.secret" >&2; exit 1; }
fi

# 6. Production front-end assets — build ONCE (no Vite at runtime), so the UI
#    renders from any machine on the network (`localhost`-pinned HMR assets would
#    break when opened from another box). A one-shot run of the vite image (node
#    toolchain) writes public/build; removing public/hot makes Laravel resolve
#    assets from that manifest. A dev box uses `docker compose up` → Vite/HMR.
# The one-off build is sized on its OWN, never from the running-service ledger: MEM_VITE in
# .env is the dev server's share of the closed budget (618m on a 16 GB host) and V8 sizes its
# heap from what it sees, so Node died "heap out of memory" (rc=134) and aborted the deploy
# (WoS 2026-09-08). Same derivation as get-started's build_interface: cap = 75% of the memory
# that is free now, between 1536m and 6144m, heap = 75% of the cap, both passed explicitly.
# A build of this interface peaks at 2.3 GB (blank 8 GB machine, 2026-12-16), so a quarter of
# an 8 GB machine was too little. When the free memory does not hold that peak, the background
# workers stop first (3 GB virtual machine, 2026-12-23: the worker held 1 GB and the kernel
# ended the build). Step 7 starts them again, and so does a build that fails.
# Override: DEPLOY_BUILD_MB.
build_cap() {
  local host_mb avail_mb
  host_mb="$(awk '/^MemTotal:/{printf "%d", $2/1024}' /proc/meminfo 2>/dev/null || true)"
  if [[ -z "$host_mb" ]]; then host_mb="$(( $(sysctl -n hw.memsize 2>/dev/null || echo 4294967296) / 1048576 ))"; fi
  avail_mb="$(awk '/^MemAvailable:/{printf "%d", $2/1024}' /proc/meminfo 2>/dev/null || true)"
  if [[ -z "$avail_mb" ]]; then avail_mb=$(( host_mb / 2 )); fi
  build_mb=$(( avail_mb * 75 / 100 ))
}
build_cap
if (( build_mb < 2400 )); then
  echo "→ Little free memory: the background workers stop for the build…"
  "${DC[@]}" stop horizon scheduler || true
  build_cap
fi
if (( build_mb < 1536 )); then build_mb=1536; fi
if (( build_mb > 6144 )); then build_mb=6144; fi
build_mb="${DEPLOY_BUILD_MB:-$build_mb}"
heap_mb=$(( build_mb * 75 / 100 ))
echo "→ Building production front-end assets (one-shot — cap ${build_mb}m, node heap ${heap_mb}m)…"
if ! MEM_VITE="${build_mb}m" "${DC[@]}" run --rm --build --no-deps -e NODE_OPTIONS="--max-old-space-size=${heap_mb}" --entrypoint sh vite -c "npm install --no-audit --no-fund && npm run build"; then
  "${DC[@]}" start horizon scheduler || true
  echo "ERROR: the interface build failed under a ${build_mb}m cap. Run this again with DEPLOY_BUILD_MB set higher." >&2
  exit 1
fi
rm -f public/hot

# 7. Reload the long-lived workers with the FINAL APP_KEY. php-fpm, horizon and
#    scheduler booted in step 1 BEFORE `key:generate` rewrote APP_KEY, so they
#    still hold the OLD key in memory. `federation:init --rotate` then wrote the
#    instance signing keypair to instance_settings.private_key_encrypted under
#    the NEW key — so every web/worker `Crypt::decryptString()` of it throws
#    "MAC is invalid", 500ing the UI and POST /api/federation/sync, while CLI
#    (fresh process = new key) worked the whole time (migrate/init/join). Bounce
#    them so they reload .env before nginx serves a single request.
echo "→ Reloading workers with the final APP_KEY…"
"${DC[@]}" restart app horizon scheduler

# nginx LAST — the app is healthy and public/build exists, so it comes up serving
# the built assets with no startup 502 and nothing to wait on.
echo "→ Starting nginx…"
"${DC[@]}" up -d nginx

# 8. Optional: join a host as a read-only mirror — DISPATCHED here, LAST, on purpose. The seed +
#    audit drain is a multi-GB, ~951k-row transfer; it now runs in the long-running Horizon queue
#    (ClusterJoinJob, timeout=0) so the UI is ALREADY SERVING (nginx up, above) while the transfer
#    proceeds asynchronously, and the worker holds the FINAL APP_KEY (reloaded in step 7) — so
#    Crypt::decryptString of the signing key never 500s the job (the failure documented in step 7).
#    DETECT-AND-BRANCH (mirrors SetupController::joinFromSetup): a FIRST run adopts with the key
#    then dispatches; a RERUN of an already-keyed box RESUMES the existing membership and consumes
#    NO second join-key use, falling through to a keyed adopt only when there is no membership to
#    resume. A rerun NEVER re-keys identity — a departed/rejected membership or an exhausted key
#    fails LOUD with the instruction to mint a fresh key on the host. cluster:join and
#    federation:resume-join both DISPATCH by default (async); the node keeps serving while the
#    resumable, idempotent job drains in the worker (seeded_at short-circuits the seed, the cold
#    cursor resumes the drain — no completed page is replayed).
if [[ -n "$JOIN_URL" ]]; then
  fail_join_loud() {
    echo "ERROR: Cannot (re)join ${JOIN_URL} — no active membership to resume and the join key" >&2
    echo "       was rejected or is exhausted. This box's federation identity was NOT changed." >&2
    echo "       Mint a fresh single-use key ON THE HOST and re-run --join with it:" >&2
    echo "         docker compose exec app php artisan cluster:keys:mint --max-uses=1" >&2
    exit 1
  }

  if [[ -n "$HAD_EXISTING_APP_KEY" && -z "$CLONE_REKEY" ]]; then
    echo "→ Rerun of an already-keyed box — resuming the existing mirror membership…"
    # federation:resume-join exit codes (see FederationResumeJoinCommand): 0 = resumed
    # (dispatched to the long-running queue); 3 = NO membership at all (this box was never a
    # mirror) — adopt with the key; 4 = a DEPARTED/REJECTED membership exists — NEVER silently
    # re-adopt, fail loud. A clone (--clone-rekey) is a fresh node with a new identity, so it
    # adopts, never resumes.
    set +e
    art federation:resume-join
    RESUME_RC=$?
    set -e
    if [[ "$RESUME_RC" -eq 0 ]]; then
      echo "→ Resume dispatched to the long-running queue (no new join-key use)."
    elif [[ "$RESUME_RC" -eq 3 ]]; then
      echo "→ No membership to resume — adopting ${JOIN_URL} with the join key…"
      art cluster:join "$JOIN_URL" --key "$JOIN_KEY" || fail_join_loud
    else
      # rc 4 = a DEPARTED/REJECTED membership (this box left the cluster or was rejected);
      # any other rc = a resume failure. Never silently re-adopt and never rotate identity:
      # fail loud with the mint-a-fresh-key-on-the-host instruction.
      fail_join_loud
    fi
  else
    echo "→ Joining ${JOIN_URL} as a read-only mirror…"
    art cluster:join "$JOIN_URL" --key "$JOIN_KEY" || fail_join_loud
  fi
  echo "  • The seed + drain runs in Horizon; the UI is already serving. Watch progress at"
  echo "    GET /federation/cluster/sync-progress (or the mesh console / setup join page)."
fi

if [[ -n "$PUBLIC_URL" ]]; then
  # The edge proxy terminates TLS and obtains/renews certificates automatically (HTTP-01),
  # so it must start LAST — nginx has to be answering before the ACME challenge is served.
  echo "→ Starting the TLS edge (obtaining certificates — first run takes ~30s)…"
  "${DC[@]}" up -d edge
  # LiveKit SFU (voice/video). Behind the `voice` profile, so start it explicitly. NON-FATAL —
  # voice is off the web/cert path; a live civic room still works for text/presence/agenda/vote
  # without it (the call tile degrades to a clean 503 until a voice.sfu holder is reachable).
  echo "→ Starting the LiveKit SFU (voice/video, media address ${MEDIA_IP:-default})…"
  "${DC[@]}" --profile voice up -d --force-recreate livekit \
    || echo "  ! LiveKit SFU did not start — continuing (voice only; interface + cert unaffected)." >&2
  echo ""
  echo "✓ Instance up — ${PUBLIC_URL}"
  echo ""
  echo "  Matrix server_name : ${PUBLIC_HOST}   (LOCKED — never change it on this box)"
  echo "  Federation URL     : ${SELF_URL}"
  echo ""
  echo "  Next: open ${PUBLIC_URL}/setup and complete the wizard."
  echo "  If the page does not load, certificates are still being issued — give it a minute,"
  echo "  then check:  docker compose logs edge"
  echo ""
  echo "  LIVE ROOM: Matrix + MAS + LiveKit use validated matching credentials. A civic room"
  echo "  (text/presence/agenda/vote) works as soon as login is up. For the VOICE tile, establish"
  echo "  the governed SFU capability once (operator consent):"
  echo "     docker compose exec app php artisan mesh:role request voice.sfu"
  echo "     docker compose exec app php artisan mesh:role approve --proposal=<id> --operator=<you>"
else
  echo "✓ Instance up (production assets) — http://localhost:${NGINX_PORT}"
fi
