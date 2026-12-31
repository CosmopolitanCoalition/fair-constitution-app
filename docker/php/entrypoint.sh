#!/bin/bash
# App-container entrypoint: composer auto-install + OPcache pre-warm.
#
# === 1. Composer auto-install on composer.json/composer.lock drift ===
# After `git pull` lands new PHP dependencies, the named `vendor` volume
# still holds the previous install. PHP-FPM boots, Laravel autoloader can't
# resolve the new class, every request 500s. The operator has to know to run
# `docker compose exec app composer install` manually.
#
# We check a sha256 of composer.json + composer.lock against a stamp inside
# the vendor named volume. Match → skip install (no boot regression).
# Mismatch (or stamp missing) → install before continuing.
#
# === 2. OPcache pre-warm via background nginx curl ===
# After `docker compose restart app`, the operator's browser typically hits
# the app ~5-15 seconds later (the time to alt-tab + reload the page). The
# first request that lands on a fresh PHP-FPM process pays a ~5-15 second
# OPcache + framework-parse cost. That cost is what drives the post-restart
# "page hangs forever" symptom: by the time the page-side polling kicks in,
# the framework hasn't compiled yet, polls stack up, and the small worker
# pool saturates.
#
# A single curl fires in the background as soon as nginx is reachable. The
# request travels: curl -> nginx -> PHP-FPM (us) -> Laravel boot -> OPcache
# fills. By the time the operator's browser arrives, the framework files are
# already compiled in shared memory and the response is fast on the first hit.
#
# === Container scope ===
# This entrypoint is for `app` and `horizon` (they share this Dockerfile
# and both have a vendor named volume). The `vite` container has its own
# entrypoint at docker/vite/entrypoint.sh — that one handles npm install
# the analogous way.

set -e

# ── Broken framework cache files ──────────────────────────────────────────
# W-0794: a power cut some seconds after `config:cache` left bootstrap/cache/config.php with zero bytes
# (virtual PC, 2026-12-23). Every command and every page then failed, config:cache too, so the box
# never started again. Each cache file here gives a list. One that does not is removed: Laravel reads the
# settings themselves until the cache is built again. A second look after one second leaves a file
# alone that another container writes at this moment.
cache_file_ok() { php -d opcache.enable_cli=0 -d display_errors=0 -r 'exit(filesize($argv[1]) > 0 && is_array(@include $argv[1]) ? 0 : 1);' "$1" >/dev/null 2>&1; }
for cache_file in "${CGA_BOOT_CACHE:-/var/www/html/bootstrap/cache}"/{config,packages,services}.php; do
    [ -f "$cache_file" ] || continue
    if cache_file_ok "$cache_file"; then continue; fi
    sleep 1
    if [ -f "$cache_file" ] && ! cache_file_ok "$cache_file"; then
        echo "[entrypoint] removed a broken cache file: $cache_file" >&2
        rm -f "$cache_file"
    fi
done
# ── end of broken cache files

# ── Composer auto-install ─────────────────────────────────────────────────
if [ -f /var/www/html/composer.json ]; then
    (
        cd /var/www/html
        STAMP="vendor/.installed-hash"
        WANT="$(cat composer.json composer.lock 2>/dev/null | sha256sum | cut -d' ' -f1)"

        # Serialize across app/horizon/scheduler: all three containers run this
        # entrypoint AND share the vendor named volume, and a FRESH volume boots
        # them simultaneously — three concurrent `composer install`s into one
        # tree corrupt each other's extractions (vanishing temp zips, partial
        # package dirs → "does not appear to be a file nor a folder"). One
        # installer at a time; the others block here, then re-check the stamp
        # under the lock and find the work already done.
        if command -v flock >/dev/null 2>&1; then
            exec 9>"vendor/.install.lock"
            flock 9
        fi

        HAVE="$([ -f "$STAMP" ] && cat "$STAMP" || echo '')"
        # Mirror the vite entrypoint's paranoia probe: if the volume is corrupted
        # such that the autoloader file is missing, force a reinstall even if the
        # hash happens to match an older state.
        NEED=0
        [ "$HAVE" != "$WANT" ] && NEED=1
        [ ! -f "vendor/autoload.php" ] && NEED=1

        if [ "$NEED" = "1" ]; then
            echo "[entrypoint] composer.json drift — running composer install" >&2
            echo "[entrypoint]   stamped: ${HAVE:-<missing>}" >&2
            echo "[entrypoint]   desired: $WANT" >&2
            # Retry in-process: first-boot installs over Docker Desktop's volume
            # layer can fail transiently mid-extraction. Composer resumes cleanly
            # from a partial tree, and retrying here beats dying under set -e —
            # a container exit makes `docker compose up` declare the dependency
            # failed and abandon nginx, even though a restart would have healed.
            ok=0
            for attempt in 1 2 3; do
                if composer install --no-interaction --prefer-dist --no-progress; then
                    ok=1
                    break
                fi
                echo "[entrypoint] composer install attempt ${attempt}/3 failed — retrying in 10s" >&2
                sleep 10
            done
            if [ "$ok" != "1" ]; then
                echo "[entrypoint] composer install failed after 3 attempts — exiting for a container restart" >&2
                exit 1
            fi
            echo "$WANT" > "$STAMP"
            echo "[entrypoint] composer install complete — stamp updated" >&2
        else
            echo "[entrypoint] vendor up to date (hash $WANT) — skipping composer install" >&2
        fi
    )
fi

(
    # Wait for nginx to be reachable AND to successfully proxy a request to
    # PHP-FPM. nginx returns 502 if PHP-FPM isn't ready yet, so a successful
    # GET / means the whole nginx -> app -> Laravel stack is online.
    #
    # Timeout: 60 attempts * 1s sleep = up to 60s. Curl itself waits up to
    # 30s per attempt for the response.
    for i in $(seq 1 60); do
        if curl -fsS -o /dev/null --max-time 30 http://nginx/ 2>/dev/null; then
            echo "[entrypoint] OPcache pre-warm: GET http://nginx/ succeeded after ${i}s" >&2
            break
        fi
        sleep 1
    done
) &

# ── 3. Boot-time cache prewarm dispatch (horizon container only) ───────────
# The HORIZON container dispatches the raster + GeoJSON warm jobs so that app +
# horizon booting together don't double-queue. The jobs run on Horizon's
# `long-running` supervisor; live tile/GeoJSON requests are still served
# synchronously by PHP-FPM (generate-on-miss), so whatever the operator is
# looking at always preempts this background work.
#
# Both jobs are idempotent: rasters:prewarm skips every already-cached tile via
# the file-exists fast-path, and the GeoJSON caches are rememberForever — so a
# normal restart re-dispatch is cheap. They also self-guard on empty data
# (rasters:prewarm → empty land mask → quick exit; geojson:prewarm → "no
# legislatures" → exit), so a fresh instance still in setup warms nothing. This
# mirrors the documented "just re-dispatch on restart" recovery recipe.
# Gate + size the boot prewarm from the Horizon memory ledger. MEM_HORIZON reaches this
# container's env from docker-compose (it was mem_limit-only before, so autoscaleWorkers()
# saw no memory bound and the prewarm fan-out worker-stormed a 16 GB host: dozens of ~24 MB
# php processes, 6 container OOMs a minute at a 2500m cap; WoS 2026-09-08). Each +1 zoom is
# about 4x the tiles, so zoom is the dial: max zoom = 6 + whole GiB of MEM_HORIZON, floor 6,
# cap 12 (2g -> 8, 4g -> 10, 6g and up -> 12). Below 2 GiB (Pi class) there is no boot
# prewarm; live tiles are generated on demand. With no ledger (dev box) the behaviour is
# unchanged: z0-12. CGA_PREWARM=0 disables, CGA_PREWARM=1 forces (derived zoom);
# CGA_PREWARM_MAX_ZOOM overrides the zoom.
prewarm_mem_mb() {
  raw="$(printf '%s' "${MEM_HORIZON:-}" | tr 'A-Z' 'a-z' | tr -d ' ')"
  case "$raw" in
    *g|*gb) printf '%s' "$(( ${raw%%[gb]*} * 1024 ))";;
    *m|*mb) printf '%s' "${raw%%[mb]*}";;
    *k|*kb) printf '%s' "$(( ${raw%%[kb]*} / 1024 ))";;
    ''|*[!0-9]*) printf '0';;
    *) printf '%s' "$(( raw / 1048576 ))";;
  esac
}
case "$*" in
  *horizon*)
    mem_mb="$(prewarm_mem_mb)"
    gib=$(( mem_mb / 1024 ))
    run_prewarm=1
    if [ "${CGA_PREWARM:-}" = "0" ]; then
      run_prewarm=0
    elif [ "${CGA_PREWARM:-}" != "1" ] && [ "$mem_mb" -gt 0 ] && [ "$gib" -lt 4 ]; then
      # Under 4 GiB of Horizon memory (a short host: Pi, repurposed PC) the boot warm
      # reads the raster store for tens of thousands of tiles and saturates the disk.
      # Tiles and map results are generated on first view and then kept.
      run_prewarm=0
    fi
    max_zoom="${CGA_PREWARM_MAX_ZOOM:-}"
    if [ -z "$max_zoom" ]; then
      if [ "$mem_mb" -le 0 ]; then max_zoom=12; else max_zoom=$(( 6 + gib )); fi
      if [ "$max_zoom" -lt 6 ]; then max_zoom=6; fi
      if [ "$max_zoom" -gt 12 ]; then max_zoom=12; fi
    fi
    # THE SERVING PROFILE (operator ruling 2026-09-17, serving-boot-prewarm = A):
    # the prewarm worker and the autoscale pool share MEM_HORIZON, and a serving
    # box runs its pool at boot, so the boot prewarm stops at zoom 6 (tiles
    # above it are generated on first view) and is skipped outright while any
    # run is active (`--unless-busy`, App\Support\RunsInFlight). The 6 + GiB
    # rule stands on every other profile. CGA_PREWARM_MAX_ZOOM still overrides.
    unless_busy=""
    if [ "${CGA_MEM_PROFILE:-}" = "serving" ]; then
      if [ -z "${CGA_PREWARM_MAX_ZOOM:-}" ] && [ "$max_zoom" -gt 6 ]; then max_zoom=6; fi
      unless_busy="--unless-busy"
    fi
    if [ "$run_prewarm" = "1" ]; then
      (
        # Wait until the app serves a request (implies Postgres + Redis online)
        # before dispatching — artisan needs the DB to enumerate scopes.
        for i in $(seq 1 90); do
            curl -fsS -o /dev/null --max-time 30 http://nginx/ 2>/dev/null && break
            sleep 1
        done
        cd /var/www/html
        echo "[entrypoint] dispatching raster (z0-${max_zoom}, MEM_HORIZON=${MEM_HORIZON:-unset}, profile=${CGA_MEM_PROFILE:-unset}${unless_busy:+, $unless_busy}) + geojson prewarm to Horizon" >&2
        php artisan rasters:prewarm --min-zoom=0 --max-zoom="$max_zoom" --land-only --queue $unless_busy 2>/dev/null || true
        php artisan geojson:prewarm --queue $unless_busy 2>/dev/null || true
      ) &
    else
      echo "[entrypoint] boot prewarm skipped (MEM_HORIZON=${MEM_HORIZON:-unset} = ${mem_mb} MB; CGA_PREWARM=1 forces it)" >&2
    fi
    ;;
esac

# ── 3b. Hot-index warm (horizon container only) ───────────────────────────
# After a boot the first page per table pays random disk seeks, one by one. On a spinning
# disk that is about 100 a second. db:warm-hot reads the hot indexes sequentially into the
# file cache, up to a quarter of host RAM (2 GB at most), smallest first, and skips while an
# engine run is active. It is cheap on a host with RAM to spare and bounded on a small one.
# CGA_WARM_INDEXES=0 disables it.
case "$*" in
  *horizon*)
    if [ "${CGA_WARM_INDEXES:-1}" != "0" ]; then
      (
        for i in $(seq 1 90); do
            curl -fsS -o /dev/null --max-time 30 http://nginx/ 2>/dev/null && break
            sleep 1
        done
        cd /var/www/html
        php artisan db:warm-hot --unless-busy >/dev/null 2>&1 || true
      ) &
    fi
    ;;
esac

# ── Storage / cache writability on native-Linux bind mounts ───────────────
# The `.:/var/www/html` bind mount preserves the HOST uid (e.g. 1000) on a
# native-Linux host, so php-fpm's worker user (www-data, uid 33) can't write
# storage/ (Blade-compiled views, framework cache, logs) or bootstrap/cache.
# First render then 500s — Blade can't write the compiled view, and Laravel
# can't even write the error to storage/logs/laravel.log ("could not be opened
# in append mode"). The composer install above also writes bootstrap/cache as
# root.
#
# PROBE before chowning: only re-own when www-data genuinely CAN'T write. A
# `chown -R` over a large storage tree (a long-lived dev box accumulates ~500k
# cached tiles) on a Docker Desktop bind mount is pathologically slow and —
# running before `exec` — STALLS php-fpm startup for many minutes → nginx 502.
# On Docker Desktop www-data can already write, so the probe passes and we skip
# the chown entirely (fast boot); on a fresh native-Linux deploy the probe fails
# and the chown runs once over a small fresh tree.
if ! su -s /bin/sh www-data -c 'test -w /var/www/html/storage/logs && test -w /var/www/html/storage/framework && test -w /var/www/html/bootstrap/cache' 2>/dev/null; then
    echo "[entrypoint] storage not writable by www-data — chowning (one-time, native-Linux deploy)" >&2
    chown -R www-data:www-data /var/www/html/storage /var/www/html/bootstrap/cache 2>/dev/null || true
fi

# ── ETL control dir writability (same native-Linux bind-mount class) ──────
# The setup wizard's Map Data step writes scripts/etl/control/request.json for the etl
# supervisor to pick up. That dir is gitignored (runtime-only), so on a fresh clone it
# doesn't exist; on a native-Linux/Pi bind mount the parent is host-owned, so the www-data
# FPM worker can neither create nor write it → the wizard 500s ("Could not create ETL
# control directory"). Ensure it exists and is group-writable by www-data (the etl
# container shares the same dir at /etl/control). Idempotent; cheap (one small dir).
mkdir -p /var/www/html/scripts/etl/control 2>/dev/null || true
chgrp -R www-data /var/www/html/scripts/etl/control 2>/dev/null || true
chmod -R 0775     /var/www/html/scripts/etl/control 2>/dev/null || true

# ── Home file share settings folder (W-0729) ──────────────────────────────
# `php artisan folders:generate` (www-data) writes the share settings into
# storage/app/folders-config; the folders container reads it read-only. When the
# folders container started before the folder existed, Docker made it as root and
# the node could not write it. This step runs as root at every app start (a fresh
# install and every box update restart the app), so it makes the folder with the
# owner www-data before the folders bundle can start, and gives an existing
# root-owned folder back to www-data. The folder is not in git: a box update never
# writes under storage/app.
FOLDERS_CONFIG=/var/www/html/storage/app/folders-config
if [ ! -d "$FOLDERS_CONFIG" ]; then
    mkdir -p "$FOLDERS_CONFIG" 2>/dev/null || true
    chown www-data:www-data "$FOLDERS_CONFIG" 2>/dev/null || true
    chmod 0750 "$FOLDERS_CONFIG" 2>/dev/null || true
fi
if [ -d "$FOLDERS_CONFIG" ] && ! su -s /bin/sh www-data -c "test -w '$FOLDERS_CONFIG'" 2>/dev/null; then
    if chown -R www-data:www-data "$FOLDERS_CONFIG" 2>/dev/null && su -s /bin/sh www-data -c "test -w '$FOLDERS_CONFIG'" 2>/dev/null; then
        echo "[entrypoint] home file share settings folder: the owner was corrected to www-data" >&2
    else
        echo "[entrypoint] home file share settings folder $FOLDERS_CONFIG cannot be written by the app and its owner could not be changed. Give it to www-data on the host." >&2
    fi
elif [ ! -d "$FOLDERS_CONFIG" ]; then
    echo "[entrypoint] home file share settings folder $FOLDERS_CONFIG could not be made. Make it on the host, owned by www-data." >&2
fi

# .env must be readable AND writable by the FPM user. On a host with a
# restrictive umask (e.g. 077) deploy.sh's `cp .env.example .env` yields mode
# 600 owned by the host uid, so www-data can't read it → MissingAppKeyException
# + a silent fallback to the sqlite default → 500 on every web route. (Latent
# until the worker restart forces FPM to re-read .env on a fresh deploy.)
# GROUP-WRITE (660) it for www-data — the setup wizard SELF-CONFIGURES .env
# (operator self-URL, ARCHIVE_PATH / PROTOMAPS_DIR for the map folder) from the
# UI, and the php-fpm pool runs as www-data, so a read-only .env made those
# saves fail with "Could not write .env: permission". Never world-readable — it
# holds the APP_KEY + DB credentials.
# PROBE first, as for the storage folder above: when www-data can already read and write the file,
# nothing is changed. A box keeps the file owned by www-data with the group of the host account
# (33:1000, mode 660), so the host account reads it for docker compose. An unconditional chgrp took
# that group away at every start, and the next compose call of a box update failed with
# "open .env: permission denied" (Defiant, 2026-12-23).
if [ -f /var/www/html/.env ] && ! su -s /bin/sh www-data -c "test -r /var/www/html/.env && test -w /var/www/html/.env" 2>/dev/null; then
    chgrp www-data /var/www/html/.env 2>/dev/null || true
    chmod 660      /var/www/html/.env 2>/dev/null || true
fi

# ── php-fpm sized from the container (web container only) ─────────────────
# The pool used to be a fixed 16 workers and a 256 MB code cache whatever the
# container was given. On a container of about 590 MB that is more than the
# container holds, and the kernel killed php-fpm. The numbers below are derived
# at every start from the memory this container really has, so a resize is
# followed on the next start and the same file fits a small board and a large
# server.
#
#   limit        the container memory limit (cgroup v2, then v1), or host RAM
#                when the container has no limit
#   code cache   a quarter of the limit, 96 to 256 MB (shared by all workers).
#                Measured on the demo box: 1,245 of the app's files used 53 MB, so an
#                eighth (73 MB) left too little room for the rest.
#   budget       80% of the limit, less the code cache
#   workers      budget / memory one worker needs, 2 at least, 4 per core at most
#   request cap  half the budget, 128 MB to 6 GB (memory_limit for web requests)
#
# Each value has an override, set in .env and passed in by docker-compose:
#   CGA_FPM_MEM_PCT       share of the limit php-fpm may plan for (default 80)
#   CGA_FPM_WORKER_MB     memory one worker needs beyond the shared cache (default 64)
#   CGA_FPM_MAX_CHILDREN  the worker count itself
#   CGA_FPM_OPCACHE_MB    the code cache size
#   CGA_FPM_MEMORY_MB     the per-request memory cap
#   CGA_FPM_MAX_REQUESTS  requests a worker serves before it is replaced (default 500)
#   CGA_FPM_DERIVE=0      write nothing; the image defaults apply
# The result is written to two small files that load after the image defaults,
# and one line is logged so the numbers in use are visible in the container log.
fpm_whole() {
    # Print $1 when it is a whole number above zero, else $2.
    case "$1" in
        ''|*[!0-9]*) printf '%s' "$2" ;;
        *) if [ "$1" -gt 0 ]; then printf '%s' "$1"; else printf '%s' "$2"; fi ;;
    esac
}
fpm_limit_mb() {
    host_kb="$(awk '/^MemTotal:/ {print $2; exit}' /proc/meminfo 2>/dev/null || true)"
    host_mb=$(( $(fpm_whole "$host_kb" 0) / 1024 ))
    raw=""
    if [ -r /sys/fs/cgroup/memory.max ]; then
        raw="$(cat /sys/fs/cgroup/memory.max 2>/dev/null || true)"
    elif [ -r /sys/fs/cgroup/memory/memory.limit_in_bytes ]; then
        raw="$(cat /sys/fs/cgroup/memory/memory.limit_in_bytes 2>/dev/null || true)"
    fi
    case "$raw" in
        ''|*[!0-9]*) lim_mb=0 ;;              # "max" or unreadable: no container limit
        *) if [ "${#raw}" -gt 15 ]; then lim_mb=0; else lim_mb=$(( raw / 1048576 )); fi ;;
    esac
    # A limit above host RAM (the cgroup v1 "unlimited" number) is no limit.
    if [ "$lim_mb" -le 0 ] || { [ "$host_mb" -gt 0 ] && [ "$lim_mb" -gt "$host_mb" ]; }; then
        lim_mb="$host_mb"
    fi
    printf '%s' "$lim_mb"
}
case "$*" in
  *php-fpm*)
    if [ "${CGA_FPM_DERIVE:-1}" != "0" ]; then
        limit_mb="$(fpm_limit_mb)"
        if [ "$limit_mb" -gt 0 ]; then
            pct="$(fpm_whole "${CGA_FPM_MEM_PCT:-}" 80)"
            if [ "$pct" -gt 95 ]; then pct=95; fi
            worker_mb="$(fpm_whole "${CGA_FPM_WORKER_MB:-}" 64)"
            cores="$(fpm_whole "$(nproc 2>/dev/null || true)" 1)"

            opcache_mb=$(( limit_mb / 4 ))
            if [ "$opcache_mb" -lt 96 ]; then opcache_mb=96; fi
            if [ "$opcache_mb" -gt 256 ]; then opcache_mb=256; fi
            opcache_mb="$(fpm_whole "${CGA_FPM_OPCACHE_MB:-}" "$opcache_mb")"

            budget_mb=$(( limit_mb * pct / 100 - opcache_mb ))
            if [ "$budget_mb" -lt "$worker_mb" ]; then budget_mb="$worker_mb"; fi

            ceiling=$(( cores * 4 ))
            if [ "$ceiling" -lt 4 ]; then ceiling=4; fi
            children=$(( budget_mb / worker_mb ))
            if [ "$children" -gt "$ceiling" ]; then children="$ceiling"; fi
            if [ "$children" -lt 2 ]; then children=2; fi
            children="$(fpm_whole "${CGA_FPM_MAX_CHILDREN:-}" "$children")"

            start=$(( children / 4 ));  if [ "$start" -lt 1 ]; then start=1; fi
            spare_min=$(( children / 8 )); if [ "$spare_min" -lt 1 ]; then spare_min=1; fi
            spare_max=$(( children / 2 )); if [ "$spare_max" -lt "$start" ]; then spare_max="$start"; fi

            request_mb=$(( budget_mb / 2 ))
            if [ "$request_mb" -lt 128 ]; then request_mb=128; fi
            if [ "$request_mb" -gt 6144 ]; then request_mb=6144; fi
            request_mb="$(fpm_whole "${CGA_FPM_MEMORY_MB:-}" "$request_mb")"
            max_requests="$(fpm_whole "${CGA_FPM_MAX_REQUESTS:-}" 500)"
            # Lane page-abort (W-0672): seconds before php-fpm ends one request. One minute above
            # nginx's fastcgi_read_timeout (3600 s), so no request outlives the time nginx waits.
            # CGA_FPM_TERMINATE_SECONDS=0 turns it off.
            case "${CGA_FPM_TERMINATE_SECONDS:-}" in
                0) terminate_s=0 ;;
                *) terminate_s="$(fpm_whole "${CGA_FPM_TERMINATE_SECONDS:-}" 3660)" ;;
            esac

            pool_file=/usr/local/etc/php-fpm.d/zzz-derived-pool.conf
            ini_file=/usr/local/etc/php/conf.d/zzz-derived.ini
            if {
                printf '; Written by docker/php/entrypoint.sh at container start. Do not edit: set CGA_FPM_* in .env.\n'
                printf '[www]\n'
                printf 'pm = dynamic\n'
                printf 'pm.max_children = %s\n' "$children"
                printf 'pm.start_servers = %s\n' "$start"
                printf 'pm.min_spare_servers = %s\n' "$spare_min"
                printf 'pm.max_spare_servers = %s\n' "$spare_max"
                printf 'pm.max_requests = %s\n' "$max_requests"
                printf 'request_terminate_timeout = %ss\n' "$terminate_s"
                printf 'php_value[memory_limit] = %sM\n' "$request_mb"
            } > "$pool_file" 2>/dev/null && {
                printf '; Written by docker/php/entrypoint.sh at container start. Do not edit: set CGA_FPM_OPCACHE_MB in .env.\n'
                printf 'opcache.memory_consumption = %s\n' "$opcache_mb"
            } > "$ini_file" 2>/dev/null; then
                echo "[entrypoint] php-fpm derived: limit ${limit_mb} MB, ${cores} core(s) -> ${children} workers x ${worker_mb} MB, code cache ${opcache_mb} MB, request cap ${request_mb} MB, recycle after ${max_requests} requests, end a request after ${terminate_s} s (0 = never)" >&2
            else
                echo "[entrypoint] php-fpm derive: could not write the pool files; the image defaults apply" >&2
            fi
        else
            echo "[entrypoint] php-fpm derive: memory limit not readable; the image defaults apply" >&2
        fi
    fi
    ;;
esac

# ── The code cache of command-line PHP is off ─────────────────────────────
# The queue service and the clock run PHP from the command line: `artisan horizon` starts one
# process for the master, one for each supervisor and one for each worker, and `schedule:work`
# starts one for each scheduled command. With opcache.enable_cli = 1 each of these processes
# makes its OWN shared-memory code cache. No other process can read it, so nothing is shared
# and nothing is saved: every process still compiles every file once.
# Measured on Voyager, 2026-12-16 (PHP 8.4, Laravel started, 978 files loaded), one process:
#   cache on   28 MB private + 38 MB shared memory = 66 MB,  start 0.80 to 0.91 s
#   cache off  56 MB private +  0 MB shared memory = 56 MB,  start 0.51 to 0.52 s
# So the cache costs 10 MB a process (about 170 MB for the 17 processes of an idle Horizon)
# and makes each start slower. It is off for command-line PHP in every container of this
# image. The web app is not changed: php-fpm does not read opcache.enable_cli, and its one
# shared cache (opcache.enable) stays on. CGA_CLI_OPCACHE=1 turns the command-line cache on.
# The file is written here, at each start, so a container made from an older image gets it too.
#
# A small box keeps the compiled code of command-line PHP on its disk. Every process reads it there
# and compiles nothing. Measured on Discovery (Raspberry Pi 3B+, 904 MB, 2026-12-30), one start of
# artisan: 9 s without it, 3 to 4 s with it, 41 MB on the disk. It is on by itself below 2 GB of
# memory, in the queue and clock containers. Not in the web app: php-fpm reads the same settings
# folder and has its shared cache. CGA_CLI_DISK_CACHE=1 or 0 decides it by hand.
disk_cache="${CGA_CLI_DISK_CACHE:-}"
if [ -z "$disk_cache" ]; then
    host_kb="$(awk '/^MemTotal:/ {print $2}' /proc/meminfo 2>/dev/null)"
    if [ "${host_kb:-9999999}" -lt 2000000 ]; then disk_cache=1; else disk_cache=0; fi
fi
case "${1:-}" in *php-fpm*) disk_cache=0 ;; esac
if [ "$disk_cache" = "1" ] && mkdir -p /tmp/php-code && chmod 1777 /tmp/php-code; then :; else disk_cache=0; fi
cli_ini=/usr/local/etc/php/conf.d/zzz-cli.ini
if [ "${CGA_CLI_OPCACHE:-0}" = "1" ]; then cli_cache=1; else cli_cache=0; fi
[ "${disk_cache:-0}" != "1" ] || cli_cache=1
if {
    printf '; Written by docker/php/entrypoint.sh at container start. Do not edit: set CGA_CLI_OPCACHE in .env.\n'
    printf 'opcache.enable_cli = %s\n' "$cli_cache"
    if [ "${disk_cache:-0}" = "1" ]; then printf 'opcache.file_cache = /tmp/php-code\nopcache.file_cache_only = 1\n'; fi
} > "$cli_ini" 2>/dev/null; then
    echo "[entrypoint] command-line PHP: code cache $( [ "$cli_cache" = 1 ] && echo on || echo off ) (CGA_CLI_OPCACHE)" >&2
else
    echo "[entrypoint] command-line PHP: could not write $cli_ini; the image default applies" >&2
fi

# ── The scheduler reaps its finished background commands ──────────────────
# `schedule:work` starts background commands every minute. Each one is left
# without a parent when the short `schedule:run` process that started it ends,
# and the kernel hands it to process 1 of the container. When process 1 is PHP
# it never collects them, so every finished command stays in the process table
# as a dead entry. Thousands pile up in hours; when the table is full the shell
# cannot start anything and scheduled commands end with exit code 2.
#
# docker-compose now runs the scheduler with `init: true`, which puts a small
# init at process 1 to collect them. This block covers a container started
# without it: when this script is process 1 and the command is the scheduler,
# the shell stays as process 1 (bash collects every finished child, adopted
# ones included), runs the scheduler as its child, and passes stop signals on.
#
# THE CLOCK (2026-12-16): the scheduler's command is `php artisan clock:work`. It keeps one live
# tick each minute; Laravel's schedule worker started a new run every minute beside the runs that
# still lived. A container that was made before that change still carries the old command, and a
# plain restart does not change it. This script is read at every start, so the old command is
# replaced here and such a container gets the new clock without being made again.
if [ "$*" = "php artisan schedule:work" ]; then
    echo "[entrypoint] scheduler: the old command (schedule:work) is replaced by the clock (clock:work)" >&2
    set -- php artisan clock:work
fi
case "$*" in
  *schedule:work*|*clock:work*)
    if [ "$$" = "1" ]; then
        echo "[entrypoint] scheduler: this shell stays as process 1 and collects finished background commands" >&2
        docker-php-entrypoint "$@" &
        child=$!
        trap 'kill -TERM "$child" 2>/dev/null || true' TERM INT
        rc=0
        while kill -0 "$child" 2>/dev/null; do
            wait "$child" && rc=0 || rc=$?
        done
        exit "$rc"
    fi
    ;;
esac

# Hand off to the upstream php image's entrypoint, which exec's CMD.
exec docker-php-entrypoint "$@"
