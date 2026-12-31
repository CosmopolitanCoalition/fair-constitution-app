# The Statecraft card for a Raspberry Pi (W-0815)

A card made from this folder brings a blank Raspberry Pi to Statecraft with no keyboard, no
question and no build on the Pi. The image is Raspberry Pi OS Lite (64-bit) with the Statecraft
files inside.

| File | Job |
|---|---|
| `build-pi.sh` | Makes the image on an arm64 box (a Raspberry Pi 5) that holds a working full install. |
| `pi-image.sh` | The image work. It runs in a container: it reads the packages with the package program of the Raspberry Pi OS image, puts the files into the image, and checks the finished image. |
| `firstboot-satellite.sh` | The first start of the set pi3. On the card its name is `firstboot.sh`. |
| `packages-satellite.list` | The Debian packages of the set pi3. |
| `../usb/build-usb.sh` | Writes the files of the set pi5. They are the files of the USB stick (`CGA_USB_PAYLOAD_ONLY=1`). |
| `../usb/firstboot.sh` | The first start of the set pi5. With `BOARD=pi` it leaves the network and the package sources of Raspberry Pi OS as they are. |
| `../usb/statecraft-firstboot.service` | Runs the first start once, with its lines on the screen. |

## The finished card for a Raspberry Pi 3 and a Raspberry Pi 5 (the one a person gets)

`ready-pi.sh` makes one card for every Pi. It carries a **finished** system, as the PC image does: the
programs, the container images already in Docker, and the database. The Pi loads nothing at its first start.
A Pi 3 with 1 GB of memory gets the light install and a Pi 5 with 8 GB gets the full one. The code, the first
start and the interface are the same. The card holds no map: a small box uses the map of a linked box, and a
large one gets its own in the background.
It uses `../usb/ready-root.sh` with `READY_BOARD=pi`. The modes are `root`, `data`, `verify` and `check`;
the top of the script says what each one reads. The card is 16 GB or more. The image can be made on a PC.
The two sets below are the older way: they install at the first start.

## The two sets

| Set | For | What the card carries | What the Pi runs |
|---|---|---|---|
| `pi5` | Raspberry Pi 5, and a Pi 4 with 4 GB or more | Docker, the container images, the code with the built interface, the map baseline (the base with the communities and the maps) | The full node. A Pi with too little memory for the full node gets the light node (the rule of `light_lib.sh`). No network is needed. |
| `pi3` | Raspberry Pi 3B+ (1 GB of memory) | The screen programs, the scripts of the screen and of the room voice, the wake word packages | The full-screen display and the voice satellite. No Docker, no database, no map data and no assistant: these come from the Statecraft node of the household, over the network. |

A Pi 3B+ needs the address of its node. It is one line in the file `statecraft-node.txt` on the
part of the card that every PC can open. `CGA_PI_NODE_URL` writes it when the image is made. A
person can also write it after the card is written. With no address the Pi says on its screen what
to write, and reads the file again at its next start.

## Make the image

On the arm64 box, in the code folder:

```bash
export CGA_PI_OS_IMAGE=/path/to/raspios-trixie-arm64-lite.img.xz
export CGA_PI_OS_SHA256=<the sha256 from the .sha256 file beside it on raspberrypi.com>
export CGA_BASELINE_OUT=/path/to/baseline/out        # set pi5: the map baseline files
bash scripts/install/pi/build-pi.sh                   # set pi5
CGA_PI_SET=pi3 CGA_PI_NODE_URL=http://192.0.2.10:8080 bash scripts/install/pi/build-pi.sh
```

The steps: check the Raspberry Pi OS image against its sha256, unpack it, collect the packages,
write the Statecraft files with their checksum list, put them into the image, check the finished
image. A second run goes on after the last finished unit. The image and its `.sha256` are in
`dist/pi/`. An image that fails its check is not given out (exit 9).

## Write the card

Use Raspberry Pi Imager: Choose OS, Use custom, the file `statecraft-pi5.img` or
`statecraft-pi3.img`. Change no setting of the Imager: a setting there would make an account or
switch on SSH. On Linux: `sudo dd if=statecraft-pi5.img of=/dev/<the card> bs=4M conv=fsync`.
The card for the set pi5 is 16 GB or more, with the real map baseline larger. The card for the set
pi3 is 8 GB or more.

## What the image holds, and what it does not

- One Linux account (default `statecraft`) with a locked password. No password and no key.
- The SSH service is off. The keyboard question of Raspberry Pi OS and cloud-init are off.
- No `.env` and nothing of `storage/app` of the build box.
- Every file under `/opt/statecraft-usb` is in `PAYLOAD.sha256`. The first start checks each file
  before it installs anything, and removes the folder when it ends.

## The first start

The Pi grows the card to its full size (Raspberry Pi OS does that), then the service prints each
step on the screen with its count and the time. A run that lost its power goes on after the last
finished step. The set pi5 ends with the full-screen display on the Statecraft intro (the first
start page), then the home page. The set pi3 ends with the full-screen display on the page the
node gives a new screen; a person types its short code on the node under Settings, Apps and devices.

The network is a cable with DHCP. Wi-Fi is set later, in Statecraft or with `nmtui`.

## Tests

`bash tests/deploy/test_pi_image.sh` runs the real scripts with stubs for every outside program.

## What only a real Pi proves

The start program of the Pi (its firmware and kernel) reading the card, the growth of the card at
the first start, and the picture on a real screen. A virtual machine does not run the Pi firmware.
