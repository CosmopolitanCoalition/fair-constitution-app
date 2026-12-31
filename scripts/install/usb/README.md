# The Statecraft USB installer (W-0813) and live mode (W-0814)

## The ready image (the one a person gets)

`build-ready.sh` makes the image that a person writes to a stick. The stick carries a **finished** system:
Debian 13, the programs, the Statecraft code, the container images already in Docker, and the database with
the map base loaded and every index built. The PC of the person installs, unpacks, loads and checks nothing.

1. The PC starts from the stick (`live-boot`; the signed start programs, so Secure Boot stays on).
2. One page asks the language and the disk, and asks one time to confirm (`ready-page.html`,
   `ready-server.py`; `ready-text.sh` on a PC with no graphics). **It never chooses a disk by itself.**
3. `ready-install.sh` makes the partitions and copies the system and the database to the disk. One bar.
4. The person takes the stick out and restarts.
5. `ready-start.sh` runs one time: the box makes its own keys and its own database password, and starts
   Statecraft. The screen shows the welcome page with the QR code for a phone.

```
bash scripts/install/usb/build-ready.sh
```

The steps on the box that builds: `ready-db.sh` (the database, the long step), `ready-root.sh` (the system
tree), `ready-pack.sh` (the image). Each step is kept, so a second run goes on after the last finished step.
The image is an ISO file with the start programs of the Debian stick. The database is in pieces under 4 GB,
which the installer reads as one stream. Remote login is off in the image and no login key is in it. The owner
turns remote login on in the first start or under My Box; the box then makes the password and the key and
shows them on its screen.

## The older installer (Debian installer and first-start install)

A stick made from this folder installs Debian 13 and Statecraft on a PC with no network. The Debian
installer asks its usual questions: the language, the country, the keyboard, the name, the account and
its password, the name of the PC, and the disk. **It never chooses a disk by itself.** The person
chooses the disk and confirms the change before anything is written.

Write the image to the stick as a raw copy (balenaEtcher does only that; in Rufus choose "DD Image mode").
The image brings its own layout, so the stick needs no format before. The mode "ISO Image mode" of Rufus
copies the files to FAT32, which holds no file of 4 GB or more; the two large map files are on the stick
in pieces for that reason (`CGA_USB_CUT_MB`), and `firstboot.sh` joins them.

| File | Job |
|---|---|
| `build-usb.sh` | Makes the image on a box that holds a working full install and the map baseline files. |
| `preseed.cfg` | The answer file of the Debian installer. It holds no password and no key. |
| `ask-name.sh` | Asks the name of the PC, just before the disk question. |
| `boot-disk.sh` | Puts the start program on the disk of the new system, never on the stick. |
| `late.sh` | The last step of the Debian installer: copies the files of the stick to the disk and arms the first start. |
| `statecraft-firstboot.service` | Runs `firstboot.sh` at the first start of the new system. |
| `firstboot.sh` | Installs Docker from the stick, loads the container images, puts the code and the map baseline in place, starts Statecraft, loads the base, checks every row count against the manifest, and sets up the screen. |
| `packages.list` | The Debian packages the stick carries. |
| `usb.conf` (made by `build-usb.sh`) | The account, the host name, the project name and the version of the light install. |
| `build-live.sh` | Makes the live system of the stick: a small Debian that starts from the stick and runs in memory. |
| `live-root.sh` | Runs inside a Debian container and makes the live system files (`build-live.sh` starts it). |
| `live-store.sh` | Runs inside a Debian container and makes the program store of live mode: the images and the code in one read-only file. |
| `live-start.sh` | Starts Statecraft in the live system: the store is opened on the stick, only the lists and the changes are in memory, then the screen opens. |
| `statecraft-live.service` | Runs `live-start.sh` in a system that was started in live mode. |

## Live mode: try Statecraft with no install (W-0814)

A stick made with `CGA_USB_LIVE=1` has two lines in its boot menu:

1. **Try Statecraft (no change to this PC)**. This line starts by itself after 30 seconds. A small
   Debian starts from the stick and runs in the memory of the PC. `live-start.sh` opens the
   container images and the code on the stick (`live/store.squashfs`, read only), starts the light
   install and opens the screen. Only the lists of Docker, the database and the changes are in
   memory, so a PC with 3 GB can run it. The stick stays in the PC.
   It mounts no disk of the PC, it uses no swap area, and it keeps no state: after power off the
   PC is as it was. The map baseline is not loaded in live mode (it does not fit in memory).
2. **Install Statecraft (you choose the disk)**. The person chooses this line (on a
   BIOS PC: types the word `install`). The install is the one of W-0813.

A PC with too little memory for live mode gets one plain line that says so, and that an install is
still possible. A stick made without `CGA_USB_LIVE=1` has the install line only, as before.

```bash
CGA_USB_LIVE=1 CGA_DEBIAN_ISO=... CGA_DEBIAN_ISO_SHA256=... bash scripts/install/usb/build-usb.sh
```

The contract tests are `bash tests/deploy/test_usb_live.sh` (every outside program is a stub). The
real run is in a virtual PC (`scripts/ops/usb_vm.sh`, on a box with `/dev/kvm`):

```bash
bash scripts/ops/usb_vm.sh new-disk
bash scripts/ops/usb_vm.sh hash                       # the disk before
bash scripts/ops/usb_vm.sh start --iso dist/usb/statecraft-usb.iso
bash scripts/ops/usb_vm.sh shot screen.png            # after some minutes: the Statecraft shell
bash scripts/ops/usb_vm.sh cut
bash scripts/ops/usb_vm.sh hash                       # the same value
```

## What the person sees

1. The boot menu of the stick, then the questions of the Debian installer, then a restart. The stick can
   stay in a UEFI PC: its menu finds the installed box and starts it. On a BIOS PC take it out at the
   restart.
2. The lines of the first start on the first screen: each line names the step, the count and the time.
3. The screen of the box. The box has no account, so the first page is the Statecraft intro (the
   first start, `/first-start`). The first start follows, then the home page.

## Which install the PC gets

The stick carries two installs. `firstboot.sh` measures the memory of the PC and takes one.

- **Full install**: a PC with about 6.3 GB of memory or more. The services of a community box.
- **Light install**: a PC with less. The app image and the interface are prebuilt, six small services
  run, and nothing is downloaded. The stick holds this install as a release folder with a checksum
  list (made by `scripts/release/build-local.sh`).

The box needs a network cable for the network. The stick sets no Wi-Fi.

## Make the image

```bash
CGA_DEBIAN_ISO=/path/to/debian-13-amd64-netinst.iso \
CGA_DEBIAN_ISO_SHA256=<the sha256 from the SHA256SUMS file of debian.org> \
bash scripts/install/usb/build-usb.sh
```

The finished stick (`build-ready.sh` and the `ready-*.sh` files) starts PCs of both types, amd64 and arm64: `ready-pack.sh`
puts both systems on it. The rest of this section is about the older stick of `build-usb.sh`, which has one type.

The small `netinst` image is enough. The stick has the processor type of the box that makes it (amd64
or arm64), because the container images do. Give the Debian image of that type. An arm64 stick starts
arm64 PCs with UEFI. A Raspberry Pi does not start from it; use `get-started.sh` on Raspberry Pi OS.

The image is `dist/usb/statecraft-usb.iso`, with its sha256 beside it. `--dry-run` prints every
step and changes nothing. The settings are at the top of `build-usb.sh`. A second run goes on after
the last finished unit.

A small stick with no map files: set `CGA_USB_BASELINE=0`. The first start then skips the load, says so, and the
box downloads the map data and the communities of Earth in the background when it has a network
(`scripts/baseline/README.md`). Without this setting the stick carries them.

The image holds the tracked code of the current commit, `vendor/`, `public/build/`, the container
images a fresh box needs (`docker compose config --images` with the settings of `.env.example`), the Debian packages and the map baseline files. It never
holds `.env` or anything under `storage/app` except the map baseline, which has no person data.

## The run in a virtual machine (the desk)

The contract tests (`bash tests/deploy/test_usb_installer.sh`) run every script with the outside
programs stubbed. They do not start an installer. The real run is:

1. Make the image on a box with the full install and the baseline.
2. Start a blank virtual machine from the image, with no network card:
   `bash scripts/ops/usb_vm.sh new-disk`, then `bash scripts/ops/usb_vm.sh start --iso <image>`. On an
   amd64 box do it again with `VM_BOOT=bios`. After the restart of the installer the same PC starts
   from its disk (`cut`, then `start` with no `--iso`).
3. Check: only the questions above are asked; the box restarts; the first start lines end with "This box is
   ready"; the screen shows the Statecraft intro; the first start ends on the home page while the map still loads in the
   background; at the end of the load the row
   counts of `storage/app/baseline/load/counts.tsv` equal the manifest.

The first start of a box runs again at the next start of the box when it did not finish, and goes
on after its last finished step. Its log is `/var/lib/statecraft-firstboot/firstboot.log`.
