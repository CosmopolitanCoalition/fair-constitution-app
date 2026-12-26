# Notes for people who run a host

These notes were part of the start page until 2026-12-26. The [install guide](../INSTALL.md) is the first document to read.

## Running it on the internet

The steps above give you a world on **your own computer** - perfect for trying it out, and for
a home node others on your network can reach. To reach a node from the **public internet**:

- **Through a tunnel.** Sign in as the operator and open `/node/reach`. The page gives the steps
  for a Cloudflare Tunnel. No open port on your router is needed.
- **With your own domain and certificates.** Use the operator runbooks in
  [docs/operator/](README.md): certificates, the DNS broker, chat and calls.

It is the same app and the same one command on a rented cloud machine. The older step-by-step
cloud guide is kept as history at
[docs/archive/2026-07/FRESH-NODE-START-CLOUD.md](../archive/2026-07/FRESH-NODE-START-CLOUD.md).
It is not maintained.

## Map data

The world is built from real datasets: **geoBoundaries** (jurisdiction boundaries) and
**WorldPop** (population). Download them by following
[../DATA_ACQUISITION.md](../DATA_ACQUISITION.md).

**Where the files go.** The start command asks no question about map data. The **Map data** page in the app gets
them. To use a folder that you already have, set `CGA_ARCHIVE_PATH` before you run the start command.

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

For people running servers or contributing code - none of this is needed for a normal install:

- **Scripted / shareable deploys** - [`deploy.sh`](../../deploy.sh) (Linux · macOS) /
  [`deploy.ps1`](../../deploy.ps1) (Windows, PowerShell 7): headless one-command node deploy, with
  flags for custom ports, second instances on one machine, and joining as a mirror in one step.
  `./deploy.sh --help` lists everything.
- **Joining across machines** - the operator runbook for a UI-driven join over your network:
  [multibox-ui-run.md](multibox-ui-run.md). One `.env` value
  (`FEDERATION_SELF_URL`) must be set before bring-up so peers can reach you back.
- **The survival mesh** - redundant secure transports between instances (private tailnet, Tor,
  Yggdrasil): [bootstrap/README.md](../../bootstrap/README.md).
- **Developing the interface** - a normal install serves a built bundle and never runs the
  Vite dev server. Developers set `COMPOSE_PROFILES=dev` (plus `APP_ENV=local`,
  `APP_DEBUG=true`) in `.env` to run the hot-reload dev server on port 5173; on a remote dev
  box also set `VITE_DEV_ORIGIN=http://<box-address>:5173`. Re-run the start script after
  changing them.
- **Technical and contributor documentation.** Start at [docs/README.md](../README.md). It lists
  the current documents and the dated archive. The ETL pipeline reference is at
  [scripts/etl/README.md](../../scripts/etl/README.md).
