# Cosmopolitan Governance App (CGA)

**Community tools joined with personal, household and organization tools, on a mesh of nodes that people own.**

> ⚠️ **Early development — experimental and unverified.** This is pre-alpha software: not
> security-audited, not validated in real-world use, and its data formats can change at any time
> with no migration path. **Do not use it for real elections, real governance decisions, or real
> personal data.** It is for evaluation, development, and contribution only — at your own risk,
> with no warranty of any kind (see [LICENSE](LICENSE)).

We endeavor to answer the question: *for a given population, what are the optimal methods for
distributing power between all entities, such that the most individuals would agree that the
methods selected are the fairest that can be implemented?* — or — **how do we get eight billion
people to get along?**

## What this is now

This software runs on a box that you own. We call that box a **node**. One node keeps four
scales of life organized, with one sign-in and one permission system:

- **Personal tools.** Calendar, tasks, notes, contacts, an inbox, messages and calls, a vault
  for keys, and an assistant that can do only what you may do.
- **Household tools.** Every person starts in a household of one. A household has members,
  guests, invites, shared files and a named successor.
- **Organization tools.** Businesses, nonprofits, parties and informal groups, with members,
  boards and worker representation.
- **Community tools.** The CGA implements
  [A Fair Constitution (Cosmopolitan Template)](https://cosmopolitancoalition.org) as working
  software: residency, elections, legislatures, executives, courts, and nested jurisdictions
  from a neighborhood to the planet.

Every node starts with every part. Hosting a community on your node is optional. Seeing the
communities that other nodes host is part of every node.

Nodes link into a **mesh**. Anybody can create a node. A node asks to join a community, a
household, an organization or one person, and the owners of that side approve it. Privacy is
the default: nothing leaves a node unless its owner agreed. The links, the consent record and
the address model are built on one node. They are not yet proven between two real nodes.

The design is in [docs/architecture/NODE_PARADIGM.md](docs/architecture/NODE_PARADIGM.md).
Every document is listed in [docs/README.md](docs/README.md).

---

## Get started

Everything runs inside **Docker**, so you don't install databases or programming languages —
just Docker, then one command. Plan on ~20 GB of free disk and leaving the computer on for the
first run.

**Step 1 — install Docker.**

- **Windows / Mac:** install [Docker Desktop](https://www.docker.com/products/docker-desktop/),
  open it, and wait until it says **Engine running**.
- **Linux / Raspberry Pi:** install Docker Engine from the signed package source for your
  system, as shown at https://docs.docker.com/engine/install/ . Then
  `sudo usermod -aG docker $USER` and log out and back in.

**Step 2 — run the start command for your system.** It downloads the app, starts it, and opens
the setup page when it's ready. The first run builds everything — give it 10–30 minutes; later
starts take seconds.

The start command is a script file. Download it, read it, then run it. Nothing from the
network runs before you have read it.

**Windows 10 / 11** — open PowerShell (press **Start**, type `PowerShell`, press **Enter**) and paste:

```powershell
irm https://raw.githubusercontent.com/CosmopolitanCoalition/fair-constitution-app/main/get-started.ps1 -OutFile get-started.ps1
notepad get-started.ps1
powershell -ExecutionPolicy Bypass -File .\get-started.ps1
```

**macOS / Linux / Raspberry Pi** — open Terminal and paste:

```bash
curl -fsSL -o get-started.sh https://raw.githubusercontent.com/CosmopolitanCoalition/fair-constitution-app/main/get-started.sh || wget -O get-started.sh https://raw.githubusercontent.com/CosmopolitanCoalition/fair-constitution-app/main/get-started.sh
less get-started.sh
bash get-started.sh
```

*Already downloaded the code yourself (ZIP or `git clone`)? Run the same script from inside
that folder — `.\get-started.ps1` on Windows, `./get-started.sh` elsewhere — and it uses your
copy instead of downloading.*

**Updating:** re-run the same start command any time. It pulls the latest code and applies the
update automatically (database migrations, interface build, worker restart). Installs made from
a ZIP are connected to the update channel automatically on their next run — your settings and
data are never touched by an update.

**Step 3 — answer the questions in your browser.** The app comes up at
**<http://localhost:8080/setup>** and the setup wizard carries you the rest of the way:

1. **Create the world's database and your founder account.** The first page detects the empty
   database, applies the schema, and makes you this world's operator.
2. **Start a new world — or join an existing one?** Joining replicates an existing game onto
   this computer: enter the host's address and approve from there. Starting new continues below.
3. **Cosmic address** — which place this world is for: a neighborhood, a city, a country… up to
   the whole planet.
4. **Constitutional defaults** — the rules of the world. Template values are a starting
   reference, not locks; the founder can change them.
5. **Map data** — load real geography and population (see [Map data](#map-data) below).
6. **Districts and institutions** — district maps are drawn and the civic institutions are
   seated. You're in, signed in as the founder, with a live world.

**On a server or a cloud machine**, open the same page at that machine's address instead of
`localhost` (for example `http://10.0.0.6:8080/setup` over your VPN, or your domain once DNS is
set). The interface is a built bundle served on port 8080; no other port is needed.

**Didn't open?** Make sure Docker Desktop is running, give a first run a few more minutes (it's
still building), then reload the page.

## Running it on the internet

The steps above give you a world on **your own computer** — perfect for trying it out, and for
a home node others on your network can reach. To reach a node from the **public internet**:

- **Through a tunnel.** Sign in as the operator and open `/node/reach`. The page gives the steps
  for a Cloudflare Tunnel. No open port on your router is needed.
- **With your own domain and certificates.** Use the operator runbooks in
  [docs/operator/](docs/operator/README.md): certificates, the DNS broker, chat and calls.

It is the same app and the same one command on a rented cloud machine. The older step-by-step
cloud guide is kept as history at
[docs/archive/2026-07/FRESH-NODE-START-CLOUD.md](docs/archive/2026-07/FRESH-NODE-START-CLOUD.md).
It is not maintained.

## Map data

The world is built from real datasets: **geoBoundaries** (jurisdiction boundaries) and
**WorldPop** (population). Download them by following
[docs/DATA_ACQUISITION.md](docs/DATA_ACQUISITION.md).

**The start command asks where they are.** On the first run, the get-started script asks for
your map-data folder and points the app at it before the containers are built — so it's ready
from the moment the app comes up, with no extra steps. Already have your files at, say,
`D:\map-files`? Just type that when prompted. Don't have them yet? Leave it blank and download
them later from inside the app. To change the folder afterward, re-run the start script with
`-Reconfigure` (Windows) / `--reconfigure` (macOS/Linux) — it re-points the app and restarts it
for you, no Docker commands needed. (You can also preseed it non-interactively by setting
`CGA_ARCHIVE_PATH` before running.)

**A host that resizes (cloud boxes).** Every service returns at boot through Docker's restart
policy. A container keeps the memory caps it was created with, so after a resize the sizes must be
re-derived and the services recreated. On Linux with systemd, install the boot check once:
`./get-started.sh --install-boot-unit`. At every boot it runs `./get-started.sh --boot`: when the
host's RAM or cores changed it re-derives every value in the `DERIVED_KEYS` ledger, recreates the
services that are running, re-bakes the config cache and restarts Horizon. On an unchanged host it
does nothing. It never updates the code. A box that takes code only on the desk's word sets
`CGA_NO_PULL=1` in `.env`; `--rederive` and `--boot` never pull in any case.

Inside the app, the **Map data** step shows what it detected, lets you scope the import to a
single country for a fast first world, or download the datasets over the internet country by
country. The full planet is ~14 GB of source data and a 6–12 hour import.

## Languages

The app runs in **76 languages**: English, the six UN languages, Polish, Italian, Turkish, and every
language on the Cosmopolitan Coalition website's translation programme. Every string of the
interface and every server message exists in all of them, and all are switched on.

**Read this before you trust a screen in another language.** English is the source. Every other
language is a **machine draft**: produced by an open model under a constitutional glossary,
checked automatically for intact placeholders, tokens and citations, and then read in samples by a
reviewer model that graded each language. No human has yet read most languages end to end.

- **[Translation status](docs/i18n/TRANSLATION_STATUS.md)** — the table: one row per language with
  its coverage, its reading-review grade, and whether a native reader has signed off.
- **[Methods](docs/i18n/METHODS.md)** — how the text was made translatable, how the drafts were
  produced and gated, how the samples were read, and what the accessibility sweep checks.

**If you read one of these languages, you can fix it.** Sign in, add the language to your record,
and open the translation board at `/system/translations`: it queues the drafts for your language,
and each string you confirm or correct is recorded. The languages graded C in the status table
are the ones that need a reader first.

## Video library

Every screen's Learning Drawer can open a short film, narrated and captioned in **77 languages**
from one silent master: the Cosmopolitan Coalition website's 61 films, played by the same
multi-track player the website uses. The app ships the catalog, not the media (54.8 GB at the
website's quality: 17 GB of video, 38 GB of audio, 72 MB of captions).

**Getting the films onto a box.** Inside the app, the **Map data** step has a **Video library**
panel. It downloads the films from the public website into your local library, resumes after a
stop, and can be halted and resumed. It pulls all 61 films by default, or the ones you pick. The
same panel points the app at a folder you already have: set the library folder (`MEDIA_DIR`), then
re-run the start script so the containers pick it up. `MEDIA_DIR` is the `Subjects` folder
itself, laid out as `<Subject>/<Subject>-Silent.mp4`, `<Subject>/audio/<Subject>-<Language>.m4a`
and `<Subject>/captions/<Subject>-<Language>.vtt`, the website's own layout. A folder that
already holds that layout plays with no copy at all.

From a shell, the same engine is `php artisan media:pull` (website download, queued), `--sync`
for a box without a queue worker, `--source=folder --from=/media-source` to copy from a local
folder mounted through `MEDIA_SOURCE_DIR`, `--status` and `--halt`. Only the website-quality
files are copied; smaller variants in a source folder are ignored.

**Adding or replacing a film.** `/videos/manage` uploads a silent master, its audio tracks and
its caption tracks (the language is read from the `-<Language>` filename suffix, or chosen per
file), and assigns any film to any screen's Learning Drawer. Reading the page is open to
everyone; uploading and assigning is an operator tool during development. The library itself is
at `/videos`.

## Advanced

For people running servers or contributing code — none of this is needed for a normal install:

- **Scripted / shareable deploys** — [`deploy.sh`](deploy.sh) (Linux · macOS) /
  [`deploy.ps1`](deploy.ps1) (Windows, PowerShell 7): headless one-command node deploy, with
  flags for custom ports, second instances on one machine, and joining as a mirror in one step.
  `./deploy.sh --help` lists everything.
- **Joining across machines** — the operator runbook for a UI-driven join over your network:
  [docs/operator/multibox-ui-run.md](docs/operator/multibox-ui-run.md). One `.env` value
  (`FEDERATION_SELF_URL`) must be set before bring-up so peers can reach you back.
- **The survival mesh** — redundant secure transports between instances (private tailnet, Tor,
  Yggdrasil): [bootstrap/README.md](bootstrap/README.md).
- **Developing the interface** — a normal install serves a built bundle and never runs the
  Vite dev server. Developers set `COMPOSE_PROFILES=dev` (plus `APP_ENV=local`,
  `APP_DEBUG=true`) in `.env` to run the hot-reload dev server on port 5173; on a remote dev
  box also set `VITE_DEV_ORIGIN=http://<box-address>:5173`. Re-run the start script after
  changing them.
- **Technical and contributor documentation.** Start at [docs/README.md](docs/README.md). It lists
  the current documents and the dated archive. The ETL pipeline reference is at
  [scripts/etl/README.md](scripts/etl/README.md).

## License

Open source — see [LICENSE](LICENSE). Constitutional intellectual property is always public
domain per Article III §5 of A Fair Constitution.
