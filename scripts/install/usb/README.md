# The Statecraft USB installer (W-0813) and live mode (W-0814)

A stick made from this folder installs Debian 13 and Statecraft on a blank PC with no question and
no network. **The install erases the first disk of the PC that is not the stick.** The boot menu of
the stick says so and starts by itself after ten seconds.

| File | Job |
|---|---|
| `build-usb.sh` | Makes the image on a box that holds a working full install and the map baseline files. |
| `preseed.cfg` | The answer file of the Debian installer. It holds no password and no key. |
| `pick-disk.sh` | Names the disk to install on: the first disk that is not the stick. |
| `late.sh` | The last step of the Debian installer: copies the files of the stick to the disk and arms the first start. |
| `statecraft-firstboot.service` | Runs `firstboot.sh` at the first start of the new system. |
| `firstboot.sh` | Installs Docker from the stick, loads the container images, puts the code and the map baseline in place, starts Statecraft, loads the base, checks every row count against the manifest, and sets up the screen. |
| `packages.list` | The Debian packages the stick carries. |
| `build-live.sh` | Makes the live system of the stick: a small Debian that starts from the stick and runs in memory. |
| `live-root.sh` | Runs inside a Debian container and makes the live system files (`build-live.sh` starts it). |
| `live-start.sh` | Starts Statecraft in the live system: the images and the code go to memory, then the screen opens. |
| `statecraft-live.service` | Runs `live-start.sh` in a system that was started in live mode. |

## Live mode: try Statecraft with no install (W-0814)

A stick made with `CGA_USB_LIVE=1` has two lines in its boot menu:

1. **Try Statecraft (no change to this PC)**. This line starts by itself after 30 seconds. A small
   Debian starts from the stick and runs in the memory of the PC. `live-start.sh` loads the
   container images and the code from the stick to memory, starts Statecraft and opens the screen.
   It mounts no disk of the PC, it uses no swap area, and it keeps no state: after power off the
   PC is as it was. The map baseline is not loaded in live mode (it does not fit in memory).
2. **Install Statecraft (erases the first disk of this PC)**. The person chooses this line (on a
   BIOS PC: types the word `install`). The install is the one of W-0813.

A PC with too little memory for live mode gets one plain line that says so, and that an install is
still possible. A stick made without `CGA_USB_LIVE=1` has the install line only, as before.

```bash
CGA_USB_LIVE=1 CGA_DEBIAN_ISO=... CGA_DEBIAN_ISO_SHA256=... bash scripts/install/usb/build-usb.sh
```

The contract tests are `bash tests/deploy/test_usb_live.sh` (every outside program is a stub). The
real run is left for the desk: start a virtual machine with a blank disk image from the stick,
take the sha256 of the disk image file, choose the live line, see the Statecraft shell on the
screen, power off, and take the sha256 of the disk image file again. The two values are equal.

## What the person sees

1. The boot menu of the stick, then the Debian installer with no question, then a restart.
2. The lines of the first start on the first screen: each line names the step, the count and the time.
3. The screen of the box. The box has no account, so the first page is the Statecraft intro (the
   first start, `/first-start`). The first start follows, then the home page.

## Make the image

```bash
CGA_DEBIAN_ISO=/path/to/debian-13-amd64-DVD-1.iso \
CGA_DEBIAN_ISO_SHA256=<the sha256 from the SHA256SUMS file of debian.org> \
bash scripts/install/usb/build-usb.sh
```

The image is `dist/usb/statecraft-usb.iso`, with its sha256 beside it. `--dry-run` prints every
step and changes nothing. The settings are at the top of `build-usb.sh`. A second run goes on after
the last finished unit.

The image holds the tracked code of the current commit, `vendor/`, `public/build/`, the container
images of `docker compose config --images`, the Debian packages and the map baseline files. It never
holds `.env` or anything under `storage/app` except the map baseline, which has no person data.

## The run in a virtual machine (the desk)

The contract tests (`bash tests/deploy/test_usb_installer.sh`) run every script with the outside
programs stubbed. They do not start an installer. The real run is:

1. Make the image on a box with the full install and the baseline.
2. Start a blank virtual machine from the image (UEFI and then BIOS), with no network card.
3. Check: no question is asked; the box restarts; the first start lines end with "This box is
   ready"; the screen shows the Statecraft intro; the first start ends on the home page; the row
   counts of `storage/app/baseline/load/counts.tsv` equal the manifest.

The first start of a box runs again at the next start of the box when it did not finish, and goes
on after its last finished step. Its log is `/var/lib/statecraft-firstboot/firstboot.log`.
