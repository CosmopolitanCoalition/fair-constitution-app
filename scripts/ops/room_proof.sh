#!/bin/sh
# The room proof of W-0797, read from the log of the voice loop. Run on the box, over SSH.
#
#   sh scripts/ops/room_proof.sh --since '2026-12-16 10:00:00'               the account that runs it
#   sudo sh scripts/ops/room_proof.sh --user anna --since '2026-12-16 10:00:00'
#   sh scripts/ops/room_proof.sh --file journal.txt --since '2026-12-16 10:00:00'   a saved journal text
#   sh scripts/ops/room_proof.sh --feed                                       the box says the phrase itself
#   sh scripts/ops/room_proof.sh --file journal.txt --played '2026-12-16 10:00:01.250'   the times of a saved turn
#
# It reads the journal of the user service statecraft-voice.service from the start time on
# (journalctl -o short-iso-precise) and counts three lines of the loop (voice-assistant/statecraft_voice/loop.py):
#   wake word     "wake word heard (...)" or "wake word interrupted ..."
#   transcript    "transcript: ..."
#   answer        "answer sent to the speaker: N words"
# It prints PASS when each is there at least once after the start time, in that order (the first wake word
# before the first transcript, the first transcript before the first answer). Else it prints FAIL and
# what is absent. It prints counts and times only: no words of a request leave the box through this script.
#
# --feed: a proof with no person in the room. The phrase is made at run time by the piper of this box
# (the speech service of the voice loop), from --wake and --request. No recording of a person is used.
# On a voice satellite (mode satellite in settings.json, or STATECRAFT_VOICE_MODE=satellite in the unit)
# the box has no piper: the node makes the phrase through the satellite speak call, with the saved voice key.
# A satellite turn has one more line, "satellite turn took N s" (speech to text and the answer on the node),
# and its times are printed under that name. That line, and the line "route took N s" of a full box, ends
# with ", answered by KEY" when the node named the brain that answered (rules, local, own, subkey, node,
# program, agent). The proof then prints one line "answered by: KEY". It prints the key only.
# A null sound output is made, and its monitor is linked to the input of the voice loop with pw-link.
# The link is added next to the link of the microphone, so the microphone stays linked. The phrase is
# played to the null output, so the loop hears it as if it came from the microphone. When the answer is
# spoken, or the wait ends, the null output is removed. Then the times of the turn are printed:
#   play to wake word, wake word to start of recording, speech to text, answer to speech.
# --played TIME: the same times from the journal, for a phrase played at TIME (YYYY-MM-DD HH:MM:SS.fff).
#
# --step (work row W-0629): the proof of a word that needs no wake word during a live session ("done",
# "next", "pause" during a workout). It prints PASS when the log holds the line "workout step heard without
# the wake word" after the start time. With --feed give the word as --wake and an empty --request:
#   sh scripts/ops/room_proof.sh --feed --wake "Done" --request "" --step
# --nothing: the opposite proof. It prints PASS when the log holds no wake word, no transcript, no step and
# no spoken answer after the start time: with no live session the same words do nothing. With --feed the
# whole wait is used (set ROOM_PROOF_WAIT_SECONDS, for example 20).
#
# Settings (each also an option):
#   --wake TEXT        ROOM_PROOF_WAKE      the wake phrase (default "Hey Jarvis", the wake word of the loop)
#   --request TEXT     ROOM_PROOF_REQUEST   the request (default "What time is it")
#   --gap SECONDS      ROOM_PROOF_GAP_SECONDS   the quiet between the wake phrase and the request. Default 2:
#                      the loop plays its chime and waits at most 2 s for it (audio.chime) before it records.
#   ROOM_PROOF_WAIT_SECONDS   the longest wait for the spoken answer after the play. Default 120: the loop
#                      gives the node 60 s to answer (loop.route) and piper 30 s to connect (wyoming.py).
#   ROOM_VENV          the Python environment of the voice loop (default <home>/statecraft-voice/venv)
#   ROOM_APP_DIR       the code folder (default the folder of this script, two levels up)
#   ROOM_RUNTIME_ROOT  the folder of the session folders (default /run/user)
#   ROOM_CGROUP_ROOT   the control group folder (default /sys/fs/cgroup)
# Exit code: 0 PASS, 1 FAIL, 2 a wrong call.
set -u

since=""; user=""; file=""; unit="statecraft-voice.service"; played=""; feed=0; expect="turn"
wake="${ROOM_PROOF_WAKE:-Hey Jarvis}"
request="${ROOM_PROOF_REQUEST:-What time is it}"
gap="${ROOM_PROOF_GAP_SECONDS:-2}"
while [ $# -gt 0 ]; do
  case "$1" in
    --since) since="${2:-}"; shift ;;
    --user) user="${2:-}"; shift ;;
    --file) file="${2:-}"; shift ;;
    --unit) unit="${2:-}"; shift ;;
    --played) played="${2:-}"; shift ;;
    --feed) feed=1 ;;
    --step) expect=step ;;
    --nothing) expect=nothing ;;
    --wake) wake="${2:-}"; shift ;;
    --request) request="${2:-}"; shift ;;
    --gap) gap="${2:-}"; shift ;;
    -h|--help) sed -n '2,45p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
    *) echo "room_proof: unknown option $1" >&2; exit 2 ;;
  esac
  shift
done

# A time as YYYY-MM-DD HH:MM:SS[.fraction]. A T in place of the space and a time with no seconds are taken.
norm_time() {
  _t=$(printf '%s' "$1" | tr 'T' ' ')
  case "$_t" in
    [0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9]\ [0-9][0-9]:[0-9][0-9]) printf '%s:00' "$_t" ;;
    [0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9]\ [0-9][0-9]:[0-9][0-9]:[0-9][0-9]) printf '%s' "$_t" ;;
    [0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9]\ [0-9][0-9]:[0-9][0-9]:[0-9][0-9].[0-9]*) printf '%s' "$_t" ;;
    *) return 1 ;;
  esac
}
if [ -n "$played" ]; then
  played=$(norm_time "$played") || { echo "room_proof: give the play time as --played 'YYYY-MM-DD HH:MM:SS.fff' (the local time of the box)." >&2; exit 2; }
  [ -n "$since" ] || since=$(printf '%s' "$played" | cut -c1-19)
fi
if [ "$feed" = 0 ]; then
  since=$(norm_time "$since") || { echo "room_proof: give the start time as --since 'YYYY-MM-DD HH:MM:SS' (the local time of the box)." >&2; exit 2; }
  since=$(printf '%s' "$since" | cut -c1-19)
fi
case "$gap" in ''|*[!0-9.]*) echo "room_proof: --gap takes seconds, for example 2 or 1.5." >&2; exit 2 ;; esac

# ---------------------------------------------------------------- the account and its session
me=$(id -un)
me_uid=$(id -u)
[ -n "$user" ] || user="$me"
uid=""
if [ -z "$file" ]; then
  uid=$(id -u "$user" 2>/dev/null) || { echo "room_proof: there is no account $user." >&2; exit 2; }
fi
runtime="${ROOM_RUNTIME_ROOT:-/run/user}/$uid"
as_user() {
  if [ "$user" = "$me" ]; then env XDG_RUNTIME_DIR="$runtime" "$@"
  elif [ "$me_uid" = 0 ]; then runuser -u "$user" -- env XDG_RUNTIME_DIR="$runtime" "$@"
  else sudo -n -u "$user" env XDG_RUNTIME_DIR="$runtime" "$@"
  fi
}

# read_journal SINCE: the lines of the loop from SINCE on. The journal of the account is read first.
# A box that keeps no journal per account has the lines in the journal of the system.
has_lines() { printf '%s\n' "$1" | grep -q '^[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9]T'; }
read_journal() {
  if [ -n "$file" ]; then
    cat "$file"
    return
  fi
  if ! command -v journalctl >/dev/null 2>&1; then
    echo "room_proof: journalctl is absent on this box." >&2
    return 1
  fi
  # Three ways, in order, until one gives lines:
  #   1. the journal file of the account (journalctl --user). Only a box with a lasting journal
  #      (/var/log/journal) keeps one per account. With the journal in memory only (/run/log/journal),
  #      journalctl --user says "No journal files were found" (Debian 13 on the Pi, 2026-12-17).
  #   2. the system journal, for the user unit of this account (_SYSTEMD_USER_UNIT and _UID). Root and
  #      the groups adm and systemd-journal can read it.
  #   3. the same through sudo -n, when this account cannot read the system journal and sudo needs no password.
  _j=""
  if [ "$user" = "$me" ]; then
    _j=$(journalctl --user -u "$unit" --since "$1" -o short-iso-precise --no-pager 2>/dev/null)
  fi
  has_lines "$_j" || _j=$(journalctl "_SYSTEMD_USER_UNIT=$unit" "_UID=$uid" --since "$1" -o short-iso-precise --no-pager 2>/dev/null)
  if ! has_lines "$_j" && [ "$me_uid" != 0 ] && command -v sudo >/dev/null 2>&1; then
    _j=$(sudo -n journalctl "_SYSTEMD_USER_UNIT=$unit" "_UID=$uid" --since "$1" -o short-iso-precise --no-pager 2>/dev/null)
  fi
  if ! has_lines "$_j" && [ "${quiet_journal:-0}" != 1 ]; then
    echo "room_proof: no line of $unit since $1 was found in the journal of $user or in the system journal." >&2
    [ "$me_uid" = 0 ] || echo "room_proof: this account may not read the system journal. Run with sudo: sudo sh $0 --user $user ..." >&2
  fi
  printf '%s\n' "$_j"
}

# The count, the order and the times. short-iso-precise: 2026-12-16T10:00:01.123456+0000 host python[123]: <line>
analyse() {
  awk -v since="$since" -v played="$played" '
  function secs(s,   y, m, d, h, mi, sec, era, yoe, mp, doy) {
    y = substr(s, 1, 4) + 0; m = substr(s, 6, 2) + 0; d = substr(s, 9, 2) + 0
    h = substr(s, 12, 2) + 0; mi = substr(s, 15, 2) + 0
    sec = substr(s, 18); sub(/[^0-9.].*$/, "", sec); sec += 0
    if (m <= 2) y -= 1
    era = int(y / 400); yoe = y - era * 400; mp = (m + 9) % 12
    doy = int((153 * mp + 2) / 5) + d - 1
    return (era * 146097 + yoe * 365 + int(yoe / 4) - int(yoe / 100) + doy) * 86400 + h * 3600 + mi * 60 + sec
  }
  # The key of the brain that answered, from ", answered by KEY" at the end of a time line. Only a short key is taken.
  function byof(m,   k) { if (match(m, /, answered by [a-z_]+$/)) { k = substr(m, RSTART + 14); return (length(k) <= 20) ? k : "" } return "" }
  function span(a, b) { return (a == "" || b == "") ? "not seen" : sprintf("%.2f s", b - a) }
  BEGIN { p = (played != "") ? secs(played) : "" }
  /^[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9]T[0-9][0-9]:[0-9][0-9]:[0-9][0-9]/ {
    t = substr($0, 1, 19); sub("T", " ", t)
    if (t < since) next
    ts = secs(substr($0, 1, index($0, " ") - 1))
    if (p != "" && ts < p) next
    msg = $0; sub(/^[^ ]+ [^ ]+ [^:]+: /, "", msg)
    # seq: 0 = waiting for a wake word, 1 = wake word seen, 2 = transcript after it, 3 = answer after that.
    if (msg ~ /^wake word (heard|interrupted)/) { w++; if (seq == 0) { seq = 1; tw = ts } }
    else if (msg ~ /^record: /)                  { if (seq == 1 && tr == "") tr = ts }
    else if (msg ~ /^speech to text finished /)  { if (seq == 1 && stt == "") { stt = msg; sub(/^speech to text finished /, "", stt); sub(/ s after.*$/, "", stt) } }
    # A voice satellite: the node does speech to text and the answer in one call. The loop logs the time of
    # that call before the transcript the node sent back. The local "speech to text finished" line of a
    # satellite only marks the end of the recording.
    else if (msg ~ /^satellite turn took [0-9.]+ s/) { if (seq == 1 && node == "") { node = msg; sub(/^satellite turn took /, "", node); sub(/ s.*$/, "", node) }; if (seq == 1) by = byof(msg) }
    # A full box: the time of the call to the node, after the transcript. Either line may name the brain that answered.
    else if (msg ~ /^route took [0-9.]+ s/)      { if (seq == 2 && by == "") by = byof(msg) }
    else if (msg ~ /^transcript: /)              { s++; if (seq == 1) { seq = 2; tt = ts; ready = ts } }
    else if (msg ~ /^route: /)                   { if (seq == 2) ready = ts }
    else if (msg ~ /^answer sent to the speaker: [0-9]+ words/) { a++; if (seq == 2) { seq = 3; tsp = ts } }
  }
  END {
    printf "Since %s: %d wake word, %d transcript, %d spoken answer lines.\n", since, w, s, a
    if (p != "") {
      printf "Times from the play of the phrase at %s:\n", played
      printf "  play to wake word: %s\n", span(p, tw)
      printf "  wake word to start of recording: %s\n", span(tw, tr)
      if (node != "") {
        printf "  speech to text and answer on the node: %s s\n", node
        printf "  answer of the node to speech: %s\n", span(ready, tsp)
      } else {
        printf "  speech to text: %s\n", (stt != "") ? stt " s after the speech ended" : "not seen"
        printf "  answer to speech: %s\n", span(ready, tsp)
      }
      printf "  play to spoken answer: %s\n", span(p, tsp)
    }
    if (by != "") printf "answered by: %s\n", by
    bad = ""
    if (!w) bad = bad " no wake word;"
    if (!s) bad = bad " no transcript;"
    if (!a) bad = bad " no spoken answer;"
    if (bad == "" && seq < 3) bad = " the lines are not in the order wake word, transcript, answer;"
    if (bad == "") { print "PASS"; exit 0 }
    sub(/;$/, "", bad)
    print "FAIL:" bad
    exit 1
  }'
}

# analyse_words: the proof of --step and of --nothing. Counts only: no word of the log is printed.
analyse_words() {
  awk -v since="$since" -v expect="$expect" '
  /^[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9]T[0-9][0-9]:[0-9][0-9]:[0-9][0-9]/ {
    t = substr($0, 1, 19); sub("T", " ", t)
    if (t < since) next
    msg = $0; sub(/^[^ ]+ [^ ]+ [^:]+: /, "", msg)
    if (msg ~ /^wake word (heard|interrupted)/) w++
    else if (msg ~ /^transcript: /) s++
    else if (msg ~ /^workout step heard without the wake word/) k++
    else if (msg ~ /^answer sent to the speaker: [0-9]+ words/) a++
  }
  END {
    printf "Since %s: %d wake word, %d transcript, %d step without the wake word, %d spoken answer lines.\n", since, w, s, k, a
    if (expect == "step") {
      if (k > 0 && w == 0) { print "PASS"; exit 0 }
      print (k > 0) ? "FAIL: a wake word was heard too" : "FAIL: no step without the wake word"
      exit 1
    }
    if (w + s + k + a == 0) { print "PASS"; exit 0 }
    print "FAIL: the words did something"
    exit 1
  }'
}
judge() { if [ "$expect" = turn ]; then analyse; else analyse_words; fi; }

# pw_helper stream DUMP PIDS: the input stream of the voice loop (a node of one of PIDS), its input
#   ports (port=ID:CHANNEL) and the number of links into it (links=N).
# pw_helper sink DUMP NAME: the node NAME (sink=ID) and its monitor ports (mon=ID:CHANNEL).
# The Python code is one single-quoted shell word, so it holds no single quote (see room-headless.sh).
PW_PY='import json, sys
mode, path, arg = sys.argv[1], sys.argv[2], sys.argv[3] if len(sys.argv) > 3 else ""
try:
    with open(path) as f:
        objs = json.load(f)
except Exception:
    sys.exit(0)
nodes, ports, links, clients = {}, [], [], {}
for o in objs if isinstance(objs, list) else []:
    t, info = o.get("type", ""), o.get("info") or {}
    if t.endswith("Interface:Node"):
        nodes[o.get("id")] = info.get("props") or {}
    elif t.endswith("Interface:Port"):
        ports.append((o.get("id"), info.get("props") or {}))
    elif t.endswith("Interface:Link"):
        links.append(info)
    elif t.endswith("Interface:Client"):
        clients[o.get("id")] = info.get("props") or {}
def pid_of(p):
    v = p.get("application.process.id") or (clients.get(p.get("client.id")) or {}).get("application.process.id")
    return str(v) if v is not None else ""
if mode == "stream":
    pids = set(arg.split())
    found = [i for i, p in nodes.items() if p.get("media.class") == "Stream/Input/Audio" and pid_of(p) in pids]
    if not found:
        sys.exit(0)
    node = found[0]
    print("node=%s" % node)
    for i, p in ports:
        if str(p.get("node.id")) == str(node) and p.get("port.direction") == "in":
            print("port=%s:%s" % (i, p.get("audio.channel", "MONO")))
    print("links=%d" % sum(1 for l in links if str(l.get("input-node-id")) == str(node)))
elif mode == "sink":
    found = [i for i, p in nodes.items() if p.get("node.name") == arg]
    if not found:
        sys.exit(0)
    print("sink=%s" % found[0])
    for i, p in ports:
        if str(p.get("node.id")) == str(found[0]) and p.get("port.direction") == "out" \
                and (p.get("port.monitor") in (True, "true") or str(p.get("port.name", "")).startswith("monitor_")):
            print("mon=%s:%s" % (i, p.get("audio.channel", "MONO")))'
pw_helper() { python3 -c "$PW_PY" "$@"; }

# ---------------------------------------------------------------- --feed
if [ "$feed" = 1 ]; then
  fail_feed() { echo "room_proof: $*" >&2; exit 1; }
  [ -z "$file" ] || { echo "room_proof: --feed reads the journal of the box, not a file." >&2; exit 2; }
  for c in pw-dump pw-cli pw-link python3 journalctl systemctl; do
    command -v "$c" >/dev/null 2>&1 || fail_feed "$c is absent on this box. --feed needs pw-dump, pw-cli and pw-link (pipewire-bin), python3, journalctl and systemctl."
  done
  if command -v pw-play >/dev/null 2>&1; then player=pw-play
  elif command -v ffplay >/dev/null 2>&1; then player=ffplay
  else fail_feed "no player: pw-play (pipewire-bin) or ffplay (ffmpeg) is needed."
  fi
  home=$(getent passwd "$user" 2>/dev/null | cut -d: -f6)
  [ -n "$home" ] || home="$HOME"
  here=$(cd "$(dirname "$0")" && pwd)
  app_dir="${ROOM_APP_DIR:-$(cd "$here/../.." && pwd)}"
  voice_dir="$app_dir/voice-assistant"
  py="${ROOM_VENV:-$home/statecraft-voice/venv}/bin/python"
  [ -x "$py" ] || fail_feed "the Python environment of the voice loop is not at $py. Run scripts/install/room-headless.sh first, or set ROOM_VENV."
  as_user systemctl --user is-active --quiet "$unit" \
    || fail_feed "the voice loop does not run. Start it as $user: systemctl --user start $unit"

  work=$(as_user mktemp -d 2>/dev/null) || fail_feed "no temporary folder could be made for $user."
  sink_name="statecraft-proof-feed-$$"
  sink_id=""
  cleanup() {
    [ -z "$sink_id" ] || as_user pw-cli destroy "$sink_id" >/dev/null 2>&1 || true
    as_user rm -rf "$work" 2>/dev/null || rm -rf "$work" 2>/dev/null || true
  }
  trap cleanup EXIT
  trap 'exit 1' INT TERM

  # 1. The phrase: the wake phrase, a quiet gap, the request. The voice loop's own mode chooses the maker.
  #    full:      the piper of this box (wyoming.py), as the loop speaks.
  #    satellite: the node, through the same signed-in call the loop uses for its speech (satellite.py,
  #               POST .../assistant/satellite/speak with the box's saved voice key). A satellite box has no piper.
  # The mode is read as the loop reads it: STATECRAFT_VOICE_MODE of the unit first, then settings.json.
  unit_mode=$(as_user systemctl --user show -p Environment --value "$unit" 2>/dev/null | tr ' ' '\n' | sed -n 's/^STATECRAFT_VOICE_MODE=//p' | tail -n 1 | tr -d '\r')
  echo "Making the phrase: \"$wake\", $gap s of quiet, \"$request\"."
  made=$(as_user env HOME="$home" PYTHONPATH="$voice_dir" ${unit_mode:+STATECRAFT_VOICE_MODE="$unit_mode"} "$py" - "$work/phrase.wav" "$wake" "$request" "$gap" <<'PY'
import io, json, os, sys, urllib.error, wave
from statecraft_voice import config
out, wake, req, gap = sys.argv[1], sys.argv[2], sys.argv[3], float(sys.argv[4])
mode = str(os.environ.get("STATECRAFT_VOICE_MODE") or config.settings().get("mode") or "full").strip().lower()
if mode == "satellite":
    from statecraft_voice import satellite
    node = config.settings()["api_url"].split("/api/", 1)[0]
    print("source=node " + node, flush=True)

    def synthesize(text):
        # The saved key goes in the header of the call only. It is never printed.
        try:
            raw, _ = satellite._call("/speak", json.dumps({"text": text}).encode())
        except urllib.error.HTTPError as e:
            sys.exit("the node refused to make the phrase (answer %d). Is this box still paired with Voice?" % e.code)
        except OSError as e:
            sys.exit("the node at %s did not answer (%s)" % (node, type(e).__name__))
        if not raw.startswith(b"RIFF"):
            sys.exit("the node gave no sound")
        with wave.open(io.BytesIO(raw)) as w:
            return w.readframes(w.getnframes()), {"rate": w.getframerate(), "width": w.getsampwidth(), "channels": w.getnchannels()}
else:
    from statecraft_voice import wyoming
    print("source=box", flush=True)
    synthesize = wyoming.synthesize
p1, f1 = synthesize(wake)
p2, f2 = synthesize(req) if req else (b"", f1)
if not p1 or (req and not p2):
    sys.exit("the speech service gave no sound")
fmt = lambda f: (f.get("rate", 22050), f.get("width", 2), f.get("channels", 1))
if fmt(f1) != fmt(f2):
    sys.exit("the speech service gave two different formats")
rate, width, ch = fmt(f1)
data = p1 + b"\0" * (int(rate * gap) * width * ch) + p2
with wave.open(out, "wb") as w:
    w.setnchannels(ch)
    w.setsampwidth(width)
    w.setframerate(rate)
    w.writeframes(data)
print("%.2f" % (len(data) / float(rate * width * ch)))
PY
  ) || {
    case "$made" in
      *source=node*) fail_feed "the node did not make the phrase. The line above says why." ;;
      *) fail_feed "the piper of this box did not make the phrase. Is the speech service up? docker compose ps piper" ;;
    esac
  }
  made=$(printf '%s\n' "$made" | tr -d '\r')
  case "$made" in
    *source=node*) echo "The phrase was made by the node at $(printf '%s\n' "$made" | sed -n 's/^source=node //p'), as this box is a voice satellite." ;;
    *) echo "The phrase was made by the piper of this box." ;;
  esac
  length=$(printf '%s\n' "$made" | tail -n 1)
  echo "The phrase is $length s long."

  # 2. The input of the voice loop: the sound input stream of a process of the service.
  cg=$(as_user systemctl --user show -p ControlGroup --value "$unit" 2>/dev/null | tr -d '\r')
  pids=$(tr '\n' ' ' < "${ROOM_CGROUP_ROOT:-/sys/fs/cgroup}$cg/cgroup.procs" 2>/dev/null)
  [ -n "$pids" ] || fail_feed "the processes of $unit were not found (control group ${cg:-unknown})."
  as_user pw-dump > "$work/before.json" 2>/dev/null || fail_feed "the sound session of $user does not answer (pw-dump)."
  stream=$(pw_helper stream "$work/before.json" "$pids" | tr -d '\r')
  node=$(printf '%s\n' "$stream" | sed -n 's/^node=//p')
  [ -n "$node" ] || fail_feed "the sound input of the voice loop was not found. The loop may be restarting its microphone. Try again in a few seconds."
  links_before=$(printf '%s\n' "$stream" | sed -n 's/^links=//p')
  chans=$(printf '%s\n' "$stream" | sed -n 's/^port=[0-9]*://p' | tr '\n' ' ' | sed 's/ *$//')
  [ -n "$chans" ] || fail_feed "the sound input of the voice loop has no input ports."

  # 3. The null output, with the channels of the input of the loop.
  as_user pw-cli create-node adapter "{ factory.name=support.null-audio-sink node.name=$sink_name node.description=\"Statecraft proof feed\" media.class=Audio/Sink object.linger=true audio.position=[ $chans ] }" >/dev/null 2>&1 \
    || fail_feed "the null sound output could not be made (pw-cli create-node)."
  # The ports of a new node come a moment after the node. The wait ends as soon as they are there;
  # its bound (ROOM_PROOF_WAIT_SECONDS) only stops a hang.
  max_wait="${ROOM_PROOF_WAIT_SECONDS:-120}"
  case "$max_wait" in ''|*[!0-9]*) max_wait=120 ;; esac
  i=0; mons=""
  while :; do
    as_user pw-dump > "$work/sink.json" 2>/dev/null
    sinkinfo=$(pw_helper sink "$work/sink.json" "$sink_name" | tr -d '\r')
    sink_id=$(printf '%s\n' "$sinkinfo" | sed -n 's/^sink=//p')
    mons=$(printf '%s\n' "$sinkinfo" | sed -n 's/^mon=//p')
    [ "$(printf '%s\n' "$mons" | grep -c .)" -lt "$(echo "$chans" | wc -w)" ] || break
    [ "$i" -lt "$max_wait" ] || fail_feed "the null sound output did not get its ports."
    sleep 1; i=$((i + 1))
  done

  # 4. Link the monitor of the null output to the input of the loop, channel to channel. pw-link adds
  #    a link: the link of the microphone stays.
  n=0
  for p in $(printf '%s\n' "$stream" | sed -n 's/^port=//p'); do
    in_id="${p%%:*}"; ch="${p#*:}"
    mon=$(printf '%s\n' "$mons" | grep ":$ch\$" | head -n 1)
    [ -n "$mon" ] || fail_feed "the null sound output has no channel $ch."
    as_user pw-link "${mon%%:*}" "$in_id" >/dev/null 2>&1 || fail_feed "pw-link could not link the null output to the input of the loop."
    n=$((n + 1))
  done
  as_user pw-dump > "$work/after.json" 2>/dev/null
  links_after=$(pw_helper stream "$work/after.json" "$pids" | tr -d '\r' | sed -n 's/^links=//p')
  echo "The input of the voice loop had ${links_before:-0} links. It has ${links_after:-?} now: the microphone and $n from the null output."
  [ "${links_before:-0}" -gt 0 ] || echo "Note: the input of the voice loop had no microphone link before the feed."

  # 5. Play the phrase to the null output. The time is taken just before the play.
  played=$(date '+%Y-%m-%d %H:%M:%S.%N')
  case "$played" in *N*|*%*) played=$(date '+%Y-%m-%d %H:%M:%S') ;; esac
  since=$(printf '%s' "$played" | cut -c1-19)
  echo "Playing the phrase at $played."
  if [ "$player" = pw-play ]; then
    as_user pw-play --target "$sink_name" "$work/phrase.wav" >/dev/null 2>&1 || fail_feed "pw-play could not play the phrase."
  else
    as_user env PULSE_SERVER="unix:$runtime/pulse/native" PULSE_SINK="$sink_name" ffplay -nodisp -autoexit -loglevel quiet "$work/phrase.wav" >/dev/null 2>&1 \
      || fail_feed "ffplay could not play the phrase."
  fi

  # 6. Wait for the spoken answer (at most ROOM_PROOF_WAIT_SECONDS), then remove the null output.
  i=0
  quiet_journal=1   # the wait reads the journal each second: the note of an empty journal is said once, at the end
  while [ "$i" -lt "$max_wait" ]; do
    if [ "$expect" != nothing ]; then read_journal "$since" | judge >/dev/null 2>&1 && break; fi
    sleep 1; i=$((i + 1))
  done
  quiet_journal=0
  as_user pw-cli destroy "$sink_id" >/dev/null 2>&1 && sink_id=""
  echo "The null output is removed."
fi

# ---------------------------------------------------------------- the result
[ -z "$file" ] || [ -r "$file" ] || { echo "room_proof: cannot read $file" >&2; exit 2; }
text=$(read_journal "$since") || exit 1
printf '%s\n' "$text" | judge
rc=$?
exit "$rc"
