# Licences

A licence is the text that says what you may do with a work that somebody else made. This page lists the licence of Statecraft, and the licence of the programs, voices, maps and pictures that Statecraft uses or downloads.

**This list is not legal advice.** It was made on 2026-12-26 from the lock files of this repository and the public licence pages that are linked below. On 2026-12-27 the linked pages were read again and compared with this list. Five could not be confirmed on that day: TMDB, the Cover Art Archive, WorldPop, HAProxy and the licence file of leaflet-draw. Those rows hold what we read earlier, or say "Not verified". Licences can change. Read the linked page before you depend on it.

Statecraft is an early version. No outside party has audited its security. Do not use it for real elections or real decisions.

Contents:

1. [Short answer](#1-short-answer)
2. [This software](#2-this-software)
3. [PHP packages](#3-php-packages)
4. [JavaScript packages](#4-javascript-packages)
5. [Python packages](#5-python-packages)
6. [Containers and programs](#6-containers-and-programs)
7. [Voice and AI models](#7-voice-and-ai-models)
8. [Maps, fonts, icons, films and other content](#8-maps-fonts-icons-films-and-other-content)
9. [Indirect packages, and licences that ask something special](#9-indirect-packages-and-licences-that-ask-something-special)

## 1. Short answer

- The code of Statecraft has the Apache License 2.0. You may use it, change it, pass it on and sell it. You must keep the licence text and the notices, and say which files you changed.
- Most packages have short licences (MIT, BSD, ISC, Apache 2.0). They ask you to keep their copyright text.
- Some programs that run beside Statecraft have the GPL or the AGPL. These matter most when you pass on a copy of the program, or change it. See [section 9](#9-indirect-packages-and-licences-that-ask-something-special).
- Redis 7.4 is not under an open-source licence. Use on your own computer is allowed. Its terms do not let you offer Redis itself to others as a service.
- **Every voice may be given away free of charge.** The standard voice is in the public domain. A few other voices may not be used for business. See [section 7](#7-voice-and-ai-models).
- The map data is free to use with credit. A part of it has a "share alike" rule. See [section 8](#8-maps-fonts-icons-films-and-other-content).

Words used on this page:

| Word | Meaning |
|---|---|
| Copyleft | A rule: when you pass on the program, you also give the source code, under the same licence. |
| GPL | A copyleft licence. It applies when you pass on a copy. |
| LGPL | A softer GPL. Other programs may use the part without taking its licence. |
| AGPL | The GPL with one more rule: when you change the program and people use it over a network, you offer them your changed source code. |
| MPL | A copyleft licence for single files. A changed file stays open. The rest of your program is free. |
| CC BY | A licence for content. You may use the work when you name the maker. |
| SA (share alike) | When you change the work and pass it on, use the same licence. |
| NC (non-commercial) | You may not use the work for business. |
| CC0, public domain | No conditions. |
| Not verified | We could not read the licence at its source. Do not depend on that row. |

## 2. This software

| What | Licence | Where |
|---|---|---|
| The code of Statecraft | Apache License 2.0 | [LICENSE](../LICENSE) |

What the Apache License 2.0 asks of a person who passes the software on:

- Give a copy of the licence.
- Mark the files you changed.
- Keep the copyright, patent and credit notices.

The licence gives no warranty. It gives no right to use the name or the logo as your own brand. [The name](MISSION_AND_NAME.md#the-code-is-free-the-name-has-a-condition) says who may use them.

Two details of the repository are open:

- `composer.json` names the same licence.
- The model line for the copyright owner at the end of `LICENSE` is not filled in, and there is no `NOTICE` file for the whole repository. The voice assistant has its own list, [voice-assistant/NOTICE.md](../voice-assistant/NOTICE.md).

### The public domain rule inside the software

Statecraft contains a rule about organizations. It comes from Article III, section 5 of the constitution template: the intellectual property of a Common Good Corporation is always in the public domain. Intellectual property means works of the mind, for example software, designs, texts and inventions. Buildings and money are not part of it. A Common Good Corporation is a type of organization inside the software that belongs to the public.

The code does this:

- Such an organization has a register of its works. The register accepts one status only: `public_domain`.
- The code refuses a change that takes the public domain status away while the organization is a Common Good Corporation.
- The software lets a legislature sell such an organization to a private buyer. The works that are already in the register stay in the public domain. New works of the private organization do not follow the rule.
- Another organization can choose the same rule for itself. After that choice, the code refuses to undo it.

This rule is about organizations in a community that runs the software. It does not change the licence of the code. This repository has no file that puts the code itself in the public domain. The Apache License 2.0 applies to the code.

## 3. PHP packages

PHP is the language of the server part. These are the direct packages of `composer.json`. The version and the licence come from `composer.lock`.

| Package | Version | Licence | Used for |
|---|---|---|---|
| [laravel/framework](https://github.com/laravel/framework) | 12.52.0 | MIT | The base of the server |
| [inertiajs/inertia-laravel](https://github.com/inertiajs/inertia-laravel) | 2.0.20 | MIT | Connects the server to the pages |
| [laravel/horizon](https://github.com/laravel/horizon) | 5.45.0 | MIT | Background work |
| [laravel/tinker](https://github.com/laravel/tinker) | 2.11.1 | MIT | A command line for developers |
| [minishlink/web-push](https://github.com/web-push-libs/web-push-php) | 10.1.0 | MIT | Notifications in the browser |
| [sqids/sqids](https://github.com/sqids/sqids-php) | 0.5.0 | MIT | Short codes |

Only for development. A release image does not contain them:

| Package | Version | Licence |
|---|---|---|
| [fakerphp/faker](https://github.com/FakerPHP/Faker) | 1.24.1 | MIT |
| [laravel/pail](https://github.com/laravel/pail) | 1.2.6 | MIT |
| [laravel/pint](https://github.com/laravel/pint) | 1.27.1 | MIT |
| [laravel/sail](https://github.com/laravel/sail) | 1.53.0 | MIT |
| [mockery/mockery](https://github.com/mockery/mockery) | 1.6.12 | BSD 3-Clause |
| [nunomaduro/collision](https://github.com/nunomaduro/collision) | 8.9.1 | MIT |
| [phpunit/phpunit](https://github.com/sebastianbergmann/phpunit) | 11.5.55 | BSD 3-Clause |

## 4. JavaScript packages

JavaScript is the language of the pages in the browser. These are the direct packages of `package.json`. The version and the licence come from `package-lock.json`.

| Package | Version | Licence | Used for |
|---|---|---|---|
| [vue](https://github.com/vuejs/core) | 3.5.28 | MIT | The pages |
| [@inertiajs/vue3](https://github.com/inertiajs/inertia) | 2.3.15 | MIT | Connects the pages to the server |
| [vue-i18n](https://github.com/intlify/vue-i18n) | 11.4.5 | MIT | The languages |
| [@vitejs/plugin-vue](https://github.com/vitejs/vite-plugin-vue) | 6.0.4 | MIT | Building the pages |
| [leaflet](https://github.com/Leaflet/Leaflet) | 1.9.4 | BSD 2-Clause | Maps |
| [leaflet-draw](https://github.com/Leaflet/Leaflet.draw) | 1.0.4 | MIT | Drawing on maps |
| [@vue-leaflet/vue-leaflet](https://github.com/vue-leaflet/vue-leaflet) | 0.10.1 | MIT | Maps |
| [protomaps-leaflet](https://github.com/protomaps/protomaps-leaflet) | 5.1.0 | BSD 3-Clause | The map background |
| [livekit-client](https://github.com/livekit/client-sdk-js) | 2.26.1 | Apache 2.0 | Voice and video calls |
| [hls.js](https://github.com/video-dev/hls.js) | 1.7.5 | Apache 2.0 | Live video |
| [lucide-vue-next](https://github.com/lucide-icons/lucide) | 1.0.0 | ISC | Icons |
| [@noble/ed25519](https://github.com/paulmillr/noble-ed25519) | 3.1.0 | MIT | Digital signatures |
| [@noble/hashes](https://github.com/paulmillr/noble-hashes) | 2.2.0 | MIT | Check numbers of data |

Only for development and for building:

| Package | Version | Licence |
|---|---|---|
| [vite](https://github.com/vitejs/vite) | 7.3.1 | MIT |
| [laravel-vite-plugin](https://github.com/laravel/vite-plugin) | 2.1.0 | MIT |
| [tailwindcss](https://github.com/tailwindlabs/tailwindcss) | 4.2.0 | MIT |
| [@tailwindcss/vite](https://github.com/tailwindlabs/tailwindcss) | 4.2.0 | MIT |
| [axios](https://github.com/axios/axios) | 1.13.5 | MIT |
| [concurrently](https://github.com/open-cli-tools/concurrently) | 9.2.1 | MIT |
| [@playwright/test](https://github.com/microsoft/playwright) | 1.58.2 | Apache 2.0 |
| [axe-core](https://github.com/dequelabs/axe-core) | 4.11.1 | MPL 2.0 |
| [@axe-core/playwright](https://github.com/dequelabs/axe-core-npm) | 4.11.1 | MPL 2.0 |

## 5. Python packages

Python does the map calculations and the voice work. The repository has two requirements files, both in `voice-assistant/`. The other packages are named in the container recipes. The licence comes from the package page at [pypi.org](https://pypi.org).

| Package | Version | Licence | Named in |
|---|---|---|---|
| [pymicro-wakeword](https://pypi.org/project/pymicro-wakeword/) | 2.5.0 (satellite), 2.x (room) | Apache 2.0 | `voice-assistant/requirements*.txt` |
| [pymicro-features](https://pypi.org/project/pymicro-features/) | 2.0.2 | Apache 2.0 | `voice-assistant/requirements-satellite.txt` |
| [ijson](https://pypi.org/project/ijson/) | 3.3.0 | BSD | `docker/etl/Dockerfile` |
| [rasterio](https://pypi.org/project/rasterio/) | 1.4.4 | BSD | `docker/etl/Dockerfile` |
| [shapely](https://pypi.org/project/shapely/) | 2.0.4 | BSD 3-Clause | `docker/etl/Dockerfile` |
| [numpy](https://pypi.org/project/numpy/) | 1.26.4 | BSD | `docker/etl/Dockerfile` |
| [scipy](https://pypi.org/project/scipy/) | 1.13.0 | BSD | `docker/etl/Dockerfile` |
| [pandas](https://pypi.org/project/pandas/) | 2.2.2 | BSD 3-Clause | `docker/etl/Dockerfile` |
| [psycopg2-binary](https://pypi.org/project/psycopg2-binary/) | 2.9.9 | LGPL with exceptions | `docker/etl/Dockerfile` |
| [patroni](https://pypi.org/project/patroni/) | newest | MIT | `docker/patroni/Dockerfile` (optional) |
| [torch](https://pypi.org/project/torch/) (PyTorch) | newest | BSD 3-Clause, with parts under Apache 2.0, MIT and others | `docker/meeting-voices/Dockerfile` (optional) |
| [resemblyzer](https://pypi.org/project/Resemblyzer/) | 0.1.4 | Apache 2.0 | `docker/meeting-voices/Dockerfile` (optional) |
| [setuptools](https://pypi.org/project/setuptools/) | below 81 | MIT | `docker/meeting-voices/Dockerfile` (optional) |

Tools for developers also use [python-docx](https://pypi.org/project/python-docx/) (MIT), [openpyxl](https://pypi.org/project/openpyxl/) (MIT), [PyYAML](https://pypi.org/project/PyYAML/) (MIT), [transformers](https://pypi.org/project/transformers/) (Apache 2.0), [sherpa-onnx](https://pypi.org/project/sherpa-onnx/) (Apache 2.0) and [soundfile](https://pypi.org/project/soundfile/) (BSD 3-Clause). A normal install does not need them.

## 6. Containers and programs

A container is a closed box with a program and the files it needs. The start script downloads containers from public servers. Each container also holds a small Linux system (Debian or Alpine) with many programs, each with its own licence. This page does not list all of them. In a Debian container, the texts are in the folder `/usr/share/doc`.

### Containers of a normal start

| Program | Licence | Note |
|---|---|---|
| [PostgreSQL 17](https://github.com/postgres/postgres/blob/HEAD/COPYRIGHT) | PostgreSQL License | The database. A short licence like MIT. |
| [PostGIS 3.5](https://github.com/postgis/postgis/blob/HEAD/COPYING) | GPL 2 or later | Maps in the database |
| Container recipes [postgis/docker-postgis](https://github.com/postgis/docker-postgis/blob/HEAD/LICENSE) and [ImreSamu/docker-postgis](https://github.com/ImreSamu/docker-postgis/blob/HEAD/LICENSE) | MIT | The second one is for ARM computers and for the light install |
| [Redis 7.4](https://github.com/redis/redis/blob/7.4/LICENSE.txt) | RSALv2 or SSPLv1 (you choose) | Not an open-source licence. See section 9. |
| [nginx 1.27](https://github.com/nginx/nginx/blob/HEAD/LICENSE) | BSD 2-Clause | The web server |
| [PHP 8.4](https://github.com/php/php-src/blob/PHP-8.4/LICENSE) | PHP License 3.01 | Runs the server part |
| [phpredis](https://github.com/phpredis/phpredis/blob/HEAD/LICENSE) | PHP License 3.01 | Connects PHP to Redis |
| [Composer](https://github.com/composer/composer/blob/HEAD/LICENSE) | MIT | Installs the PHP packages |
| [Node.js 22](https://github.com/nodejs/node/blob/HEAD/LICENSE) | MIT, with parts under other licences | Builds the pages |
| [npm](https://github.com/npm/cli/blob/HEAD/LICENSE) | Artistic License 2.0 | Installs the JavaScript packages |
| [Python 3.12](https://github.com/python/cpython/blob/HEAD/LICENSE) | PSF License | Map calculations |
| [lego](https://github.com/go-acme/lego/blob/HEAD/LICENSE) | MIT | Fetches certificates for https |
| [FFmpeg](https://github.com/FFmpeg/FFmpeg/blob/HEAD/LICENSE.md) | GPL 2 or later for the Debian copy used here, as [Debian says](https://metadata.ftp-master.debian.org/changelogs/main/f/ffmpeg/stable_copyright). An extra version of two of its libraries is GPL 3 or later. | Video and sound. Most of the source code by itself is LGPL 2.1 or later. |
| [Git](https://github.com/git/git/blob/HEAD/COPYING) | GPL 2 | Fetches the code |
| [curl](https://github.com/curl/curl/blob/HEAD/COPYING) | curl licence (like MIT) | Fetches files |
| [rsync](https://github.com/RsyncProject/rsync/blob/HEAD/COPYING) | GPL 3 or later | Copies files |
| [OpenSSH client](https://github.com/openssh/openssh-portable/blob/HEAD/LICENCE) | BSD and similar | Safe connections |
| [PyGObject](https://metadata.ftp-master.debian.org/changelogs/main/p/pygobject/stable_copyright) and [Pango](https://metadata.ftp-master.debian.org/changelogs/main/p/pango1.0/stable_copyright) | LGPL 2.1 or later; LGPL 2 or later | Text in pictures |

### Optional containers

These parts are off until the owner of a box turns them on. Some of them also need an account or a device.

| Program | Licence | Used for |
|---|---|---|
| [Matrix Synapse](https://github.com/element-hq/synapse/blob/HEAD/LICENSE-AGPL-3.0) | AGPL 3 | Chat rooms |
| [Matrix Authentication Service](https://github.com/element-hq/matrix-authentication-service/blob/HEAD/LICENSE) | AGPL 3 | Sign-in for chat |
| mautrix bridges: [WhatsApp](https://github.com/mautrix/whatsapp/blob/HEAD/LICENSE), [Signal](https://github.com/mautrix/signal/blob/HEAD/LICENSE), [Telegram](https://github.com/mautrix/telegram/blob/HEAD/LICENSE), [Discord](https://github.com/mautrix/discord/blob/HEAD/LICENSE) | AGPL 3 | Connect chat to outside services |
| [LiveKit server](https://github.com/livekit/livekit/blob/HEAD/LICENSE), [SIP](https://github.com/livekit/sip/blob/HEAD/LICENSE.txt), [ingress](https://github.com/livekit/ingress/blob/HEAD/LICENSE) | Apache 2.0 | Calls, telephone, incoming video |
| [MediaMTX](https://github.com/bluenviron/mediamtx/blob/HEAD/LICENSE) | MIT. The container used here also holds FFmpeg. | Live broadcast |
| [cloudflared](https://github.com/cloudflare/cloudflared/blob/HEAD/LICENSE) | Apache 2.0 | A public address through Cloudflare |
| [WireGuard tools](https://github.com/WireGuard/wireguard-tools/blob/HEAD/COPYING) | GPL 2 | A private tunnel |
| [linuxserver/wireguard container](https://github.com/linuxserver/docker-wireguard/blob/HEAD/LICENSE) | GPL 3 | A private tunnel |
| [HAProxy 2.9](https://github.com/haproxy/haproxy/blob/v2.9.0/LICENSE) | GPL 2, with LGPL for the header files | Passes connections on |
| [Headscale](https://github.com/juanfont/headscale/blob/HEAD/LICENSE) | BSD 3-Clause | A private network |
| [Tailscale client](https://github.com/tailscale/tailscale/blob/HEAD/LICENSE) | BSD 3-Clause | A private network |
| [Caddy 2](https://github.com/caddyserver/caddy/blob/HEAD/LICENSE) | Apache 2.0 | A public web server with https |
| [etcd](https://github.com/etcd-io/etcd/blob/HEAD/LICENSE) | Apache 2.0 | Several databases as one |
| [Postfix](https://github.com/vdukhovni/postfix/blob/HEAD/postfix/LICENSE) | Eclipse Public License 2.0 or IBM Public License 1.0 (you choose) | Mail |
| [Cyrus SASL](https://github.com/cyrusimap/cyrus-sasl/blob/HEAD/COPYING) | BSD with a credit rule | Mail sign-in |
| [Samba](https://github.com/samba-team/samba/blob/HEAD/COPYING) | GPL 3 | Shared folders |
| [tini](https://github.com/krallin/tini/blob/HEAD/LICENSE) | MIT | Starts a container |
| [DocuSeal](https://github.com/docusealco/docuseal/blob/HEAD/LICENSE) | AGPL 3 with an [extra term](https://github.com/docusealco/docuseal/blob/HEAD/LICENSE_ADDITIONAL_TERMS): keep the DocuSeal name visible in its pages | Signing documents |
| [wyoming-faster-whisper](https://github.com/rhasspy/wyoming-faster-whisper/blob/HEAD/LICENSE.md) | MIT | Speech to text |
| [wyoming-piper](https://github.com/rhasspy/wyoming-piper/blob/HEAD/LICENSE.md) | MIT. It uses [piper-tts](https://pypi.org/project/piper-tts/), which is GPL 3 or later. | Text to speech |

Cyrus SASL asks for this sentence in every copy: "This product includes software developed by Computing Services at Carnegie Mellon University (http://www.cmu.edu/computing/)."

The files in [bootstrap/](../bootstrap/README.md) can also help you to install [Tor](https://gitlab.torproject.org/tpo/core/tor/-/raw/main/LICENSE) (BSD 3-Clause) or [Yggdrasil](https://github.com/yggdrasil-network/yggdrasil-go/blob/HEAD/LICENSE) (LGPL 3 with an exception). You install these yourself.

### Programs of the USB installer

The USB stick installs [Debian](https://www.debian.org/legal/licenses/), a free Linux system. The list is in `scripts/install/usb/packages.list`. The stick carries these programs as files. **A person who gives the stick to somebody else passes these programs on.**

| Programs | Licence |
|---|---|
| Docker ([moby](https://github.com/moby/moby/blob/HEAD/LICENSE), [compose](https://github.com/docker/compose/blob/HEAD/LICENSE), [buildx](https://github.com/docker/buildx/blob/HEAD/LICENSE)) | Apache 2.0 |
| [git](https://github.com/git/git/blob/HEAD/COPYING) | GPL 2 |
| [curl](https://github.com/curl/curl/blob/HEAD/COPYING) | curl licence |
| [openssl](https://github.com/openssl/openssl/blob/HEAD/LICENSE.txt) | Apache 2.0 |
| [ca-certificates](https://metadata.ftp-master.debian.org/changelogs/main/c/ca-certificates/stable_copyright) | MPL 2.0 and GPL 2 or later |
| [python3](https://github.com/python/cpython/blob/HEAD/LICENSE) | PSF License |
| [zstd](https://github.com/facebook/zstd/blob/HEAD/LICENSE) | BSD |
| [sudo](https://github.com/sudo-project/sudo/blob/HEAD/LICENSE.md) | ISC style |
| [earlyoom](https://github.com/rfjakob/earlyoom/blob/HEAD/LICENSE) | MIT |
| [cage](https://github.com/cage-kiosk/cage/blob/HEAD/LICENSE) | MIT |
| [chromium](https://metadata.ftp-master.debian.org/changelogs/main/c/chromium/stable_copyright) | BSD 3-Clause, with many parts under other licences |
| [xdg-desktop-portal](https://metadata.ftp-master.debian.org/changelogs/main/x/xdg-desktop-portal/stable_copyright) | LGPL 2.1 or later, and others |
| [xdg-desktop-portal-wlr](https://github.com/emersion/xdg-desktop-portal-wlr/blob/HEAD/LICENSE) | MIT |
| [pipewire, libspa-0.2-bluetooth](https://github.com/PipeWire/pipewire/blob/HEAD/LICENSE) | MIT, with small parts under LGPL and GPL 2 |
| [wireplumber](https://metadata.ftp-master.debian.org/changelogs/main/w/wireplumber/stable_copyright) | MIT |
| [udisks2](https://github.com/storaged-project/udisks/blob/HEAD/COPYING) | GPL 2 or later; its library LGPL 2 or later |
| [bluez](https://github.com/bluez/bluez/blob/HEAD/COPYING) | GPL 2 |
| [polkitd](https://github.com/polkit-org/polkit/blob/HEAD/COPYING) | LGPL 2 |
| [rfkill](https://metadata.ftp-master.debian.org/changelogs/main/u/util-linux/stable_copyright) (part of util-linux) | ISC for the main file of this program. Other parts of util-linux have the GPL, the LGPL and others. |
| [ntfs-3g](https://github.com/tuxera/ntfs-3g/blob/HEAD/COPYING) | GPL 2 |
| [iptables](https://git.netfilter.org/iptables/plain/COPYING) | GPL 2 |
| [dbus-user-session](https://metadata.ftp-master.debian.org/changelogs/main/d/dbus/stable_copyright) | GPL 2 or later, or AFL 2.1 |
| [libpam-systemd](https://github.com/systemd/systemd/blob/main/LICENSES/README.md) | LGPL 2.1 or later |
| [libgl1-mesa-dri](https://docs.mesa3d.org/license.html) | MIT for most parts |
| Fonts | See section 8 |

The live version of the stick and the Raspberry Pi image contain more programs of Debian or Raspberry Pi OS. Their licences are not listed here.

## 7. Voice and AI models

A model is a file that a computer learned from examples. The licence of a model can differ from the licence of the program that runs it. The voice parts are optional. The box downloads the models when the voice parts start for the first time.

### Speech to text and wake word

| Model | Licence | Note |
|---|---|---|
| Whisper `small-int8`, the standard model for speech to text ([file](https://huggingface.co/rhasspy/faster-whisper-small-int8), [original](https://github.com/openai/whisper/blob/HEAD/LICENSE)) | MIT | |
| [`sherpa-onnx-streaming-zipformer-en-kroko-2025-08-06`](https://huggingface.co/csukuangfj/sherpa-onnx-streaming-zipformer-en-kroko-2025-08-06), the words you see while you speak | CC BY-SA, as the page of the [maker, Banafo](https://huggingface.co/Banafo/Kroko-ASR), says for its community models | Not fully verified: the licence field of that page says "other". Name the maker. |
| [whisper.cpp](https://github.com/ggml-org/whisper.cpp/blob/HEAD/LICENSE), for recordings | MIT | The owner installs the program and a model |
| Wake word "Hey Jarvis" by Kevin Ahrendt, a file in this repository | Apache 2.0, as [voice-assistant/NOTICE.md](../voice-assistant/NOTICE.md) says. The project it comes from is [Apache 2.0](https://github.com/OHF-Voice/linux-voice-assistant/blob/HEAD/LICENSE.md). | |
| Speaker model of [Resemblyzer](https://github.com/resemble-ai/Resemblyzer/blob/HEAD/LICENSE), names of speakers in a transcript | Apache 2.0 | Optional |

The repository also has a tool that trains a wake word. It downloads public data sets. One of them, [microwakeword](https://huggingface.co/datasets/kahrendt/microwakeword), is CC BY-NC 4.0, which forbids business use. The licence of the set of room echoes is not known. No model from this tool is in the repository. The [guide of the tool](../voice-assistant/tools/train_wake_word/README.md) lists all sets.

### Voices that speak

The voices are [Piper voices](https://huggingface.co/rhasspy/piper-voices). That collection as a whole says MIT. But each voice was made from recordings, and each voice has a card (`MODEL_CARD`) that names the licence of those recordings. The tables show what the cards say. Whether the rule for the recordings also binds a person who uses the voice is a legal question. This page does not answer it.

**The rule.** Statecraft is given away. So it uses a voice only when the terms of the voice let anybody pass on copies free of charge. The list is one file, [scripts/install/voice_licences.tsv](../scripts/install/voice_licences.tsv). The program that makes the install image reads it, and refuses a voice that is not on the list. The install image holds one voice, `en_US-ljspeech-high`. A box downloads another voice only when a person chooses it.

| Language | Voice | Licence of the recordings | Business use |
|---|---|---|---|
| English | `en_US-ljspeech-high` | [Public domain](https://keithito.com/LJ-Speech-Dataset/) | Yes |
| English | `en_US-ljspeech-medium` | [Public domain](https://keithito.com/LJ-Speech-Dataset/) | Yes |
| English | `en_GB-cori-high` | [Public domain](https://librivox.org) | Yes |
| English | `en_US-ryan-high` | [CC BY-NC-SA 4.0](https://huggingface.co/rhasspy/piper-voices/blob/main/en/en_US/ryan/high/MODEL_CARD) | No |
| English | `en_US-ryan-medium` | [CC BY-NC-SA 4.0](https://huggingface.co/rhasspy/piper-voices/blob/main/en/en_US/ryan/medium/MODEL_CARD) | No |
| English | `en_GB-northern_english_male-medium` | [CC BY-SA 4.0](https://www.openslr.org/83/) | Yes |
| English | `en_GB-jenny_dioco-medium` | [Own licence: name the voice "Jenny", no other condition](https://github.com/dioco-group/jenny-tts-dataset) | Yes |
| Arabic | `ar_JO-clartts-medium` | [CC BY 4.0](https://www.clartts.com/) | Yes |
| Catalan | `ca_ES-upc_ona-medium` | [CC BY-SA 3.0 ES](https://collectivat.cat/asr#upc-festcat-tts-corpora) | Yes |
| Czech | `cs_CZ-jirka-medium` | [CC0](https://github.com/OHF-Voice/voice-datasets) | Yes |
| Welsh | `cy_GB-bu_tts-medium` | [CC BY](https://huggingface.co/datasets/techiaith/bu-tts-cy-en) | Yes |
| German | `de_DE-thorsten-medium` | [CC0](https://github.com/thorstenMueller/Thorsten-Voice) | Yes |
| Greek | `el_GR-rapunzelina-medium` | [CC0](https://www.kaggle.com/datasets/bryanpark/greek-single-speaker-speech-dataset) | Yes |
| Spanish | `es_ES-davefx-medium` | [CC0](https://github.com/OHF-Voice/voice-datasets) | Yes |
| Persian | `fa_IR-amir-medium` | [CC0](https://datacula.com/tts-databases) | Yes |
| Finnish | `fi_FI-harri-medium` | [CC0](https://www.kaggle.com/bryanpark/finnish-single-speaker-speech-dataset) | Yes |
| French | `fr_FR-siwis-medium` | [CC BY 4.0](https://datashare.is.ed.ac.uk/handle/10283/2353) | Yes |
| Hungarian | `hu_HU-anna-medium` | [CC0](https://github.com/OHF-Voice/voice-datasets) | Yes |
| Icelandic | `is_IS-bui-medium` | [CC BY 4.0](http://hdl.handle.net/20.500.12537/104) | Yes |
| Italian | `it_IT-paola-medium` | [CC0](https://github.com/OHF-Voice/voice-datasets) | Yes |
| Kazakh | `kk_KZ-issai-high` | [CC BY 4.0](https://github.com/IS2AI/Kazakh_TTS) | Yes |
| Nepali | `ne_NP-google-medium` | [CC BY-SA 4.0](http://www.openslr.org/43/) | Yes |
| Dutch | `nl_BE-nathalie-medium` | [CC0](https://github.com/OHF-Voice/voice-datasets) | Yes |
| Norwegian | `no_NO-talesyntese-medium` | [CC0](https://www.nb.no/sprakbanken/en/resource-catalogue/oai-nb-no-sbr-15/) | Yes |
| Polish | `pl_PL-darkman-medium` | [CC0](https://github.com/OHF-Voice/voice-datasets) | Yes |
| Portuguese | `pt_BR-faber-medium` | [CC0](https://github.com/OHF-Voice/voice-datasets) | Yes |
| Romanian | `ro_RO-mihai-medium` | [CC0](https://github.com/OHF-Voice/voice-datasets) | Yes |
| Russian | `ru_RU-denis-medium` | [CC0](https://github.com/OHF-Voice/voice-datasets) | Yes |
| Slovak | `sk_SK-lili-medium` | [CC0](https://github.com/OHF-Voice/voice-datasets) | Yes |
| Slovenian | `sl_SI-artur-medium` | [CC BY 4.0](https://huggingface.co/datasets/ppisljar/artur_studio_tts/) | Yes |
| Serbian | `sr_RS-serbski_institut-medium` | [CC BY-NC-SA 4.0](https://github.com/marytts/serbski-institut-dsb-data) | No |
| Swedish | `sv_SE-nst-medium` | [CC0](https://www.nb.no/sprakbanken/en/resource-catalogue/oai-nb-no-sbr-17/) | Yes |
| Swahili | `sw_CD-lanfrica-medium` | [Free for non-profit, educational and public benefit use](https://lanfrica.com/record/kiswahili-tts-dataset) | No |
| Turkish | `tr_TR-dfki-medium` | [CC BY-NC-SA 4.0](https://github.com/marytts/dfki-ot-data/) | No |
| Ukrainian | `uk_UA-ukrainian_tts-medium` | [CC0](https://github.com/OHF-Voice/voice-datasets) | Yes |
| Vietnamese | `vi_VN-vais1000-medium` | [CC BY 4.0](https://ieee-dataport.org/documents/vais-1000-vietnamese-speech-synthesis-corpus) | Yes |
| Chinese | `zh_CN-chaowen-medium` | [CC0](https://github.com/OHF-Voice/voice-datasets) | Yes |

- The standard voice is `en_US-ljspeech-medium`. The installer chooses `en_US-ljspeech-high` when the box has enough memory.
- The licence of `jenny_dioco` asks you to call the voice "Jenny", and "Jenny (Dioco)" where that is practical.
- Many voices were built on top of an older voice. These were built on a voice from the [Hi-Fi TTS recordings](https://www.openslr.org/109/), which are CC BY 4.0, so name the maker: English `jenny_dioco`, Catalan `upc_ona`, Czech `jirka`, Welsh `bu_tts`, Greek `rapunzelina`, French `siwis`, Hungarian `anna`, Italian `paola`, Nepali `google`, Dutch `nathalie`, Portuguese `faber`, Slovak `lili`, Vietnamese `vais1000`, Chinese `chaowen`. The others with an older voice were built on `rdh`, which is CC0.
- The Serbian voice needs care. The page of [its recordings](https://github.com/marytts/serbski-institut-dsb-data) says that they are Lower Sorbian, which is a different language.

**Voices that Statecraft does not use any more (2026-12-27)**

| Voice | Why |
|---|---|
| `en_US-lessac` | The [licence of the recordings](https://www.cstr.ed.ac.uk/projects/blizzard/2013/lessac_blizzard2013/license.html) allows research only, and forbids passing them on. |
| Danish `talesyntese`, Welsh `gwryw_gogleddol`, Chinese `huayan` | Built on the `lessac` voice. The Chinese card also says "Unknown". |
| `en_GB-alan` | The [licence file](https://github.com/MycroftAI/mimic3-voices/blob/master/voices/en_UK/apope_low/LICENSE) says "All Rights Reserved". |
| Georgian `natia` | The [licence](https://github.com/RHVoice/RHVoice/blob/master/licenses/voices/natia/license-eng.txt) forbids organizations to put it in their products. |
| Arabic `kareem`, Italian `riccardo` | We could not read a licence at the source. |

Arabic, Welsh, Italian and Chinese have a new voice. **Danish and Georgian have no voice now**: the words stay on the screen, and the browser reads them aloud when it has a voice for the language.

### Models of the assistant

This repository contains no language model for the assistant. The owner of a box connects a service or a local program. The terms of that service or model then apply.

### Models that made the translations

Machines wrote the first version of the translations. [i18n/METHODS.md](i18n/METHODS.md) describes how. The run of September 2026 used Gemma 4 31B ([Apache 2.0](https://huggingface.co/google/gemma-4-31B-it)). The run of December 2026 used Claude, a paid service, for part of the languages. The tools can also use [NLLB-200](https://huggingface.co/facebook/nllb-200-distilled-600M), which is CC BY-NC 4.0 (no business use). A box does not download these models. [i18n/TRANSLATION_STATUS.md](i18n/TRANSLATION_STATUS.md) shows the state of each language.

## 8. Maps, fonts, icons, films and other content

### Map data

| Data | Licence | Credit it asks for |
|---|---|---|
| Borders of places: [geoBoundaries](https://www.geoboundaries.org/), release type gbOpen | [CC BY 4.0](https://github.com/wmgeolab/geoBoundaries/blob/main/LICENSE) for the project. Each border file has its own licence. | The name "geoBoundaries" and a link to www.geoboundaries.org on the page that uses the data |
| Number of people: [WorldPop](https://www.worldpop.org/faq/), 100 m grid | CC BY 4.0 | Name www.worldpop.org as the source. Each data set also has a recommended citation. |
| Map background: [OpenStreetMap](https://www.openstreetmap.org/copyright) | Open Database License (ODbL) | "© OpenStreetMap" with a link to https://www.openstreetmap.org/copyright |
| The file of the background: [Protomaps](https://docs.protomaps.com/basemaps/downloads) | A work made from ODbL data. OpenStreetMap credit required. | "© OpenStreetMap". The software also names Protomaps. |
| The look of the background: [Protomaps styles](https://github.com/protomaps/basemaps/blob/HEAD/LICENSE.md) | CC0 for the design, BSD 3-Clause for the code | Keep the licence text with the code |

A credit line that covers all of them:

> Borders © [geoBoundaries](https://www.geoboundaries.org/) and the sources it names, CC BY 4.0. Population © [WorldPop](https://www.worldpop.org/), CC BY 4.0. Map background © [Protomaps](https://protomaps.com) © [OpenStreetMap](https://www.openstreetmap.org/copyright) contributors, ODbL.

The Statecraft maps that a person can move show the credit in a corner of the map. Two things are not complete yet: the credit names OpenStreetMap without a link and without the name of its licence, and the small map of the setup pages shows no credit. The owner can choose another map service in the settings. That service then has its own rules, and the settings page has a field for its credit text.

**Each border file has its own licence.** The [public list of geoBoundaries](https://raw.githubusercontent.com/wmgeolab/geoBoundaries/main/releaseData/geoBoundariesOpen-meta.csv) had 715 files on 2026-12-26. We counted them by the column `boundaryLicense`:

| Licence | Files |
|---|---|
| ODbL 1.0 (share alike for a database) | 225 |
| CC BY 4.0 (two spellings) | 148 |
| Public domain, CC0 or PDDL | 125 |
| CC BY 3.0 IGO | 98 |
| CC BY-SA (2.0, 3.0 or 4.0; share alike) | 45 |
| CC BY 3.0 | 21 |
| CC BY 2.5 (with the version for India) | 18 |
| Etalab Open License 2.0 (France) | 10 |
| Other: open licences of governments, direct permission and single cases | 25 |

What this means when you pass on the map data:

- Keep the credit.
- Say that the data was changed. Statecraft joins, repairs and simplifies the borders.
- Read the "share alike" rule when you pass on changed borders as data. It can apply to 270 of the 715 files (225 ODbL and 45 CC BY-SA).
- The database table `geoboundary_metadata` keeps the source and the licence of each file. The prepared map data set of Statecraft contains this table. Pass it on together with the data.

The folder `database/good_maps` in this repository holds example district maps. They were made with geoBoundaries and WorldPop data. The same credit applies.

### Fonts

| Font | Licence | Where |
|---|---|---|
| [Instrument Sans](https://github.com/Instrument/instrument-sans/blob/HEAD/OFL.txt) | SIL Open Font License 1.1 | In this repository, [resources/fonts/OFL.txt](../resources/fonts/OFL.txt) |
| [Instrument Serif](https://github.com/Instrument/instrument-serif/blob/HEAD/OFL.txt) | SIL Open Font License 1.1 | In this repository, same file |
| [Noto](https://github.com/notofonts/noto-fonts/blob/HEAD/LICENSE), [Noto CJK](https://github.com/notofonts/noto-cjk/blob/HEAD/Sans/LICENSE), [Noto Color Emoji](https://github.com/googlefonts/noto-emoji/blob/HEAD/LICENSE) | SIL Open Font License 1.1 | Installed from Debian |
| [DejaVu](https://github.com/dejavu-fonts/dejavu-fonts/blob/HEAD/LICENSE) | Bitstream Vera licence; the changes are public domain | On the USB stick |
| [Liberation](https://github.com/liberationfonts/liberation-fonts/blob/HEAD/LICENSE) | SIL Open Font License 1.1 | On the USB stick |

The SIL Open Font License asks you to keep its text with the font files. You may not sell the fonts alone. A changed font may not use a reserved name.

Credit: "Copyright 2022 The Instrument Sans Project Authors" and "Copyright 2022 The Instrument Serif Project Authors".

### Icons, logo and sounds

| Content | Licence |
|---|---|
| Icons in the pages: [Lucide](https://github.com/lucide-icons/lucide/blob/HEAD/LICENSE) | ISC. Some icons come from the Feather project, MIT. Keep the copyright text. |
| Icons in `mockups/` (old drafts of the pages) | The files call themselves "Lucide-style". At least part of them match Lucide drawings. Treat them as ISC. Not verified. |
| Logo and app icons in `public/app-icons/` | Artwork of the Cosmopolitan Coalition, under the [Cosmopolitan Coalition Branding License](https://cosmopolitanparty.org/cosmopolitan-coalition-branding-license/). |
| Sounds `voice-assistant/sounds/*.wav` | Made by a program in this repository. Apache 2.0 with the code. |
| Sound `voice-assistant/sounds/wake_word_triggered.flac` | Apache 2.0, from the [linux-voice-assistant](https://github.com/OHF-Voice/linux-voice-assistant/blob/HEAD/LICENSE.md) project |

### The constitution template

The folder `docs/` holds the text "A Fair Constitution" (`Fair_Constitution_Labeled.docx`) of the Cosmopolitan Coalition. This repository has no separate licence text for it. The file [LICENSE](../LICENSE) is the only licence in the repository.

### Films

The learning films are not in this repository. A box can download them from the website of the Cosmopolitan Coalition, or the owner can copy them to a folder. This repository does not state a licence for the films. Status: **not verified**. Ask the Coalition before you pass them on.

### Details about films and music of the owner

These sources are optional.

| Source | Licence | Credit text in the software |
|---|---|---|
| [TMDB](https://www.themoviedb.org/) (films) | Terms of TMDB. Not verified. It needs a key of the owner. | "This product uses the TMDB API but is not endorsed or certified by TMDB." |
| [MusicBrainz](https://musicbrainz.org/doc/About/Data_License) (albums) | CC0 for the core data | "Album and artist details come from MusicBrainz. Covers come from the Cover Art Archive." |
| [Cover Art Archive](https://coverartarchive.org/) (covers) | Not verified. A cover picture can belong to its record company. | Same text as above |

## 9. Indirect packages, and licences that ask something special

An indirect package is a package that another package needs. We counted them with a small script from the two lock files.

| Licence | PHP, running | PHP, development | JavaScript |
|---|---|---|---|
| MIT | 70 | 4 | 181 |
| BSD 3-Clause | 5 | 24 | 7 |
| BSD 2-Clause | 0 | 0 | 1 |
| ISC | 0 | 0 | 9 |
| Apache 2.0 | 1 | 0 | 7 |
| Apache 2.0 and BSD 3-Clause | 0 | 0 | 1 |
| BSD 3-Clause, GPL 2 or GPL 3 (you choose) | 2 | 0 | 0 |
| 0BSD (no conditions) | 0 | 0 | 2 |
| MPL 2.0 | 0 | 0 | 12 |
| **Total** | **78** | **28** | **220** |

- The JavaScript number counts each entry of `package-lock.json`, also copies of one package for different computers. One computer installs fewer.
- The two PHP packages with a choice are `nette/schema` and `nette/utils`. The choice of BSD 3-Clause avoids the GPL.
- The 12 MPL packages are `lightningcss` and its versions for different computers. They build the page style.
- **No PHP or JavaScript package in the lock files has only the GPL or the AGPL.**

### Licences to know before you pass the software on

Many people install Statecraft for themselves, their family or their community, and change nothing in the programs below. For them, these licences ask little or nothing. The licences matter when you give away or sell a copy, for example a USB stick, a ready computer or a container image. They also matter when you change one of these programs, or offer a service to others.

| Licence | Programs here | What it asks |
|---|---|---|
| **AGPL 3** | Matrix Synapse, Matrix Authentication Service, the four mautrix bridges, DocuSeal | Passing on: give the source code. When you change the program and people use it over a network: offer them your changed source code. Statecraft starts these programs unchanged, as separate containers. |
| **GPL 2 or 3** | PostGIS, FFmpeg, HAProxy, WireGuard tools, Samba, Git, rsync, iptables, bluez, udisks2, ntfs-3g, piper-tts and parts of Debian | Passing on: give the source code, or a written offer for it, and the licence text. For a USB stick, the source packages of Debian are at [deb.debian.org](https://deb.debian.org/debian/). |
| **LGPL** | psycopg2, PyGObject, Pango, polkit, systemd | Passing on: give the source code of that part, and let people replace it. |
| **MPL 2.0** | lightningcss, axe-core, ca-certificates | When you change a file and pass it on: keep that file open. |
| **RSALv2 or SSPLv1** | Redis 7.4 | RSALv2: do not offer Redis itself to others as a service or as a product, also not without payment, and do not remove its notices. SSPLv1: when you offer Redis as a service, publish the source code of the whole service. Redis is an internal part of Statecraft. A person who runs Statecraft as a service for others, or passes on a copy that contains Redis, must read these terms. |
| **ODbL and CC BY-SA** | OpenStreetMap, part of geoBoundaries, the Piper voices with CC BY-SA in section 7, the live speech model | Name the source. When you change the data and pass it on: use the same licence. |
| **Non-commercial** | Piper voices `ryan`, Serbian, Turkish and Swahili; the NLLB-200 translation model; one data set of the wake word tool | You may give them away. Do not use them for business before you read their terms. The simple way is another voice. |

A simple rule: when you pass on Statecraft, pass on this page, [LICENSE](../LICENSE), [voice-assistant/NOTICE.md](../voice-assistant/NOTICE.md), [resources/fonts/OFL.txt](../resources/fonts/OFL.txt) and the credit line for the maps.

### How to check this list again

```bash
# The PHP packages with their licences
composer licenses

# The JavaScript packages with their licences
node -e "const p=require('./package-lock.json').packages;for(const k in p)if(k)console.log(k.split('node_modules/').pop(),p[k].version,p[k].license)"
```

More documents: [what the software does](FEATURES.md), [how it works](HOW_IT_WORKS.md), [how to install it](INSTALL.md), [accessibility](ACCESSIBILITY.md).
