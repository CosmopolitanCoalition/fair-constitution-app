#!/usr/bin/env python3
"""Preview files for a media folder: one animated preview per video and one collage per folder.

  make_previews.py <folder>              count what would be made (changes nothing)
  make_previews.py <folder> --apply      make what is missing

Names follow Kodi's, so other players read them too: <video>-animatedfanart.gif and folder.jpg.
A video is never changed. An existing file is never replaced. Only counts are printed, never file names.
The clip rules come from the preview tool of the Voyager and Defiant media boxes.
"""
import os
import subprocess
import sys
import tempfile

VIDEO = (".mp4", ".mkv", ".avi", ".mov", ".m4v", ".mpg", ".mpeg", ".wmv", ".ts", ".webm", ".m2ts", ".mts", ".flv", ".3gp", ".ogv")
CLIP, WIDTH, FPS = 2.0, 480, 8
PALETTE = "split[a][b];[a]palettegen=max_colors=128[p];[b][p]paletteuse=dither=bayer:bayer_scale=5"


def clips_for(seconds):
    """How many two-second clips a video of this length gets. 0 means use all of it."""
    for limit, n in ((10, 0), (60, 4), (300, 6), (1200, 8), (3600, 10)):
        if seconds < limit:
            return n
    return 12


def starts(seconds, n):
    """Each clip sits in the middle of its slice, which avoids openings and credits."""
    return [round(max(0.0, min(seconds * (i + 0.5) / n - CLIP / 2, seconds - CLIP)), 2) for i in range(n)]


def duration(path):
    r = subprocess.run(["ffprobe", "-v", "error", "-show_entries", "format=duration", "-of", "csv=p=0", path], capture_output=True, text=True, timeout=60)
    try:
        return float(r.stdout.strip())
    except ValueError:
        return 0.0


def ffmpeg(args, dest):
    """Write beside the target, then rename, so a stopped run leaves nothing half written."""
    root, ext = os.path.splitext(dest)
    part = root + ".partial" + ext
    try:
        ok = subprocess.run(["nice", "-n", "15", "ffmpeg", "-nostdin", "-v", "error", "-y", *args, part], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, timeout=900).returncode == 0
    except (OSError, subprocess.TimeoutExpired):
        ok = False
    if ok and os.path.exists(part) and os.path.getsize(part):
        os.replace(part, dest)
        return True
    if os.path.exists(part):
        os.remove(part)
    return False


def preview(video, dest):
    seconds = duration(video)
    scale = "fps=%d,scale=%d:-2:flags=lanczos" % (FPS, WIDTH)
    n = clips_for(seconds)
    if n == 0 or seconds <= 0:
        return ffmpeg(["-t", "10", "-i", video, "-an", "-vf", scale + "," + PALETTE, "-loop", "0"], dest)
    with tempfile.TemporaryDirectory() as tmp:
        listing = os.path.join(tmp, "list.txt")
        with open(listing, "w") as f:
            for i, at in enumerate(starts(seconds, n)):
                if not ffmpeg(["-ss", str(at), "-t", str(CLIP), "-i", video, "-an", "-vf", scale, "-c:v", "ffv1"], os.path.join(tmp, "c%d.mkv" % i)):
                    return False
                f.write("file 'c%d.mkv'\n" % i)
        return ffmpeg(["-f", "concat", "-safe", "0", "-i", listing, "-vf", PALETTE, "-loop", "0"], dest)


def collage(previews, dest):
    cells = 1 if len(previews) < 2 else 4
    picks = [previews[int(i * len(previews) / cells) % len(previews)] for i in range(cells)]
    w, h = (1280, 720) if cells == 1 else (640, 360)
    args, graph = [], []
    for k, p in enumerate(picks):
        args += ["-i", p]
        graph.append("[%d:v]scale=%d:%d:force_original_aspect_ratio=increase,crop=%d:%d,setsar=1[c%d]" % (k, w, h, w, h, k))
    last = "[c0]"
    if cells == 4:
        graph.append("[c0][c1][c2][c3]xstack=inputs=4:layout=0_0|640_0|0_360|640_360[m]")
        last = "[m]"
    graph.append(last + "null[o]")
    return ffmpeg(args + ["-filter_complex", ";".join(graph), "-map", "[o]", "-frames:v", "1", "-q:v", "3"], dest)


def run(folder, apply):
    counts = {"videos": 0, "previews": 0, "folders": 0, "failed": 0}
    for top, dirs, files in os.walk(folder, topdown=False):
        have = []
        for name in sorted(files):
            if not name.lower().endswith(VIDEO) or ".partial." in name:
                continue
            counts["videos"] += 1
            video = os.path.join(top, name)
            gif = os.path.splitext(video)[0] + "-animatedfanart.gif"
            if not os.path.exists(gif):
                if apply and not preview(video, gif):
                    counts["failed"] += 1
                    continue
                counts["previews"] += 1
            if os.path.exists(gif):
                have.append(gif)
        cover = os.path.join(top, "folder.jpg")
        if apply and have and not os.path.exists(cover):
            counts["folders" if collage(have, cover) else "failed"] += 1
    return counts


if __name__ == "__main__":
    if len(sys.argv) < 2 or not os.path.isdir(sys.argv[1]):
        print(__doc__)
        sys.exit(2)
    do = "--apply" in sys.argv[2:]
    c = run(sys.argv[1], do)
    print("Videos: %d. Previews %s: %d. Folder covers made: %d. Failed: %d." % (c["videos"], "made" if do else "to make", c["previews"], c["folders"], c["failed"]))
