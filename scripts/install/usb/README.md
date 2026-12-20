# The Statecraft USB installer (W-0813)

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
