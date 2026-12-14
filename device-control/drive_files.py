"""The files of a mounted USB drive (W-0741, lane box-files). Part of the device control service.

Three reads, and nothing else:
  page    one page of one folder, sorted, folders first. A folder is read up to a bounded number of entries.
  tree    the files of the allowed kinds under one folder (or one file), with their sizes, for a copy.
  read    the bytes of one file of an allowed kind, in one range, for the player or for a copy.

Every path is checked the same way: the real path, after links are resolved, must stay inside the
mount point. A file kind outside the list is refused. Nothing on the drive is ever run: the service
opens a file only to read its bytes, and only when it is a plain file.
"""
import os
import re
import stat

# The file kinds the display opens: what the player shows or plays. Every other kind is refused.
KINDS = {
    "jpg": ("image", "image/jpeg"), "jpeg": ("image", "image/jpeg"), "png": ("image", "image/png"),
    "gif": ("image", "image/gif"), "webp": ("image", "image/webp"),
    "mp4": ("video", "video/mp4"), "m4v": ("video", "video/mp4"), "webm": ("video", "video/webm"),
    "mkv": ("video", "video/x-matroska"), "mov": ("video", "video/quicktime"),
    "mp3": ("audio", "audio/mpeg"), "m4a": ("audio", "audio/mp4"), "ogg": ("audio", "audio/ogg"),
    "oga": ("audio", "audio/ogg"), "opus": ("audio", "audio/ogg"), "wav": ("audio", "audio/wav"),
    "flac": ("audio", "audio/flac"),
}

BLOCK = 64 * 1024
RANGE = re.compile(r"^bytes=(\d*)-(\d*)$")


class PathRefused(Exception):
    def __init__(self, code, message):
        super().__init__(message)
        self.code = code
        self.message = message


def kind_of(name):
    """The kind of a file by its name: image, video, audio, or None when the kind is not on the list."""
    ext = name.rsplit(".", 1)[-1].lower() if "." in name else ""
    return KINDS.get(ext, (None, None))[0]


def mime_of(name):
    ext = name.rsplit(".", 1)[-1].lower() if "." in name else ""
    return KINDS.get(ext, (None, None))[1]


def inside(base, path):
    return path == base or path.startswith(base + os.sep)


def resolve(mountpoint, rel):
    """The real path of a path on the drive. Refused when it is malformed or leaves the mount after links."""
    rel = rel if isinstance(rel, str) else ""
    if len(rel) > 1000 or "\x00" in rel:
        raise PathRefused(422, "That name is too long.")
    base = os.path.realpath(mountpoint)
    target = os.path.realpath(os.path.join(base, rel.lstrip("/")))
    if not inside(base, target):
        raise PathRefused(422, "That is not on the drive.")
    return base, target


def rel_of(base, target):
    path = os.path.relpath(target, base)
    return "" if path == "." else path.replace(os.sep, "/")


def page(mountpoint, rel, offset, size, cap):
    """One page of one folder. At most cap entries of the folder are read; the rest is counted as cut off."""
    base, target = resolve(mountpoint, rel)
    if not os.path.isdir(target):
        raise PathRefused(404, "That folder is not on the drive.")
    entries, cut = [], False
    with os.scandir(target) as it:
        for i, e in enumerate(it):
            if i >= cap:
                cut = True
                break
            if e.name.startswith("."):
                continue
            try:
                if e.is_symlink():
                    # A link is shown only when it points to a place on the same drive.
                    real = os.path.realpath(e.path)
                    if not inside(base, real):
                        continue
                    is_dir = os.path.isdir(real)
                    size_b = 0 if is_dir else os.stat(real).st_size
                else:
                    is_dir = e.is_dir(follow_symlinks=False)
                    size_b = 0 if is_dir else e.stat(follow_symlinks=False).st_size
            except OSError:
                continue
            entries.append({"name": e.name, "folder": is_dir, "size": size_b, "kind": "folder" if is_dir else (kind_of(e.name) or "other")})
    entries.sort(key=lambda x: (not x["folder"], x["name"].lower()))
    offset = max(0, int(offset or 0))
    part = entries[offset: offset + size]
    return {"path": rel_of(base, target), "entries": part, "offset": offset, "size": size, "total": len(entries),
            "more": offset + size < len(entries), "cut": cut}


def tree(mountpoint, rel, max_files):
    """The files of an allowed kind at or under one path. Links are not followed. Refused above max_files."""
    base, target = resolve(mountpoint, rel)
    name = os.path.basename(target) if target != base else ""
    if os.path.isfile(target):
        if not kind_of(target):
            raise PathRefused(415, "The display does not open that kind of file.")
        return {"name": name, "folder": False, "files": [{"path": "", "size": os.stat(target).st_size}], "bytes": os.stat(target).st_size}
    if not os.path.isdir(target):
        raise PathRefused(404, "That is not on the drive.")
    files, total = [], 0
    for root, dirs, names in os.walk(target, followlinks=False):
        dirs[:] = sorted(d for d in dirs if not d.startswith("."))
        for n in sorted(names):
            full = os.path.join(root, n)
            if n.startswith(".") or os.path.islink(full) or not kind_of(n):
                continue
            try:
                st = os.stat(full, follow_symlinks=False)
            except OSError:
                continue
            if not stat.S_ISREG(st.st_mode):
                continue
            if len(files) >= max_files:
                raise PathRefused(413, "That folder holds too many files to copy at once. Copy a smaller folder.")
            files.append({"path": os.path.relpath(full, target).replace(os.sep, "/"), "size": st.st_size})
            total += st.st_size
    return {"name": name, "folder": True, "files": files, "bytes": total}


def parse_range(header, length, cap):
    """The byte range asked for. Returns (start, end, partial). A range past the end is refused with 416."""
    if not header:
        return 0, max(0, length - 1), False
    m = RANGE.match(header.strip())
    if not m or (m.group(1) == "" and m.group(2) == ""):
        raise PathRefused(416, "That range is not valid.")
    if m.group(1) == "":
        n = int(m.group(2))
        start = max(0, length - n)
        end = length - 1
    else:
        start = int(m.group(1))
        end = int(m.group(2)) if m.group(2) != "" else length - 1
        end = min(end, length - 1)
    if start >= length or end < start:
        raise PathRefused(416, "That range is past the end of the file.")
    # One answer carries at most cap bytes. The player and the copy ask again for the rest.
    end = min(end, start + cap - 1)
    return start, end, True


def open_file(mountpoint, rel):
    """Opens one file of an allowed kind for reading. Returns (fd, size, name). Only a plain file opens."""
    base, target = resolve(mountpoint, rel)
    name = os.path.basename(target)
    if target == base or not kind_of(name):
        raise PathRefused(415, "The display does not open that kind of file.")
    flags = os.O_RDONLY | getattr(os, "O_NOFOLLOW", 0) | getattr(os, "O_NONBLOCK", 0) | getattr(os, "O_BINARY", 0)
    try:
        fd = os.open(target, flags)
    except OSError:
        raise PathRefused(404, "That file is not on the drive.")
    st = os.fstat(fd)
    if not stat.S_ISREG(st.st_mode):
        os.close(fd)
        raise PathRefused(415, "The display does not open that kind of file.")
    return fd, st.st_size, name


class Blocks:
    """The bytes from start to end, in blocks. The file closes at the end, or on close(), whichever comes first."""

    def __init__(self, fd, start, end):
        self.fd, self.start, self.end = fd, start, end

    def __iter__(self):
        try:
            os.lseek(self.fd, self.start, os.SEEK_SET)
            left = self.end - self.start + 1
            while left > 0 and self.fd is not None:
                b = os.read(self.fd, min(BLOCK, left))
                if not b:
                    break
                left -= len(b)
                yield b
        finally:
            self.close()

    def close(self):
        if self.fd is not None:
            os.close(self.fd)
            self.fd = None


def blocks(fd, start, end):
    return Blocks(fd, start, end)
