# Security run

The run sheet of the security run (rubric rows W-0659 to W-0661 and their siblings). Each
section lists what was read, what was fixed in the repository, what is still open, and the
steps the operator takes on a box. Nothing in this file was run against a live box.

## Ports and containers

Lane sec-box, rubric row W-0659. Read: every compose file, the Dockerfiles, the entrypoints,
the nginx and Caddy files, and the box services. The rules are pinned in
`tests/js/boxPortsAndRights.test.mjs` (the full entry list of every published port) and
`tests/Unit/BoxPortsAndRightsTest.php` (the same hard rules in the PHP suite).

### Published ports

"Default bind" is the host address when `.env` names none.

| File | Service | Port | Default bind | Scope | Note |
|---|---|---|---|---|---|
| docker-compose.yml | nginx | 8080 to 80 | every address | network | The web server. A public box binds 127.0.0.1 and the edge faces the network. |
| docker-compose.yml | postgres | 5432 | **127.0.0.1 (was every address)** | local | Fixed. The database never faces the network. |
| docker-compose.yml | matrix | 8008 | **127.0.0.1 (was every address)** | local | Fixed. Browsers and other homeservers reach Synapse through nginx at `/_matrix/`. |
| docker-compose.yml | mas | 8090 to 8080 | every address | network | Chat sign-in pages. On a box with no edge the browser opens them on this port (`MATRIX_MAS_ISSUER`). Open item below. |
| docker-compose.yml | mediamtx | 1935 | every address | network | Profile `broadcast` only. The app approves each sender and reader (`authHTTPAddress`). |
| docker-compose.yml | livekit | 7880, 7881, 7882/udp | every address | network | Voice and video. Media must reach the box. A public box binds 7880 to 127.0.0.1. |
| docker-compose.yml | tlsproxy | 443, 7443 | every address | network | Profile `tls` only (a LAN rig). |
| docker-compose.yml | relay | 51820/udp | every address | network | Profile `relay` only. |
| docker-compose.yml | vite | 5173 | every address | dev | Profile `dev` only. Off on an installed box. |
| docker-compose.yml | redis, redis_queue, app, horizon, scheduler, etl | none | | | The cache, the queue and php-fpm publish no port. |
| docker-compose.public.yml | edge | 80, 443, 443/udp, 8448 | every address | network | The only public front of a public box. |
| docker-compose.ha.yml | haproxy | 5440, 5441, 7000 | **127.0.0.1 (was every address)** | local | Fixed. `HA_BIND_ADDRESS` names a private lab address when the cluster spans two machines. |
| docker-compose.headscale.yml | headscale | 8080 | 127.0.0.1 | local | Already local. |
| docker-compose.voice-assistant.yml | whisper, whisper-live, piper | 10300, 10301, 10200 | 127.0.0.1 | local | Already local. |
| docker-compose.livekit-host.yml | livekit | host network | every address | network | The overlay states why: media must reach every address of the box. |

Programs on the box that are not containers:

| Program | Listens | Note |
|---|---|---|
| device-control/device_control.py | the `bind` address of its settings, port 8765 (default 172.21.0.1, the Docker gateway) | A shared token guards every call. Fixed: an empty or missing token file refused nothing before (below). |
| host-admin/box_admin.py | nothing | Started as a program by the owner, or by the change lab with fixed `lab` verbs. |
| voice-assistant (statecraft_voice) | nothing | Connects to 127.0.0.1 (speech services) and to the node. |
| kiosk scripts, display installer | nothing | |
| a model server (for example port 11434) | not in this repository | `check_box.sh` marks it CHECK when it faces the network. |

### Fixes made (ports and containers)

1. **The database faced the network.** `docker-compose.yml` published `${POSTGRES_HOST_PORT:-5432}:5432`,
   and `deploy.sh` and `deploy.ps1` wrote a bare port outside public mode. On a home or LAN box,
   any machine on the network could reach PostgreSQL and try the database password. The fix: the
   compose default is `127.0.0.1:5432`; both deploy scripts always write `127.0.0.1:<port>`;
   `.env.example` shows the local form; the join package (`DeployPackageService`) passes only the
   port number on. A person who used `localhost:5432` from the same machine sees no change.
2. **Raw Synapse faced the network.** Same shape, port 8008. nginx already serves `/_matrix/`. The
   compose default and `.env.example` now bind 127.0.0.1. `config/matrix.php` reads the port number
   from a value that carries an address.
3. **The cluster database and its dashboard faced the network** (`docker-compose.ha.yml`, a lab
   file). They now bind `${HA_BIND_ADDRESS:-127.0.0.1}`.
4. **No container had `no-new-privileges`.** Every service in every compose file except the relay
   now sets it. A program in the container cannot gain
   rights through a setuid file. The relay is left out: its start system was not tested with it.
5. **The relay's added right had no stated reason.** The compose file now states why NET_ADMIN is
   needed. It is the only added capability in any compose file.
6. **The device service let a call with no token through when the token file was empty.**
   `hmac.compare_digest("", "")` is true. Anyone who could reach port 8765 could change the volume,
   the microphone, the camera, list drives and pair Bluetooth devices. The fix: an empty or missing
   token file refuses every call, and each refusal is written to the service log without the token.
   Pinned in `device-control/test_removable.py`.

### Checked and found in order

- No compose file sets `privileged`, mounts the Docker socket, shares the host process or IPC
  namespace, or mounts a host system folder writable.
- The secrets reach the containers from `.env` through the environment. No Dockerfile copies a
  secret into an image. The entrypoints print hashes, sizes and names, never a secret value.
- The tunnel runs as root by its own setting, and the compose file states why (the owner-only
  token file).

### Open items (not fixed, with the change each needs)

| Item | Why it is not fixed here | The change |
|---|---|---|
| app, horizon, scheduler, vite and etl run as root. php-fpm runs with `-R`. | The compose comment states why: on a Windows bind mount every file is owned by root. A change needs a test on Windows and on Linux. | On a Linux box: run php-fpm without `-R` and set `user: "33:33"` on app, horizon and scheduler, after `chown -R 33:33 storage bootstrap/cache`. |
| matrix runs as root (`UID: "0"`). | The named volume starts root-owned. | Set `UID`/`GID` to 991 and `chown -R 991:991` the matrix volume once. |
| No read-only root file system on any service. | Each service writes somewhere (php to /tmp, nginx to its cache). Each needs `tmpfs` entries tested on a box. | Start with redis and redis_queue: `read_only: true` plus `tmpfs: [/tmp]`. |
| MAS (8090) faces the network on a box with no edge. | The browser opens the sign-in pages there when `MATRIX_MAS_ISSUER` names that port. | Serve MAS through nginx under its own path, then bind 8090 to 127.0.0.1. |
| To verify: the queue dashboard `/horizon` may be open to every visitor when `APP_ENV=local`. | The gate in `app/Providers/HorizonServiceProvider.php` names no account, so outside the local environment nobody opens the dashboard. In the local environment Laravel Horizon's own provider decides; its file is not in this checkout (no vendor folder), so this was not read. | Read `vendor/laravel/horizon/src/HorizonApplicationServiceProvider.php` on a box. Never run a box that others can reach with `APP_ENV=local`. |
| To verify: the device service binds the Docker gateway address. | Linux usually accepts a packet for any of its own addresses on any interface, so a machine on the LAN that adds a route to the Docker network through the box may reach port 8765. The token still guards it. This depends on the host firewall and was not tested. | Test it in the live run (operator step 6). If it is reachable, drop port 8765 from the LAN interface in the host firewall. |

### Operator steps (ports and containers)

1. On each existing box, open `.env` and set the database and Synapse ports to the local form.
   Keep the owner and the mode of the file as they are (on the demo box: owner 33, group 1000).
   ```
   POSTGRES_HOST_PORT=127.0.0.1:5432
   MATRIX_HOST_PORT=127.0.0.1:8008
   ```
2. Recreate the two services: `docker compose up -d postgres matrix`. Then check the web page loads.
3. Rebuild the app image once: `docker compose build app`. Node now comes from the official Node
   image and Composer from `composer:2` (see the installer section).
4. Run the check on the box: `sh scripts/security/check_box.sh` (as a member of the docker group),
   then `sudo sh scripts/security/check_box.sh` for the sudo rights of the display account. Every
   line says OK, CHECK or INFO. Read each CHECK line.
5. From a second machine on the same network, list the open ports of the box with a port scanner
   (for example `nmap -p- <box address>`). The list must show only the ports marked "network" above
   that this box runs. The database (5432), the cache (6379), Synapse (8008) and the device service
   (8765) must not be in it.
6. From the second machine, call the device service with no token:
   `curl -s -o /dev/null -w '%{http_code}\n' http://<box address>:8765/state`. The answer is a
   refused connection or 401.

## Kiosk account

Lane sec-box, rubric row W-0659. Read: `scripts/install-kiosk-display.sh` and its settings
example, `kiosk/kiosk.sh`, `kiosk/mode.sh`, `kiosk/statecraft-kiosk.sway`, the unit files of
the device and voice services, and every subprocess call of the box services.

There are two display models in the repository:

- **The display account** (`scripts/install-kiosk-display.sh`): its own Linux account, started by
  a system service into `cage` with one full-screen browser. This is the kiosk account of this
  section.
- **The Sway session** (`kiosk/`): the box owner's own desktop account runs Sway and includes
  `statecraft-kiosk.sway`. That account is a person's desktop with a shell. Its key bindings come
  from the person's own Sway configuration. It is not a locked account.

### What the display account can and cannot do (by reading)

| Way out | Result |
|---|---|
| A key binding that opens a shell | None in the files. `cage` has no key bindings that start a program. By its documentation it lets a key switch the virtual terminal only with its `-s` option, and the unit does not pass `-s`. The service starts the browser directly; no shell runs between them. Step 4 below tests the keys on a box. |
| A login shell | Fixed. The installer gave a new account `/bin/sh`. It now gives `nologin` (or `/bin/false`). An account that existed before is not changed; the installer prints the command to change it. |
| The password | Locked (`passwd -l`). The account cannot sign in by hand. |
| File addresses, view-source, browser pages | Fixed. With `LOCK_BROWSER=yes` (the default) the installer writes browser rules that block `file://`, `view-source:`, `chrome://`, `devtools://`, extension pages and the external protocols `mailto:`, `tel:`, `sms:`, `ssh:`. |
| Developer tools | Fixed: off (`DeveloperToolsAvailability` 2). |
| Downloads, the print dialog, the file chooser | Fixed: off (`DownloadRestrictions` 3, `PrintingEnabled` false, `AllowFileSelectionDialogs` false). |
| A second window, a private or guest window | Private and guest windows are off. A new normal window opens full screen in the same browser and shows only blocked or node pages. |
| The files of another person | The account's own home is now mode 700. It is in no group of another person. Whether it can open another home depends on that home's mode: `check_box.sh` checks every folder under /home. |
| Sudo | The installer gives none. `sudo sh scripts/security/check_box.sh` checks it. |

The browser rules apply to every Chromium and Chrome on the box, so a box that is also a desktop
computer sets `LOCK_BROWSER=no`. `--remove` takes the rules off with the session.

### Every subprocess call of the box services

No caller text reaches a shell, with one owner-only exception (`box_admin.py run`).

| File | Call | Where the values come from |
|---|---|---|
| device-control/device_control.py | `wpctl get-volume`, `set-volume`, `set-mute`, `status` | Fixed verbs. The volume is a number formatted `%.2f`; mute is `1` or `0`; source ids are integers read from `wpctl status`. |
| device-control/device_control.py | `sudo -n /usr/bin/chmod 660 (or 000) /dev/videoN` | The device name must match `/dev/video[0-9]{1,2}`. |
| device-control/device_control.py | `ps`, `docker ps -a --format`, `systemctl --user list-units` | Fixed lists. |
| device-control/removable.py | `udisksctl mount (unmount, power-off) --block-device /dev/<id>`, `lsblk` | The id must match the drive-name pattern (`sd..`, `mmcblk..`, `nvme..`). Mount options are fixed (`ro,nosuid,nodev,noexec` by default). |
| device-control/removable.py | `bluetoothctl <verb> <address>` | The verb comes from a fixed map; the address must match `XX:XX:XX:XX:XX:XX`. |
| device-control/pairing.py | `bluetoothctl` with lines on its input | Fixed lines, the checked address, and an answer that is `yes`, `no` or 1 to 16 digits. |
| voice-assistant/statecraft_voice/apps.py | `swaymsg workspace <name>`, `pkill -f`, `chromium ... <url>` | The workspace name comes from Sway. The address is one argument and must start with `http://` or `https://`, so it cannot be read as an option. |
| voice-assistant/statecraft_voice (audio, loop, sounds) | `wpctl status`, `ffplay <file>`, `ffmpeg -f pulse -i <source>` | Fixed files of the repository; the source name comes from `wpctl`. |
| host-admin/box_admin.py | `swaynag ... -Z Approve "touch '<flag>'"` | swaynag runs the action through a shell. The flag path is built from the process id and the time only. |
| host-admin/box_admin.py | `git -C <tree> ...`, `systemctl --user restart <service>`, `docker compose exec -T app php artisan <fixed step>` | Fixed lists. Service names come from a fixed map. Test file names must match `tests/...Test.php`. |
| host-admin/box_admin.py | the php and coding-agent programs | Argument lists the owner sets at the box (`lab.json`, `agent-set`). The request goes to the agent on its input, never as an argument. |
| host-admin/box_admin.py | `bash -c <command>` (`run` verb) | The one shell. Only the owner starts it at the box. The website reaches box_admin only through `HostBoxAdmin::call`, which always adds the `lab` verb, so it cannot reach `run`. Each command is checked against a refusal list and needs a click on the box's own screen. |
| kiosk/kiosk.sh, kiosk/mode.sh | `sed`, `curl`, `swaymsg exec <script path>` | The display name comes from the Sway configuration; the script path from the script's own folder. |

### Open items (kiosk)

| Item | The change |
|---|---|
| The display account is in the group `input`. That group can read every keyboard of the box, also while another person types at it. `cage` gets the devices through the login session, so the group is probably not needed. This was not tested on a box. | On a display box: `sudo gpasswd -d statecraft-kiosk input`, restart the display, and check that touch and keys still work. If they do, remove `input` from the group list in the installer. |
| The Sway session model runs the owner's desktop with a shell and the owner's own key bindings. | None needed for the owner's own desktop. A room display that others use takes the display account model instead. |

### Operator steps (kiosk)

1. On a display box, run the installer again with the new settings line:
   `sudo sh scripts/install-kiosk-display.sh` (it reads `/etc/statecraft-kiosk/kiosk.conf`).
   Add `LOCK_BROWSER=yes` to that file first, or `no` on a box that is also a desktop computer.
2. If the account existed before, set its shell: `sudo usermod -s /usr/sbin/nologin statecraft-kiosk`.
3. Restart the display: `sudo systemctl restart statecraft-kiosk`. The node page comes back signed in.
4. At the display, with a keyboard, try: Ctrl+Shift+I, F12, Ctrl+U, Ctrl+P, Ctrl+S, Ctrl+O,
   Ctrl+N, Ctrl+Alt+F2, and the address `file:///etc/passwd` through Ctrl+L. Each must do nothing
   or show a blocked page. If Ctrl+Alt+F2 switches the screen, the prompt there must ask for a
   password; report it, because the unit does not ask for VT switching.
5. Run `sudo sh scripts/security/check_box.sh` and read the "The display account" lines.

## Installer and packages

Lane sec-box, rubric row W-0661. Read each line of `get-started.sh`, `get-started.ps1`,
`deploy.sh`, `deploy.ps1`, `scripts/install-kiosk-display.sh`, `scripts/setup/fetch_protomaps.sh`,
the Dockerfiles and entrypoints, `composer.json`, `package.json` and the Python requirement files.

### Fixes made (installer)

1. **The start command piped a download into a shell** (`curl ... | bash`, `irm ... | iex`) in
   `README.md` and in the script headers. The command now downloads the script, opens it to read,
   then runs it.
2. **The Docker hint piped a download into a shell** (`curl -fsSL https://get.docker.com | sh`).
   It now points to the signed package sources at https://docs.docker.com/engine/install/ .
3. **The PHP image piped a download into a shell** (`curl ... deb.nodesource.com/setup_22.x | bash -`).
   Node now comes from the official `node:22-bookworm-slim` image with `COPY --from`, like Composer.
   Composer is pinned to `composer:2` (was `latest`).
4. **The installer changed system settings without asking.** `get-started.sh` installed the system
   package earlyoom and the system service `cga-boot.service` with no question. It now asks first
   at the terminal. With no terminal the answer is `CGA_SYSTEM_CHANGES` (default yes, as before).
   The boot check never changes system settings. `--install-boot-unit` is itself the order, so it
   does not ask.
5. A test (`tests/js/boxPortsAndRights.test.mjs`) fails when any installer, image or the README
   pipes a download into a shell again.

### Downloads that are still not checked (with the change each needs)

| Download | Where | The change |
|---|---|---|
| The app code: `git clone` of branch `main`, the ZIP of `main`, and `git pull` for updates | get-started.sh, get-started.ps1 | Publish signed release tags. Clone a tag and run `git verify-tag <tag>` before use. This needs the operator's signing key. |
| lego release archive (pinned version 4.17.4, no checksum) | docker/php/Dockerfile | Add `ARG LEGO_SHA256_amd64` and `ARG LEGO_SHA256_arm64` with the values from the release's checksum file, and a `sha256sum -c` check of the archive before `tar`. The values must be read from the release page by a person. |
| `pecl install redis` (no version) | docker/php/Dockerfile | `pecl install redis-<version>` with the version tested on the box. |
| `pip install "patroni[etcd3]"` (no version) | docker/patroni/Dockerfile (lab) | Pin the version, and add `--require-hashes` with a requirement file. |
| `pymicro-wakeword>=2,<3` (a range, no hash) | voice-assistant/requirements.txt | Pin one version with `==` and a `--hash`. |
| ETL packages (exact versions, no hashes) | docker/etl/Dockerfile | Add `--require-hashes` with a hashed requirement file. |
| Images with the tag `latest`: synapse, MAS, mediamtx, livekit, cloudflared, wireguard, wyoming-whisper, wyoming-piper | compose files | Pin each image to a version tag, then to a digest (`image@sha256:...`). The versions must be tested together. |
| `npm install` in deploy.sh and the dev entrypoint | deploy.sh, docker/vite/entrypoint.sh | Use `npm ci`, which installs exactly the lock file and stops when it does not match. |
| The map tiles file | scripts/setup/fetch_protomaps.sh | Map data, not code. A size and checksum list from the source would let the script check it. |

Every Composer and npm package is installed from the lock file (`composer.lock`, `package-lock.json`),
which pins exact versions and the npm integrity hashes.

### Packages

Licences are read from the lock files.

| Package | Kind | Purpose | Used | Licence | Flag |
|---|---|---|---|---|---|
| laravel/framework 12.52 | composer | the web framework | yes | MIT | |
| inertiajs/inertia-laravel 2.0 | composer | server side of the page framework | yes | MIT | |
| laravel/horizon 5.45 | composer | queue workers and their dashboard | yes | MIT | |
| laravel/tinker 2.11 | composer | the `php artisan tinker` console | yes (operators) | MIT | |
| minishlink/web-push 10.1 | composer | browser notifications | yes | MIT | |
| sqids/sqids 0.5 | composer | short ids | yes | MIT | |
| fakerphp/faker 1.24 | composer dev | test data | yes | MIT | |
| laravel/pail 1.2 | composer dev | log tail | yes (the `composer dev` script) | MIT | |
| laravel/pint 1.27 | composer dev | code style | yes | MIT | |
| laravel/sail 1.53 | composer dev | Laravel's own Docker setup | **no** | MIT | Unused: this project has its own compose files. It brings in symfony/yaml for the dev install only. |
| mockery/mockery 1.6 | composer dev | test doubles | yes | BSD-3-Clause | |
| nunomaduro/collision 8.9 | composer dev | test error output | yes | MIT | |
| phpunit/phpunit 11.5 | composer dev | tests | yes | BSD-3-Clause | |
| vue 3.5 | npm | the page framework | yes | MIT | |
| @inertiajs/vue3 2.3 | npm | client side of the page framework | yes | MIT | |
| vue-i18n 11.4 | npm | translations | yes | MIT | |
| @vitejs/plugin-vue 6.0 | npm | builds Vue files | yes | MIT | Listed under dependencies; it is a build tool. |
| leaflet 1.9 | npm | maps | yes | BSD-2-Clause | |
| leaflet-draw 1.0.4 | npm | drawing on maps | yes | MIT | To verify: possibly unmaintained. Check the date of its newest release on the npm registry. |
| @vue-leaflet/vue-leaflet 0.10 | npm | Vue map components | **no** | MIT | Unused: named only in `vite.config.js` (pre-bundling); no file imports it. |
| protomaps-leaflet 5.1 | npm | the base map layer | yes | BSD-3-Clause | |
| livekit-client 2.26 | npm | voice and video | yes | Apache-2.0 | |
| hls.js 1.7 | npm | stream playback | yes | Apache-2.0 | |
| lucide-vue-next 1.0 | npm | icons | yes | ISC | |
| @noble/ed25519 3.1, @noble/hashes 2.2 | npm | signatures and hashes in the browser | yes | MIT | |
| vite 7.3, laravel-vite-plugin 2.1, tailwindcss 4.2, @tailwindcss/vite 4.2 | npm dev | the build | yes | MIT | |
| axios 1.13 | npm dev | HTTP calls from pages | yes | MIT | |
| concurrently 9.2 | npm dev | the `composer dev` script | yes (developers) | MIT | |
| @playwright/test 1.58 | npm dev | browser tests | yes | Apache-2.0 | |
| @axe-core/playwright 4.11 | npm dev | accessibility tests | yes | MPL-2.0 | |
| axe-core 4.11 | npm dev | accessibility rules | not imported directly | MPL-2.0 | Brought in by @axe-core/playwright too; the direct line only pins its version. |
| pymicro-wakeword (2.x) | pip | the wake word | yes | Apache-2.0 | A version range, no hash (above). |
| ijson, rasterio, shapely, numpy, scipy, pandas, psycopg2-binary | pip (ETL image) | the map data import | yes | not read here: no lock file holds them | Exact versions, no hashes. |

No package in the Composer lock file is marked abandoned.

### Operator steps (installer)

1. Ask a second person to read `get-started.sh` and `get-started.ps1` line by line, with this
   section beside them. Each finding goes into the rubric as a work row.
2. Decide on signed release tags for the app code (the first row of the open downloads). This
   needs your signing key.
3. Read the lego checksum values from its release page and give them to the desk for the Dockerfile.
4. Decide whether to remove laravel/sail and @vue-leaflet/vue-leaflet (unused), and whether to
   replace leaflet-draw once its release date is checked.
5. Rebuild the PHP image on one box (`docker compose build app`) and check that `node --version`
   and `npm --version` answer inside the container. Then build the interface as usual.
