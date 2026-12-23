# Publishing a release

This page gives the order of steps for one public release. It records what is built in
`scripts/release/` and `.github/workflows/release.yml`. The code is the authority.

**No step here runs before the operator says "publish" and names the version.** Steps 1 to 4 make
files on the desk only. Steps 5 and 6 are public.

## What a release is

A release is the tag `v<version>` and the files attached to it. It has two readers.

| Reader | What it reads | Where the checksum is |
|---|---|---|
| The update page of a node (`device-control/node_update.py`) | `RELEASE.json` and `RELEASE.sha256` inside the tag; then `interface-build-<version>.tar.gz` from the release, when `RELEASE.json` names it | `RELEASE.sha256` for every file of the tag; `RELEASE.json` for the interface file |
| The light install (`scripts/install/light-install.sh`) | `VERSION` of the newest release, then `SHA256SUMS`, `images-<version>.txt` and `cga-assets-<version>.tar.gz` | `SHA256SUMS` |

A release that lacks one of these files stops one reader at its download.
`scripts/release/release_set.py check <version> <folder>` checks the whole set. Both publish paths
run it before they attach a file.

The installer images (the USB stick, the Raspberry Pi cards) ride on the same release with their
own list, `INSTALLERS.sha256`. The code host takes no file of 2 GiB or more, so a larger image goes
in parts of 1900 MB. `release_set.py join` makes the image again and checks it.

## The order

1. Build the interface on the desk: `npm ci && npm run build`.
2. Write the release notes to a text file. The draft of the first release is
   `docs/operations/release/FIRST_RELEASE_NOTES.txt`.
3. `python3 scripts/release/make_release.py <version> --notes <file> --assets public/build`
   It writes and stages `RELEASE.json` and `RELEASE.sha256`, and writes the interface file to
   `storage/app/releases/`. It commits nothing.
4. Build the set with no push, and read the result:
   `CGA_RELEASE_INSTALLERS="<image files>" bash scripts/release/build-release.sh <version>`
   The set is in `dist/<version>/`. The last lines are the checksum lists and
   "The release set <version> is whole".
5. **Public, on the operator's word.** Commit the two files, make the tag, push the branch and the tag:
   `git commit -m "Release <version>"`, `git tag -a v<version> -m "Release <version>"`,
   `git push origin main v<version>`.
6. **Public.** Attach the files, by one of two paths. Both end with the same set.
   - The desk: `CGA_RELEASE_INSTALLERS="<image files>" bash scripts/release/build-release.sh <version> --push`
     It pushes the app image for arm64 and amd64 and makes the release with every file of `dist/<version>/`.
   - The tag run: the push of the tag starts `.github/workflows/release.yml`. It builds the light
     files, makes the interface file from its own build, and takes it only when its sha256 is the one
     in `RELEASE.json`. When the bytes differ it takes the file the desk attached. With no such file
     the run stops before it attaches anything, and says so.
7. Check from a box: Settings, Update shows the version and the notes. Run the update on a test node
   first. Run `CGA_VERSION=<version> bash scripts/install/light-install.sh --dry-run` on a small box.

## What is proven, and what is not

- Proven by `tests/deploy/test_release_set.py`: the set made by the real scripts passes the check;
  each missing or changed file is a named fault; both readers read the same set from a local
  address with their own download and checksum code; an installer image in parts joins to the same
  bytes; neither publish path attaches a file before the check.
- Proven on a test node (W-0650): update and roll back from test releases.
- Not proven: the tag run on the code host. It runs only when a tag is pushed.
