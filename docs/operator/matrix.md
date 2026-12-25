# Matrix (Plane B)

The live commons (text/voice/video) runs on a **Matrix** homeserver (Synapse on the dev build) with
an in-Laravel **appservice** and a **MAS / OIDC** identity bridge. One CGA instance = one homeserver.
Players never authenticate to Matrix directly — the node does, via the appservice token, and only the
derived pseudonym (`@u-<handle>`) ever crosses to Matrix.

## Knobs

| Knob | Where | Tier | Notes |
|---|---|---|---|
| Homeserver impl | `MATRIX_IMPL` (`config/matrix.php`) | restart | `synapse` (dev/default) or `dendrite`. Set by `deploy.sh` per arch. |
| **Server name** | `MATRIX_DOMAIN` | **locked** | The `@user:<server_name>` domain. **Pinned by peers at S2S** — changing it orphans every existing identity. Set once, at deploy. |
| Synapse URL (internal) | `MATRIX_SYNAPSE_URL` | restart | Docker-internal client/admin API the appservice uses. |
| Mesh-facing homeserver URL | `MATRIX_HOMESERVER_URL` | restart | Operator **opt-in** to host Plane B for the mesh; drives the `matrix.homeserver` channel. Blank = not offered (channel stays needs-config). |
| MAS issuer | `MATRIX_MAS_ISSUER` | restart | Public issuer browsers/clients reach. |
| OIDC issuer (game) | `APP_URL` (`oidc.issuer`) | restart | The game's public base URL — the upstream OIDC provider MAS pins. |
| Appservice ID | `appservice.id` (`cga`) | restart | Static. |
| Synapse admin token | `MATRIX_ADMIN_TOKEN` | restart (secret) | Operator-supplied; enables the M-5 media byte-delete. `null` on the dev stack. |
| Appservice `as_token` / `hs_token` | `MATRIX_AS_TOKEN` / `MATRIX_HS_TOKEN` | restart (secret) | Must match `docker/matrix/appservice/registration.yaml`. |
| OIDC client secret | `OIDC_MAS_CLIENT_SECRET` | restart (secret) | The game↔MAS shared secret. |

The four secrets ship as `cga_dev_*` placeholders; the console flags them **"dev default — rotate"**.

## Rotating the secrets

`php artisan matrix:setup` regenerates the appservice tokens, the OIDC client secret, and the LiveKit
secrets **in sync** across all the config files for a real deployment, then recreate the affected
containers. (Hand-editing one side desynchronises the appservice ↔ Synapse handshake.)

On a running box, `python3 scripts/ops/rotate_node_secrets.py` rolls every shared secret the box has, both
sides of each pair together, and keeps the old files in a folder that only its owner can open. It prints
names, never values:

1. `--list` names each secret and how it is rolled. `--dry-run` says what would change.
2. The plain run rolls the chat, call, stream, mail and device secrets. `--db-only` rolls the database
   password. `--mas-keys` rolls the MAS keys, and people sign in to chat again.
3. Build the config cache again and make the named containers new.
4. `--check --old <backup folder>` asks each running program: the value of now must be taken and the value
   of before must be refused.
5. `php artisan security:rotate-app-key` rolls APP_KEY. All sessions end. A backup made before opens only
   with the key of its day, so keep that key as long as the backup, or set `BACKUP_SEAL_KEY` first.
6. Delete the backup folder when the check has passed.

## Hosting Plane B for the mesh

To offer your homeserver to the mesh (so peers can S2S-federate and a light node's traveling player can
reach it):

1. Set `MATRIX_HOMESERVER_URL` to this box's mesh-reachable URL and recreate the app.
2. Establish the **`matrix.homeserver`** channel (console → Matrix section, or
   `mesh:role qualify/request/approve matrix.homeserver`).

## Bridges to outside chats (W-1118)

A bridge brings the WhatsApp, Signal, Telegram or Discord chats of a person into rooms of this box, and takes
the answers back. Each bridge is a program of the mautrix project, at a fixed version, unchanged, in its own
container. All are off until the owner of the box starts one: page **Tools to add** (`/node/bundles`), part
**Bridges to outside chats**, or the guide `chat-bridges`, or the assistant ("start the Signal bridge").

| Service | Compose service | Image | Port inside the box |
|---|---|---|---|
| WhatsApp | `bridge-whatsapp` | `dock.mau.dev/mautrix/whatsapp:v26.12` | 29318 |
| Signal | `bridge-signal` | `dock.mau.dev/mautrix/signal:v26.12` | 29328 |
| Telegram | `bridge-telegram` | `dock.mau.dev/mautrix/telegram:v26.12` | 29317 |
| Discord | `bridge-discord` | `dock.mau.dev/mautrix/discord:v0.7.8` | 29334 |

Licence: AGPL-3.0. Sources: <https://github.com/mautrix/whatsapp>, <https://github.com/mautrix/signal>,
<https://github.com/mautrix/telegram>, <https://github.com/mautrix/discord>. SMS needs no bridge: it uses Twilio.

What a start does:

1. The host step runs `php artisan matrix:setup --bridge=<service>`. It keeps every secret the box has.
   - It writes the registrations of all four bridges and one shared registration (`puppet`) to
     `docker/matrix/conf.d/bridges/`, and their list to `docker/matrix/conf.d/40-bridges.yaml`. With `puppet` a
     bridge writes as the person (`@u-...`), so an answer typed on the phone shows as the person's own message.
   - It writes the settings of the bridge to `storage/app/bridge-<service>/config.yaml`.
   - It makes one database and one database user for the bridge (`bridge_<service>`). That user owns no other database.
2. At the first bridge the chat server starts again one time, so it reads the registrations.
3. The bridge starts. Its memory limit is `MEM_BRIDGE` (384m). It publishes no port.

Rules the settings hold: only people of this box use a bridge; each person has rooms of their own; a bridged room
goes to no other box; no message text is in a log. The rooms are not end-to-end encrypted on this box, because
the box shows them on its pages.

What a test with a real Synapse and PostgreSQL 17 showed (2026-12-25). A pretend program took the place of the bridge and
of the app. No outside account was used.

- Synapse reads all six registrations. The names of the people of this box stay closed to a bridge: only `puppet` acts as a person, and it acts as nobody else.
- A message of the outside person, a message typed on the phone and a reply of the app all reach both the app and the bridge.
- The app gets the events of a bridged room only from the invitation of the person on. The name of the room and `m.room.create` come earlier, so the app reads them from the chat server.
- Synapse sends an event again when an answer is lost, so the app must store each event once by its event id.
- `m.federate` is false in the room when the bridge makes it that way. The settings above ask for that.

How the chats reach the pages:

- The chat server sends each event to the app. `BridgeIntake` stores it once, in the tables `bridge_chats`,
  `bridge_members`, `bridge_messages` and `bridge_reactions`. When a bridge makes a new room, the queue reads the
  room (`ReadBridgeRoomJob`) and ties it to the person the bridge invited.
- A chat belongs to one person. Nobody else opens it on a page, also not the owner of the box. The text is
  sealed with the key of the box. It is not end-to-end encrypted here.
- A room that may leave this box is not shown. Its bridge must be set up again.
- `php artisan matrix:read-bridges` reads the chats again, for example after a backup was put back.

How a person links an account:

- Each person opens **Outside chats** (`/connections/chats`, in Settings), or the guide `link-outside-chat`.
  WhatsApp and Telegram take a QR code or a phone number. Signal takes a QR code. Discord takes the token of a bot,
  never a personal account. Telegram can also take a bot.
- The app asks the bridge for each step over the bridge's own login interface. The bridge keeps the sign-in.
  The app keeps the service, the account number of the bridge and the state, in the table `bridge_accounts`.
- The page says when a link needs the person again. The owner of the box does not see who linked what.
- Unlink signs the account out of the bridge. The chats that are on this box stay. The person can delete them in the
  same step, or later on the page. A backup keeps them until it is replaced. The rooms on the chat server are left; with
  `MATRIX_ADMIN_TOKEN` set, the chat server also deletes its copy.
- A passkey question of WhatsApp and a picture puzzle of Signal cannot be answered on the page. The page says so.

Health and backup of the bridges:

- `php artisan matrix:check-bridges` runs every 15 minutes. A person gets one notice when an own link must be made
  again. The owner of the box gets one notice when a bridge that should run does not answer two times.
- The backup of the chat server also writes the database of each bridge that is there (`bridge_<service>`). It holds
  the sign-ins of the people, so it is sealed as the rest. A restored sign-in works only while the outside service
  still knows it. If it does not, the person links again.

Calls with the people of an outside chat:

- A bridge carries no call. An incoming outside call shows in the chat and as a notice that says to answer on the phone.
- **Call this chat** posts a guest link to a call room of the person in the chat, after the person pressed Send. It
  needs the call server and an outside address of the box. The person lets each guest in.

Calls by telephone (the program **Calls by telephone** on Tools to add, `phone_calls`):

- The owner of a Twilio number adds the rule "The caller joins a call with a code" on the page Outside connections. Each
  guest link of that person then has a code of eight digits, in the message and on the guest panel of a room.
- The start runs `php artisan node:phone-calls`, which writes `PHONE_STREAM_URL`, `LIVEKIT_REDIS_HOST` and
  `LIVEKIT_SIP_WS_URL` where they are empty. The call server then starts again, so a call that is open ends.
- The way of the sound: Twilio, `wss` to `/phone-stream`, the program `phone_stream`, SIP and G.711 inside the network of
  the box, `livekit_sip` (image `livekit/sip:v1.30.0`), the room. No telephone port is open to the outside.
- With `docker-compose.livekit-host.yml` the call server reaches `redis_queue` at `127.0.0.1:6390` (`LIVEKIT_REDIS_PORT`).

Rules for a bridge:

- Telegram needs an app number and an app hash from <https://my.telegram.org/apps>. The owner saves them on the page.
- `MATRIX_DOMAIN` must be right before the first bridge starts. It cannot change later.
- New secrets for the bridges: `php artisan matrix:setup --bridge=signal --rotate-bridges`, then start the chat server
  and the bridges again.
- To delete the data of a bridge: stop it, then drop the database `bridge_<service>` and the folder
  `storage/app/bridge-<service>`.

## Notes

- `server_name` and the federation `self_url` are the two values peers pin — treat both as **locked**.
- Media moderation: the M-S hash-scan admission floor ships with an **empty** hash list (privacy rail);
  the operator sideloads the access-controlled list under their own legal credentials. Matching is fully
  offline.

## Credentials stay out of git (W-0488)

The four config files that hold secrets are untracked and ignored: `docker/livekit/livekit.yaml`,
`docker/matrix/appservice/registration.yaml`, `docker/matrix/conf.d/20-mas.yaml` and
`docker/matrix/mas/config.yaml`. Each has a tracked `.example` template with `{{PLACEHOLDER}}` tokens.

- Fresh box: `python3 scripts/ops/seed_node_config.py` renders any missing file. It reads shared values from `.env`, generates the rest, and appends them to `.env`. It never overwrites an existing file.
- Scan: `python3 scripts/ops/secret_scan.py --staged | --tree | --history`. The pre-commit hook (`sh scripts/ops/install_hooks.sh` once per clone) and the `secret-scan` CI job run it. Output lists file, line and rule. It never prints a value.
- Known development defaults are listed with a reason in `scripts/ops/secret_scan_baseline.txt`.
- Moving an existing box (one that already edits these four files in place): copy the four files to a safe folder, run `git checkout -- <the four files>`, run `git pull --ff-only` (git removes them), then copy the saved files back. The containers keep their current values.
