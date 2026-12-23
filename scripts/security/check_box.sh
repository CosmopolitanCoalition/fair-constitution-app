#!/bin/sh
# Lane sec-box (W-0659, W-0661): the read-only check of one box.
#
#   sh scripts/security/check_box.sh            as the box owner (a member of the docker group)
#   sudo sh scripts/security/check_box.sh       as root: adds the sudo rights of the display account
#
# It prints one line for each thing it checks. A line starts with OK or CHECK:
#   OK     the thing follows the rule
#   CHECK  the thing breaks the rule, or the script could not read it; read the line
#   INFO   a fact with no rule (a file that is absent, a step that needs root)
# The rules are in docs/operations/SECURITY_RUN.md, sections "Ports and containers" and
# "Kiosk account".
#
# It changes nothing. It sends nothing over the network. It never prints the content of a
# settings file, a key file or the environment of a container: only names, owners, modes,
# addresses and rights.
#
# Settings (environment, all optional):
#   APP_DIR          the folder of the app (default: two folders above this script)
#   KIOSK_USER       the display account (default: KIOSK_USER of /etc/statecraft-kiosk/kiosk.conf,
#                    else statecraft-kiosk)
#   NETWORK_PORTS    the ports that may face the network (default: see below)
#   LOCAL_PORTS      the ports that must bind only the local address (default: see below)
#   HOME_ROOT        where the home folders of people are (default: /home)
#   POLICY_DIRS      the browser policy folders (default: the three the display installer writes)
#
# The exit code is 0 when every line is OK or INFO, and 1 when a line is CHECK.

set -u

here=$(cd "$(dirname "$0")" && pwd)
APP_DIR="${APP_DIR:-$(cd "$here/../.." && pwd)}"
HOME_ROOT="${HOME_ROOT:-/home}"
POLICY_DIRS="${POLICY_DIRS:-/etc/chromium/policies/managed /etc/chromium-browser/policies/managed /etc/opt/chrome/policies/managed}"
KIOSK_CONF="${KIOSK_CONF:-/etc/statecraft-kiosk/kiosk.conf}"

# The ports that face the network by design: the web server, the TLS edge, Matrix federation,
# the voice and video media, the stream server, the relay tunnel, ssh for the owner, and the
# address requests of the box itself (DHCP).
NETWORK_PORTS="${NETWORK_PORTS:-22 68 546 80 443 8080 8448 7880 7881 7882 1935 51820}"
# The web port of this node, when .env names another one. Only this one key is read from .env.
nginx_port=$(sed -n 's/^[[:space:]]*NGINX_HOST_PORT[[:space:]]*=[[:space:]]*//p' "$APP_DIR/.env" 2>/dev/null | tail -n 1 | tr -d '\r"' | sed 's/.*://')
case "$nginx_port" in ''|*[!0-9]*) ;; *) NETWORK_PORTS="$NETWORK_PORTS $nginx_port" ;; esac
# The ports that only this node needs: the database (single and cluster), the cache and queue,
# raw Synapse, the cluster dashboard and store, the speech services, a local model server,
# and the box device service.
LOCAL_PORTS="${LOCAL_PORTS:-5432 5433 5440 5441 6379 7000 2379 2380 8008 10200 10300 10301 11434 8765}"

checks=0

ok()    { printf 'OK     %-10s %s\n' "$1" "$2"; }
check() { printf 'CHECK  %-10s %s\n' "$1" "$2"; checks=$((checks + 1)); }
info()  { printf 'INFO   %-10s %s\n' "$1" "$2"; }

in_list() {   # in_list <word> <list>
  for w in $2; do [ "$w" = "$1" ] && return 0; done
  return 1
}

is_local_addr() {   # loopback addresses
  case "$1" in
    127.*|::1|\[::1\]|localhost) return 0 ;;
  esac
  return 1
}

# The addresses of the Docker bridges on this host. A box service bound to one of them is
# reachable from the containers and from this host, and not from the outside network.
docker_bridge_addrs=""
if command -v ip >/dev/null 2>&1; then
  docker_bridge_addrs=$(ip -o -4 addr show 2>/dev/null | awk '$2 ~ /^(docker|br-)/ {split($4, a, "/"); print a[1]}')
fi

# One listening address and port, judged by the rules.
judge_listen() {   # judge_listen <area> <address> <port> <what>
  area="$1"; addr="$2"; port="$3"; what="$4"
  if is_local_addr "$addr"; then
    ok "$area" "$what $addr:$port binds the local address"
  elif in_list "$addr" "$docker_bridge_addrs"; then
    ok "$area" "$what $addr:$port binds a Docker network address only"
  elif in_list "$port" "$LOCAL_PORTS"; then
    check "$area" "$what $addr:$port is open to the network; this port is for this node only. Bind it to 127.0.0.1"
  elif in_list "$port" "$NETWORK_PORTS"; then
    ok "$area" "$what $addr:$port is open to the network by design"
  else
    check "$area" "$what $addr:$port is open to the network and is not in the list of intended ports"
  fi
}

# ---------------------------------------------------------------- 1. listening ports
echo "== Listening ports (every program on this box) =="
listen_lines=""
if command -v ss >/dev/null 2>&1; then
  listen_lines=$(ss -H -ltnu 2>/dev/null | awk '{print $1, $5}')
elif command -v netstat >/dev/null 2>&1; then
  listen_lines=$(netstat -ltnu 2>/dev/null | awk '/^(tcp|udp)/ {print $1, $4}')
fi
# Each section collects its lines first, prints them, then counts its CHECK lines.
# Nothing is written to a file.
count_checks() { printf '%s\n' "$1" | grep -c '^CHECK' || true; }
if [ -z "$listen_lines" ]; then
  check ports "no list of listening ports: neither ss nor netstat gave one"
else
  out=$(printf '%s\n' "$listen_lines" | while read -r proto local; do
    [ -n "$local" ] || continue
    port=${local##*:}
    addr=${local%:*}
    addr=${addr%%%*}          # drop an interface suffix, as in 127.0.0.53%lo
    case "$addr" in \[*\]) addr=${addr#\[}; addr=${addr%\]} ;; esac
    case "$addr" in '*'|'0.0.0.0'|'::') addr="0.0.0.0" ;; esac
    judge_listen ports "$addr" "$port" "$proto"
  done)
  printf '%s\n' "$out"
  checks=$((checks + $(count_checks "$out")))
fi

# ---------------------------------------------------------------- 2. containers
echo "== Containers (published ports and rights) =="
if ! command -v docker >/dev/null 2>&1; then
  info docker "docker is not installed on this box"
elif ! docker info >/dev/null 2>&1; then
  check docker "docker cannot be read: run as a member of the docker group, or with sudo"
else
  ids=$(docker ps -q 2>/dev/null)
  [ -n "$ids" ] || info docker "no container is running"
  out=$(for id in $ids; do
    [ -n "$id" ] || continue
    # Only names, rights and mounts are read. The environment of a container is never read.
    row=$(docker inspect --format '{{.Name}}|{{.HostConfig.Privileged}}|{{.HostConfig.NetworkMode}}|{{join .HostConfig.CapAdd ","}}|{{.Config.User}}|{{join .HostConfig.SecurityOpt ","}}|{{.HostConfig.ReadonlyRootfs}}' "$id" 2>/dev/null)
    name=$(printf '%s' "$row" | cut -d'|' -f1 | sed 's#^/##')
    priv=$(printf '%s' "$row" | cut -d'|' -f2)
    net=$(printf '%s' "$row" | cut -d'|' -f3)
    caps=$(printf '%s' "$row" | cut -d'|' -f4)
    user=$(printf '%s' "$row" | cut -d'|' -f5)
    secopt=$(printf '%s' "$row" | cut -d'|' -f6)
    rofs=$(printf '%s' "$row" | cut -d'|' -f7)
    [ -n "$name" ] || { check docker "container $id could not be read"; continue; }

    if [ "$priv" = "true" ]; then check "$name" "runs privileged"; else ok "$name" "not privileged"; fi
    case "$net" in
      host)
        case "$name" in
          *livekit*) ok "$name" "host network, stated in docker-compose.livekit-host.yml (media must reach every address)" ;;
          *) check "$name" "host network with no stated reason" ;;
        esac ;;
      *) ok "$name" "own network ($net)" ;;
    esac
    case "$caps" in
      ''|'<no value>') ok "$name" "no added capability" ;;
      NET_ADMIN)
        case "$name" in
          *relay*) ok "$name" "added capability NET_ADMIN, stated in docker-compose.yml (the tunnel makes its interface)" ;;
          *) check "$name" "added capability NET_ADMIN with no stated reason" ;;
        esac ;;
      *) check "$name" "added capabilities: $caps" ;;
    esac
    case "$user" in
      ''|'<no value>'|0|root|0:0|root:root) check "$name" "runs as root (see SECURITY_RUN.md for the services where this is known and why)" ;;
      *) ok "$name" "runs as user $user" ;;
    esac
    case "$secopt" in
      *no-new-privileges*) ok "$name" "no-new-privileges is set" ;;
      *) check "$name" "no-new-privileges is not set" ;;
    esac
    if [ "$rofs" = "true" ]; then ok "$name" "read-only root file system"; else info "$name" "root file system is writable"; fi

    # Mounts: the Docker socket, or a writable host system folder, gives the container the host.
    docker inspect --format '{{range .Mounts}}{{.Type}}|{{.Source}}|{{.Destination}}|{{.RW}}{{"\n"}}{{end}}' "$id" 2>/dev/null |
    while IFS='|' read -r mtype src dst rw; do
      [ -n "$dst" ] || continue
      # A named volume or a memory folder is Docker's own storage, not a folder of the host system.
      case "$mtype" in volume|tmpfs) continue ;; esac
      case "$src" in
        */docker.sock|*/containerd.sock|*/podman.sock)
          check "$name" "mounts the container socket $src at $dst" ;;
        /|/etc|/etc/*|/proc|/proc/*|/sys|/sys/*|/dev|/dev/*|/boot|/boot/*|/usr|/usr/*|/root|/root/*|/var/run|/var/run/*|/run|/run/*|/var/lib/docker|/var/lib/docker/*)
          if [ "$rw" = "true" ]; then check "$name" "writable mount of the host system path $src"; else ok "$name" "read-only mount of $src"; fi ;;
      esac
    done

    # Published ports, read from Docker: a port can be published with no listening program
    # on the host (with the userland proxy off), so this list is read on its own.
    docker port "$id" 2>/dev/null | while read -r inner arrow outer; do
      [ -n "$outer" ] || continue
      port=${outer##*:}
      addr=${outer%:*}
      case "$addr" in \[*\]) addr=${addr#\[}; addr=${addr%\]} ;; esac
      case "$addr" in '::') addr="0.0.0.0" ;; esac
      judge_listen "$name" "$addr" "$port" "publishes $inner as"
    done
  done)
  printf '%s\n' "$out"
  checks=$((checks + $(count_checks "$out")))
fi

# ---------------------------------------------------------------- 3. settings and key files
echo "== Settings and key files (owner and mode only) =="
mode_of() {   # prints "owner:group mode" of a path
  if stat -c '%U:%G %a' "$1" >/dev/null 2>&1; then stat -c '%U:%G %a' "$1"
  else stat -f '%Su:%Sg %Lp' "$1" 2>/dev/null; fi
}
judge_secret_file() {   # judge_secret_file <path> <name>
  f="$1"; label="$2"
  if [ ! -e "$f" ]; then info files "$label is absent ($f)"; return; fi
  mo=$(mode_of "$f")
  owner=${mo% *}; mode=${mo##* }
  other=$(printf '%s' "$mode" | awk '{print substr($0, length($0), 1)}')
  if [ -z "$mode" ]; then check files "$label: the mode could not be read"
  elif [ "$other" = "0" ]; then ok files "$label owner $owner mode $mode (others cannot read it)"
  else check files "$label owner $owner mode $mode: others can read it. Run: chmod o-rwx $f"
  fi
}
judge_secret_file "$APP_DIR/.env" "the environment file .env"
judge_secret_file "$APP_DIR/docker/matrix/mas/config.yaml" "the chat sign-in settings (MAS config)"
judge_secret_file "$APP_DIR/docker/livekit/livekit.yaml" "the voice server settings (livekit.yaml)"
judge_secret_file "$APP_DIR/storage/app/tunnel/token" "the tunnel token"
judge_secret_file "$APP_DIR/storage/app/relay" "the relay settings folder"
judge_secret_file "$APP_DIR/storage/app/mesh-tls" "the mesh certificate folder"
for d in "$HOME_ROOT"/*; do
  [ -d "$d" ] || continue
  for f in .config/statecraft-device/token .config/statecraft-voice/api_key .config/statecraft-kiosk/kiosk_key; do
    [ -e "$d/$f" ] && judge_secret_file "$d/$f" "$(basename "$d")/$f"
  done
done

# ---------------------------------------------------------------- 4. the display account
echo "== The display account =="
if [ -z "${KIOSK_USER:-}" ] && [ -r "$KIOSK_CONF" ]; then
  KIOSK_USER=$(sed -n 's/^[[:space:]]*KIOSK_USER[[:space:]]*=[[:space:]]*//p' "$KIOSK_CONF" | tail -n 1 | tr -d '\r"'"'")
fi
KIOSK_USER="${KIOSK_USER:-statecraft-kiosk}"
entry=$(getent passwd "$KIOSK_USER" 2>/dev/null || true)
if [ -z "$entry" ]; then
  info kiosk "there is no account $KIOSK_USER on this box"
else
  kshell=$(printf '%s' "$entry" | cut -d: -f7)
  khome=$(printf '%s' "$entry" | cut -d: -f6)
  case "$kshell" in
    */nologin|*/false) ok kiosk "$KIOSK_USER has no login shell ($kshell)" ;;
    *) check kiosk "$KIOSK_USER has the shell $kshell. Run: sudo usermod -s /usr/sbin/nologin $KIOSK_USER" ;;
  esac
  kgroups=$(id -nG "$KIOSK_USER" 2>/dev/null || true)
  for g in $kgroups; do
    case "$g" in
      sudo|wheel|admin|root|docker|adm|lxd|libvirt|disk|shadow|systemd-journal|kvm)
        check kiosk "$KIOSK_USER is in the group $g, which gives rights over the box" ;;
      input)
        check kiosk "$KIOSK_USER is in the group input: it can read every keyboard of the box. Remove it when the display starts without it: sudo gpasswd -d $KIOSK_USER input" ;;
      "$KIOSK_USER"|video|render|audio) ok kiosk "$KIOSK_USER is in the group $g (the screen and the sound)" ;;
      *) check kiosk "$KIOSK_USER is in the group $g; check that the display needs it" ;;
    esac
  done
  if [ -d "$khome" ]; then
    hm=$(mode_of "$khome"); hmode=${hm##* }
    case "$hmode" in
      700|750|710) ok kiosk "the home folder of $KIOSK_USER has mode $hmode" ;;
      *) check kiosk "the home folder of $KIOSK_USER has mode $hmode. Run: sudo chmod 700 $khome" ;;
    esac
  fi
  if [ "$(id -u)" = "0" ]; then
    if sudo -l -U "$KIOSK_USER" 2>/dev/null | grep -q 'not allowed'; then ok kiosk "$KIOSK_USER may not use sudo"
    else check kiosk "$KIOSK_USER has sudo rules: sudo -l -U $KIOSK_USER"; fi
  else
    info kiosk "run as root to check the sudo rights of $KIOSK_USER"
  fi
  # The homes of the other people: the display account must not open them.
  for d in "$HOME_ROOT"/*; do
    [ -d "$d" ] || continue
    [ "$d" = "$khome" ] && continue
    m=$(mode_of "$d"); mode=${m##* }
    other=$(printf '%s' "$mode" | awk '{print substr($0, length($0), 1)}')
    if [ "$other" = "0" ]; then ok kiosk "$d mode $mode: the display account cannot open it"
    else check kiosk "$d mode $mode: other accounts, the display account among them, can open it. Run: sudo chmod o-rwx $d"; fi
  done
  found_policy=""
  for d in $POLICY_DIRS; do
    [ -f "$d/statecraft-kiosk.json" ] && found_policy="$d/statecraft-kiosk.json"
  done
  if [ -n "$found_policy" ]; then ok kiosk "the browser rules of the display are in place ($found_policy)"
  else check kiosk "no browser rules of the display: set LOCK_BROWSER=yes in $KIOSK_CONF and run the display installer again"; fi
  # The lock rule (operator ruling 2026-12-23): the rule "no developer tools" is off only while the
  # desk tool port (KIOSK_DRIVE_PORT) is set to a whole number from 1024 to 65535. Every rules file
  # is read, because each browser reads its own folder.
  drive_port=""
  if [ -r "$KIOSK_CONF" ]; then
    drive_port=$(sed -n 's/^[[:space:]]*KIOSK_DRIVE_PORT[[:space:]]*=[[:space:]]*//p' "$KIOSK_CONF" | tail -n 1 | tr -d '\r"'"'" | sed 's/[[:space:]]*$//')
  fi
  case "$drive_port" in
    ''|*[!0-9]*) drive_port="" ;;
    *) if [ "${#drive_port}" -gt 5 ] || [ "$drive_port" -lt 1024 ] || [ "$drive_port" -gt 65535 ]; then drive_port=""; fi ;;
  esac
  for d in $POLICY_DIRS; do
    [ -f "$d/statecraft-kiosk.json" ] || continue
    tools=$(sed -n 's/^.*"DeveloperToolsAvailability"[[:space:]]*:[[:space:]]*\([0-9]*\).*$/\1/p' "$d/statecraft-kiosk.json" | head -n 1)
    if [ "$tools" = 2 ] && [ -z "$drive_port" ]; then
      ok kiosk "the developer tools of the browser are off ($d)"
    elif [ "$tools" = 2 ]; then
      info kiosk "the desk tool port $drive_port is set and the developer tools are still off ($d). The rule changes at the next start of the screen: sudo systemctl restart statecraft-kiosk"
    elif [ -n "$drive_port" ]; then
      info kiosk "the desk tool port $drive_port is set, so the developer tools of the browser are allowed ($d). Empty KIOSK_DRIVE_PORT in $KIOSK_CONF and restart the screen when the desk run ends"
    else
      check kiosk "the developer tools of the browser are not off and no desk tool port is set ($d). Run: sudo systemctl restart statecraft-kiosk. If the line stays, run the display installer again"
    fi
  done
fi

echo "== Summary =="
if [ "$checks" -eq 0 ]; then
  echo "Every line is OK or INFO."
  exit 0
fi
echo "$checks line(s) say CHECK. Read each one; SECURITY_RUN.md says what to do."
exit 1
