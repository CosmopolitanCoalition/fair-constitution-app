#!/bin/sh
# Lane voice-satellite (W-0726). Installs the voice loop in satellite mode on a small board with no Docker.
# The board runs only the wake word. The node turns speech into text and answers into speech.
#
#   sh install-satellite.sh http://<node address>:8080
#
# What it does:
#   1. checks that python3 (with venv), ffmpeg and ffplay are installed
#   2. makes a Python environment and installs requirements-satellite.txt into it
#   3. writes settings.json with mode "satellite" and the node address, when no settings file exists yet
#   4. writes the user service file
# Then it prints the two steps left: pair the board, and start the service.
# It needs no root. It installs no speech model and no large package.
set -eu

NODE="${1:-}"
APP="$(cd "$(dirname "$0")" && pwd)"
VENV="${STATECRAFT_VOICE_VENV:-$HOME/statecraft-voice/venv}"
CONF="${XDG_CONFIG_HOME:-$HOME/.config}/statecraft-voice"
UNIT_DIR="${XDG_CONFIG_HOME:-$HOME/.config}/systemd/user"

if [ -z "$NODE" ]; then
    echo "Give the address of the node, for example: sh install-satellite.sh http://192.168.1.20:8080"
    exit 1
fi

missing=""
for tool in python3 ffmpeg ffplay; do
    command -v "$tool" >/dev/null 2>&1 || missing="$missing $tool"
done
python3 -c "import venv, ensurepip" >/dev/null 2>&1 || missing="$missing python3-venv"
if [ -n "$missing" ]; then
    echo "These are missing:$missing"
    echo "On Raspberry Pi OS or Debian, install them with: sudo apt install python3-venv ffmpeg"
    exit 1
fi

echo "Making the Python environment in $VENV"
python3 -m venv "$VENV"
"$VENV/bin/pip" install --no-cache-dir --upgrade pip >/dev/null
"$VENV/bin/pip" install --no-cache-dir -r "$APP/requirements-satellite.txt"

mkdir -p "$CONF"
chmod 700 "$CONF"
if [ ! -f "$CONF/settings.json" ]; then
    python3 - "$CONF/settings.json" "$NODE" <<'PY'
import json, sys
path, node = sys.argv[1], sys.argv[2].rstrip("/")
with open(path, "w") as f:
    json.dump({"mode": "satellite", "api_url": node + "/api/v1/assistant/voice"}, f, indent=2)
PY
    echo "Settings written to $CONF/settings.json"
else
    echo "Settings kept: $CONF/settings.json already exists. Set \"mode\": \"satellite\" in it if it is not set."
fi

mkdir -p "$UNIT_DIR"
sed -e "s#@APP@#$APP#g" -e "s#@VENV@#$VENV#g" "$APP/statecraft-voice-satellite.service" > "$UNIT_DIR/statecraft-voice-satellite.service"
systemctl --user daemon-reload 2>/dev/null || true

cat <<DONE

The program is installed. Two steps are left.

1. Pair this board with the person it answers for:
     cd "$APP" && "$VENV/bin/python" -m statecraft_voice.pair "Kitchen satellite"
   It shows a short code. On the node, open Settings, Apps and devices, type the code,
   choose Voice, and type the room of this board. The board saves its own key.

2. Start the service, and keep it running after you log out:
     systemctl --user enable --now statecraft-voice-satellite
     sudo loginctl enable-linger "$USER"

The devices page on the node then shows this board as a voice satellite, with its room and the time it was last seen.
Remove it there and its key stops working at once.
DONE
