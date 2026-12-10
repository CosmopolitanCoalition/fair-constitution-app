"""Another tool opened over Statecraft on the room display, in its own window, and closed again."""
import os
import subprocess

from .config import STATE_DIR

CLASS = "statecraft-app"


def close():
    subprocess.run(["pkill", "-f", "--", "--class=%s( |$)" % CLASS], check=False)


def show(url):
    close()
    if not url.startswith(("http://", "https://")):
        return
    env = dict(os.environ)
    env.setdefault("XDG_RUNTIME_DIR", "/run/user/%d" % os.getuid())
    env.setdefault("WAYLAND_DISPLAY", "wayland-1")
    subprocess.Popen(["chromium", "--ozone-platform=wayland", "--class=" + CLASS, "--user-data-dir=" + os.path.join(STATE_DIR, "app-profile"),
                      "--no-first-run", "--password-store=basic", "--start-fullscreen", "--app=" + url],
                     env=env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, start_new_session=True)
