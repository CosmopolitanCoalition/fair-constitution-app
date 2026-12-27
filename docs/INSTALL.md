# Install Statecraft

This guide is for people who have never installed a system. Read one part, do the steps in order, and stop
when a step does not look as described. The last part says what to do then.

A computer that runs Statecraft is called a **box** in the app.

> ⚠️ Statecraft is an early version. Do not make it the only place for something you cannot lose.

> **The ready-made images are not published yet.** When they are, they will be on the
> [releases page](https://github.com/CosmopolitanCoalition/fair-constitution-app/releases). Until then, use
> [the one command](#on-the-computer-you-use-every-day).

## Choose your way

| You have | Use | Time you need to be there |
|---|---|---|
| A PC you can give to Statecraft | [USB stick](#a-usb-stick-for-a-pc) | About 15 minutes of questions, then the box works alone |
| A Raspberry Pi 4 or 5 | [Card, set `pi5`](#a-card-for-a-raspberry-pi) | About 10 minutes |
| A Raspberry Pi 3B+ and a box that already runs | [Card, set `pi3`](#a-card-for-a-raspberry-pi): a screen and a voice for that box | About 10 minutes |
| A Windows PC, a Mac or a Linux computer you use for other things | [One command](#on-the-computer-you-use-every-day) | About 10 minutes, then it works alone |

### What the computer needs

| | Full install | Light install |
|---|---|---|
| Memory | about 6.3 GB or more | less than that |
| Disk of the PC | 100 GB or more (the full install uses about 53 GB on its first day) | the same |
| What runs | All parts, for a household, an organization or a community | The main parts, for a few people |
| Processor | 64-bit: Intel or AMD (USB stick), or ARM (Raspberry Pi) | The same |

The installer measures the memory and chooses by itself. Connect the box to your router with a network
**cable** for the install. The stick and the card do not set up Wi-Fi.

## A USB stick for a PC

**The install erases the disk that you choose.** First copy everything you want to keep to another place.

You need: the PC, a USB stick of 32 GB or more (it is erased too), another computer to write the stick, a
network cable, a screen and a keyboard.

### 1. Write the stick

1. Download the file `statecraft-usb.iso` from the releases page. It is large. When it comes in parts, the
   page says how to join them.
2. Install [balenaEtcher](https://etcher.balena.io/) and start it.
3. Choose **Flash from file** and pick `statecraft-usb.iso`.
4. Choose **Select target** and pick your USB stick. Look at the name and the size twice.
5. Choose **Flash** and wait until it says that it is finished.

You do not need to format the stick before. Windows may say that it cannot read the stick, and may offer to
format it. Choose **Cancel**: the stick is right.

*With Rufus:* pick the file, press START, and choose **Write in DD Image mode** when Rufus asks.

### 2. Start the PC from the stick

1. Switch the PC off. Put the stick in. Connect the network cable.
2. Switch the PC on and press the key for the boot menu again and again. The key is often F12, F11, F9, F8 or
   Esc. The first screen of the PC often names it.
3. Choose the USB stick. If you see it two times, choose the line with **UEFI**.
4. A menu appears. Choose **Install Statecraft (you choose the disk)**.

### 3. Answer the questions

Statecraft runs on a system called Debian. Its installer asks:

1. The language, the country and the keyboard. Move with the arrow keys, and press Enter to go on.
2. The name of the PC. Any short name is good, for example `kitchen`.
3. Your name, a short account name, and a password two times. **Write the password down.** It is for the
   computer itself. You make your Statecraft account later.
4. The time zone, when your country has more than one.
5. How to use the disk. Choose **Guided - use entire disk**.
6. The disk. When there is more than one, look at the size of each, so that you do not choose the wrong one.
7. A list of what will be made. Choose **Finish partitioning and write changes to disk**.
8. The last question, **Write the changes to disks?** It names the disk. **Yes** erases it.

An older PC asks one more question, **Device for boot loader installation**. The right disk is chosen already, so
press Enter. Now the installer copies about 20 GB from the stick to
the disk. This takes from 5 minutes to an hour, and the screen shows the copied amount.

### 4. Wait for the first start

The PC restarts. Take the stick out at that moment. Then lines on the screen show each step, with a count and
the time. You can leave the PC alone. If the power fails, switch it on again: it goes on where it stopped.

The map of the world loads in the background while you set up the box. It can take more than an hour, and pages
can open slowly until it is done. When a question about your place finds nothing yet, choose **Skip for now** and
give your place later on the home page.

At the end the screen shows **Welcome to Statecraft**. Go to [The first start](#the-first-start).

## A card for a Raspberry Pi

You need: the Raspberry Pi with its power supply, a card, another computer to write the card, and a network
cable. A good card is faster and lives longer.

| Set | For | Card | What it does |
|---|---|---|---|
| `pi5` | Raspberry Pi 5, or a Pi 4 with 4 GB or more | 64 GB or more | A whole box |
| `pi3` | Raspberry Pi 3B+ | 8 GB or more | A screen and a voice for a box you already have |

1. Download `statecraft-pi5.img` or `statecraft-pi3.img` from the releases page.
2. Install [Raspberry Pi Imager](https://www.raspberrypi.com/software/) and start it.
3. Choose your Raspberry Pi. For the system choose **Use custom**, and pick the file.
4. Choose your card and write it. If the program asks to change settings, choose **No**.
5. *Only for the set `pi3`:* open the card on your computer. In the file `statecraft-node.txt`, write the
   address of your box, for example `http://192.168.1.20:8080`.
6. Put the card into the Pi. Connect the screen, the network cable, and the power last.

The set `pi5` ends with **Welcome to Statecraft**. The set `pi3` ends with a short code. On your box, open
**Settings**, then **Apps and devices**, and type the code.

## On the computer you use every day

Statecraft runs inside a free program called Docker, and your other programs stay as they are. The computer
must be on when you want to use Statecraft.

**1. Install Docker.** On Windows or a Mac, install
[Docker Desktop](https://www.docker.com/products/docker-desktop/), open it, and wait until it says that it is
running. On Linux, follow [Docker's own steps](https://docs.docker.com/engine/install/). There is
[more help with Docker](guides/install/docker.md), a [longer guide for Windows](guides/install/windows.md), and a
[guide for a rented computer in the cloud](guides/install/cloud.md).

**2. Get the start command, look at it, and run it.**

*Windows:* press the Start key, type `PowerShell`, press Enter, and paste these lines one at a time:

```powershell
irm https://raw.githubusercontent.com/CosmopolitanCoalition/fair-constitution-app/main/get-started.ps1 -OutFile get-started.ps1
```

```powershell
notepad get-started.ps1
```

```powershell
powershell -ExecutionPolicy Bypass -File .\get-started.ps1
```

*Mac or Linux:* open Terminal and paste these lines one at a time. Without `curl`, use
`wget -O get-started.sh` and the same address.

```bash
curl -fsSL -o get-started.sh https://raw.githubusercontent.com/CosmopolitanCoalition/fair-constitution-app/main/get-started.sh
```

```bash
less get-started.sh
```

```bash
bash get-started.sh
```

The second line shows you the file before it runs. The first run downloads and builds everything. It can take
half an hour or more.

**3. Open Statecraft.** The browser opens by itself at the end. If not, open <http://localhost:8080>.

**To update,** run the same start command again. Your data and your settings stay.

## The first start

The first start asks one thing on each screen: the language, light or dark, the size of the text, the sound,
your name, how you sign in, and where the box is. You can skip most screens and change every answer later.

**Open it on your phone.** Every phone, tablet and computer in your home can use the box. Open a browser on the
same network and type the address of the box with `:8080` at the end, for example `http://192.168.1.20:8080`. The
box shows its address under **Settings**, then **This box**. In the menu of the browser, "Add to home screen"
keeps it as an app.

## Add a second box at home

1. Install the second box in one of the ways above.
2. On the first box, open the page **Connect to another box**. If links are off, choose **Switch on links to
   other boxes**.
3. At the first start of the second box, choose **Join my household's box**. It looks for boxes in your home
   network. If it finds none, type the address of the first box.
4. Choose **Ask to join**. Both boxes show numbers. Check that the numbers are the same.
5. On the first box, choose **The numbers match**. The two boxes are linked.

A link does not open your things to the other box by itself. You choose what to share.

## Reach the box from outside your home

Nobody outside your home can open the box after an install. To change that, sign in as the owner and open
`/node/reach` on the box. The page checks your connection and gives the steps. You do not need to open a port
on your router for the way with a Cloudflare tunnel.

## The map of the world

The stick and the `pi5` card carry the whole map: more than 950,000 places with their borders, their
population and their districts. A box from the one command can get it from a linked box that has it: open
**What runs where** and look for the map data. It can also build a map
[from the public sources](DATA_ACQUISITION.md). That takes many hours for the whole world.

## When something does not work

| What you see | What to do |
|---|---|
| The PC starts its old system | The boot menu was not open. Try step 2 again, and press the key earlier. |
| The PC does not list the stick | Write the stick again with balenaEtcher. Try another USB port. |
| "Secure Boot" or a security message | Open the settings of the PC (often F2 or Del at the start), switch Secure Boot off, and try again. |
| The first start stops with a message | Switch the PC off and on. It goes on after the last finished step. |
| The page does not open on another device | Check that both are in the same network, and that the address ends with `:8080`. Guest Wi-Fi often blocks this. |
| `localhost:8080` does not open | Open Docker Desktop and wait until it is running. Then run the start command again. |

If this does not help, write what you did and what you saw in an
[issue](https://github.com/CosmopolitanCoalition/fair-constitution-app/issues). An issue is public: write no
password, no address and no key in it. You can also ask on
[Discord](https://cosmopolitancoalition.org/discord/).
