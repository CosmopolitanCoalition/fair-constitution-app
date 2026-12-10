"""Another tool opened over Statecraft on the room display, and closed again. It gets its own
workspace, so the Statecraft window is never resized or taken out of full screen."""
import glob
import json
import os
import subprocess

from .config import STATE_DIR

CLASS = "statecraft-app"
SPACE = "app"
BACK = os.path.join(STATE_DIR, "app-back")


def _env():
    env = dict(os.environ)
    env.setdefault("XDG_RUNTIME_DIR", "/run/user/%d" % os.getuid())
    env.setdefault("WAYLAND_DISPLAY", "wayland-1")
    socks = glob.glob(env["XDG_RUNTIME_DIR"] + "/sway-ipc.*.sock")
    if socks:
        env["SWAYSOCK"] = socks[0]
    return env


def _sway(*args):
    return subprocess.run(["swaymsg", *args], env=_env(), capture_output=True, text=True, check=False).stdout


def close():
    subprocess.run(["pkill", "-f", "--", "--class=%s( |$)" % CLASS], check=False)
    try:
        with open(BACK) as f:
            name = f.read().strip()
        os.unlink(BACK)
    except OSError:
        return
    _sway("workspace", name)
    _sway('[app_id="^statecraft$"] fullscreen enable')


def show(url):
    close()
    if not url.startswith(("http://", "https://")):
        return
    try:
        here = next(w["name"] for w in json.loads(_sway("-t", "get_workspaces", "-r")) if w["focused"])
    except (ValueError, StopIteration):
        return
    os.makedirs(STATE_DIR, exist_ok=True)
    with open(BACK, "w") as f:
        f.write(here)
    _sway("workspace", SPACE)
    subprocess.Popen(["chromium", "--ozone-platform=wayland", "--class=" + CLASS, "--user-data-dir=" + os.path.join(STATE_DIR, "app-profile"),
                      "--no-first-run", "--password-store=basic", "--kiosk", url],
                     env=_env(), stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, start_new_session=True)
