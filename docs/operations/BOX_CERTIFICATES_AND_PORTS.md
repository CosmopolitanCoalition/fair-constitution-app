# Box certificates and the ports to open (W-0824, W-0673, W-0498, W-1037)

Last changed 2026-12-24 (last build wave). The code is the authority. Each line names the file that holds the fact.

## 1. Which box holds what

| Item | Where it is | File |
|---|---|---|
| The Cloudflare DNS token | On the broker box only. It is sealed in the broker credential file. | `app/Services/Federation/BrokerCredentialService.php` |
| The key of a certificate | Made on the box that uses the certificate. It never leaves that box. | `app/Services/Federation/MeshCertRequests.php`, `app/Services/Credentials/Domains/CertificateKeys.php` |
| The right of one box to ask for one name | A signed grant from the authority box. It names one box and one name and has an end date. | `app/Services/Federation/CertGrantService.php`, `app/Services/Federation/CertGrantLedger.php` |
| The certificate files a box serves | The folder of `cga.broker.tls_path`. The list of names is `conf/sites.conf` in that folder. | `app/Services/Node/TlsSites.php` |

## 2. What runs by itself

| When | Command | What it does |
|---|---|---|
| Each day 03:55 | `mesh:cert-grant refresh` | The authority box sends a new grant to each box whose grant ends in 45 days or less. |
| Each day 04:10 | `mesh:renew-certs` | Each box renews its own certificate when 30 days or less are left. |
| Each day (the domain sweep) | `domains:check` | Checks each own domain, renews its certificates, reads the domains granted to this box. |
| Every 10 minutes | `node:tls-sites` | Writes the list of names. The TLS service reads the list again when it changed. |

The times are in `routes/console.php`.

## 3. The ports

Open a port only for the row that applies to the box.

| Port | Protocol | Open it on | From | Needed for | Service in `docker-compose.yml` |
|---|---|---|---|---|---|
| 443 | TCP | The box, home network only | Devices at home | The direct path at home with the name of the box (W-0673). | `tlsproxy` (profile `tls`) |
| 7443 | TCP | The box, home network only | Devices at home | Calls on the direct path. | `tlsproxy` (profile `tls`) |
| 443 | TCP | Router forward to the box | The internet | A box that is reached with a port forward and no tunnel. Not needed with Cloudflare Tunnel. | `tlsproxy`, or `caddy` in `docker-compose.public.yml` |
| 80 | TCP | Router forward to the box | The internet | Only a public box with `caddy`: the certificate check of a site host name (W-1037). Not needed with Cloudflare Tunnel. | `caddy` in `docker-compose.public.yml` |
| 53 | UDP and TCP | Router forward to the box | The internet | Only a box that answers DNS for its own zone. | `names` |
| 7881 | TCP | Router forward to the box | The internet | Calls with people outside the home. | `livekit` |
| 7882 | UDP | Router forward to the box | The internet | Calls with people outside the home. | `livekit` |
| 443 | TCP | Router forward to the meeting point | The internet | Only a box that is a meeting point of the private network (W-1112). At home it is the same port 443 of `tlsproxy`, so the other secure pages of the box answer from outside too. | `tlsproxy`, or `edge` in `docker-compose.public.yml` |
| 3478 (`MEETING_STUN_PORT`) | UDP | Router forward to the meeting point | The internet | Only a meeting point. Two boxes find their direct way with it. | `meeting` (profile `meeting`) |
| 443 to 8444 (`ENTRY_TLS_PORT`) | TCP | Router forward: port 443 outside to port 8444 of the box. A public box opens 8444 itself, because its front holds 443. | The internet | Only a box that lets linked boxes come in through it (W-1112). At home the secure pages of the box go on working behind the same port. | `entry-pass` (profile `entry`) |
| 51820 | UDP | Router forward to the relay box | The internet | Only a box that relays another box. | `relay` |
| 8443 | TCP | Router forward to the relay box | The internet | Only a box that relays another box. | `relay` |
| 25 | TCP | Router forward to the box | The internet | Only a box that receives mail itself, or that carries the mail of a linked box. | `mail` |
| 2465 (`MAIL_PATH_PORT`) | TCP | Router forward to both boxes | The other box of the pair | Mail between two linked boxes when port 25 of one is closed, with no relay tunnel. It opens only for a certificate the box knows. With a relay tunnel no forward is needed. | `mail` |
| 2525 (`MAIL_SERVICE_PORT`) | TCP | Router forward to the box | The relay service | Mail that a relay service hands to this box. The rules are the rules of port 25. | `mail` |

Outgoing, no forward needed:

| Port | Protocol | To | Needed for |
|---|---|---|---|
| 443 | TCP | Cloudflare and the certificate authority | The broker box sets the DNS record of the check and asks for the certificate. A box with a tunnel keeps the tunnel open. |
| 25 | TCP | Mail servers | Only a box that sends its mail itself. Many home lines close it. |
| 53 | UDP and TCP | Public DNS | The box checks that a record is published. |
| The address of each linked box | TCP | The other boxes of the mesh | Signed box calls: the certificate request to the broker box, grants, hosted domains. |

A box that uses Cloudflare Tunnel for the outside path needs no forward for the web address.
Port 443 on the home network is still needed for the direct path at home.

## 4. The acts that need the operator

1. Paste a Cloudflare token that is limited to DNS for the domain on the broker box, with the domain and its zone id: `/operator/dns`. The certificate code reads the token from there only (`app/Services/Federation/BrokerCredentialService.php`). A token saved at `/connections/services/cloudflare/setup` is not used for certificates.
2. Open the ports of section 3 on the home firewall and the datacenter firewall.
3. On the home router, add the local name of each box. The page `/node/local-names` ("Names at home") shows the exact entries for a pfSense firewall and tests them. The guide is `/flows/home-names`.

## 5. The settings of a box for real certificates

The defaults make no real certificate. The owner of the box sets the certificate service on a page or in a guide (wave Q):

| Where | What the owner sets |
|---|---|
| The page `/operator/dns`, card "Certificate service of this box" | No service, the test service or the real authority. With test or real: the contact address and the zone for certificate challenges. |
| The guide `/flows/box-certificates` ("Certificates of this box"; spoken: "set up certificates") | The same, one step at a time. It also stores the DNS key of a domain (typed on a screen, sealed), gives a linked box the right to one name, gets the certificate of this box and renews. Each act but the key is done by voice also. |

The choice is kept in the settings row of the box (`instance_settings.infra_overrides`, key `certificate_service`). It replaces the environment values below for own domains and for the box's own name in the mesh, on the next request and with no restart. A box with no saved choice uses the environment values. Code: `app/Services/Credentials/Domains/CertificateServiceSettings.php`, `app/Services/Flows/Box/CertificateGuide.php`. Tests: `tests/Feature/Flows/FlowSetupTest.php`, `tests/Feature/BoxCertificateRenewalTest.php`.

The acts of a holder on an own domain that the first guide left to the page are in the guide `/flows/manage-domain` ("Change a domain of yours"; spoken: "let another box host my domain", "remove my domain", "set my short name"). Code: `app/Services/Flows/Box/DomainGuide.php`.

The environment values. The names are in `config/cga.php`.

| Setting | Box | Value for real certificates |
|---|---|---|
| `CGA_BROKER_ACME_PROVIDER` | The broker box | `lego` (default `stub`, a test certificate) |
| `CGA_BROKER_ACME_EMAIL` | The broker box | The contact address for the certificate authority |
| `CGA_BROKER_ACME_STAGING` | The broker box | `false` (default `true`, the test service of the authority) |
| `CGA_DOMAINS_ACME_PROVIDER` | A box that serves an own domain | `lego` (default `none`, a request is saved and waits) |
| `CGA_DOMAINS_ACME_DELEGATE_ZONE` | A box that serves an own domain | The zone that answers the challenges. The box holds the token of that zone. |
| `CGA_DOMAINS_ACME_SERVER` | A box that serves an own domain | The address of the authority. Empty means the test service of Let's Encrypt. |

## 6. The records and the tunnel of a box, made by the box (W-0824, W-0539, W-0501)

A box writes a DNS record only under a name it has a right to. There are two rights.

| Right | What it covers | How |
|---|---|---|
| The box holds a DNS key for a name | That name and each name under it | The box writes at the provider. A key can be kept for a name under a zone, for example `test.example.org`. |
| The box holds a grant for one name | That name and each name under it | The box sends a signed request to the box with the key. That box checks the grant and writes. The key does not leave it. |

A record of a person is never changed. The box changes only records with its own mark. An address inside a home is not written.
Code: `app/Services/Federation/NodeRecords.php`, `app/Services/Federation/CloudflareZone.php`, `app/Http/Controllers/Federation/DnsRecordsController.php`. Test: `tests/Feature/BoxOwnRecordsTest.php`.

The page `/node/reach` makes the tunnel ("Let the box make the tunnel"). The key needs the rights "Cloudflare Tunnel: Edit" and "DNS: Edit". The box uses its stored key, or a key that is pasted one time and not stored. The box makes the tunnel, the route and the name, and seals the tunnel token. The free certificate of Cloudflare covers one part before the domain (`home.example.org`), not two. Code: `app/Services/Node/TunnelMaker.php`.

The page `/settings/mail` tests port 25 out and in and offers another way when it is closed: a linked box that carries the mail, or a relay service. A linked box carries mail only for a mail domain whose signing key in the public DNS proves the right. The guide is `/flows/own-mail`. Code: `app/Services/NodeMail/MailPortTest.php`, `MailPath.php`, `MailWay.php`, `MailPublish.php`. Test: `tests/Feature/MailLineTest.php`.

### What is open, and the firewall of the box

The page `/node/exposed` lists each service of the box that listens: its ports, who may reach it, why, and what stops it. The guide is `/flows/close-box`. The one owner of the list is `app/Services/Node/ExposedServices.php`. A port that a compose file publishes and the list does not name fails `tests/Unit/ExposedServicesTest.php`.

A program on the host does the work: `scripts/ops/box_firewall.py`, installed by `get-started.sh` as `cga-box-firewall.service`. The app and the program share two files in `storage/app/firewall`: `plan.json` (the choice of the owner) and `seen.json` (what the program sees and does). The app never changes a firewall itself.

1. The program starts by watching. It reports each open port, and it blocks nothing.
2. "Close the box" stops every port that is not on the list, also the ports of containers. It has its own nftables table, `inet statecraft`, and leaves all other rules as they are.
3. The box opens again after two minutes, unless the owner says "Keep it closed". The program holds that clock, so it works when the page cannot be reached any more. A restart in the two minutes also opens the box.
4. The way out on the box, at any time: `sudo python3 scripts/ops/box_firewall.py open`.

"At home" is a private address. A router that hides the address of an outside visitor behind its own makes that visitor look like one from home. A port scan from outside is the proof.
Tests: `scripts/ops/test_box_firewall.py`, `tests/deploy/test_box_firewall_rules.sh` (the rules in a real kernel, in a container of its own), `tests/Feature/NodeExposedTest.php`, `tests/js/nodeExposed.test.mjs`.

### Remote login and sound of the box

The page is `/node/controls`. The same controls are on the first screens of the first start. The app writes the choice to `storage/app/box-control/ask.json` (`app/Services/Node/BoxControl.php`). A program on the host, `scripts/ops/box_control.py`, applies it and writes `seen.json`.

When remote login goes on, the page shows the line `ssh account@address` and a password that the box made. The password shows one time. The file has only its hash, and no log and no table has the password. A new login key comes with every password (`app/Services/Node/LoginKey.php`). The file has only its public line. The private key shows one time too, in a QR code with the rest. Before any account exists, only the device at home that runs the first start may use these controls.
Tests: `tests/Feature/BoxControlTest.php`, `tests/js/boxControl.test.mjs`.

### The private network of linked boxes (W-1112)

The page is `/node/network`, the guide is `/flows/private-network`. Linked boxes reach each other on a network of their own. The hosted service of the Tailscale company is not used: no sign-in, no relay and no log server of it.

| Part | What it is |
|---|---|
| Meeting point | The program Headscale (compose service `meeting`, profile `meeting`). Any box can be one. One is in use at a time, the others stand ready. |
| Client | The Tailscale client (`private-net`) and a guard (`private-net-pass`), profile `private-net`, on each box that joins. It opens no port. The guard passes only `/api/federation/`. On port 7481 it passes the visitors of a box that comes in through a linked one, unopened. On ports 443 and 80 it takes the phones and computers of the household. All of these ports are inside the private network only. |
| Rules | `app/Services/PrivateNetwork/NetworkPolicy.php`. A box reaches a box only when both say that they are linked, and only on port 7480. Port 7481 is open for one pair only: from the entry box to the box that chose it. A phone or computer reaches ports 80 and 443 of its own box, and of a box whose owner lets it in. No box reaches a device. All else is refused. |

What a meeting point needs:

1. A name of its own, for example `net.example.org`, that leads to the internet address of the box. At Cloudflare the record is "DNS only". The proxy and the tunnel of Cloudflare cannot carry it (<https://headscale.net/stable/ref/integration/reverse-proxy/>).
2. A certificate for that name on the box (section 5). A public box gets it from its own front as `net.<PUBLIC_HOSTNAME>`.
3. The two ports of section 3.
4. At home, the name must lead to the box from inside too: an entry on the router (section 4, step 3), or a router that sends its own outside address back in.

How a box joins: its owner selects "Join this network" one time. The meeting point then sends a key that works once, sealed so that only that box can open it. When the link ends, or a box is blocked, its device is removed within a minute.

How the role moves:

- Each meeting point has its own name and its own data. No key and no database moves between boxes.
- A box that stands ready takes the role after `MEETING_TAKE_AFTER` seconds (300) with no answer, times its place in the line. It asks the other linked boxes first. When one of them still sees the meeting point, or none of them answers at all, it does not take the role.
- A box follows only a meeting point it is linked with. The page names the boxes that would not follow.
- While the role moves, signed messages go on over https or the relay.

How the signed messages go:

- A box uses the private address of another box only when two things hold: the meeting point says that the address belongs to that box, and the box itself proves it with its signature. The proof names the key of the device. A new device needs a new proof.
- `FederationClient` tries the private way first. When nothing was sent, it uses the address it was given, so https and the relay stay the fallback. A message that may have arrived is not sent again. After a failure the private way rests for 60 seconds.
- Only `/api/federation/` goes that way. Media streams keep their address.

How a home box comes in through a linked box (the entry node):

1. The box needs a name with a certificate, and it is on the private network.
2. The owner of a linked box with a public address switches on "Let linked boxes in". That starts `entry-pass` and `entry-way` there. The router of a home box sends port 443 to port 8444 of the box.
3. The owner of the home box selects one of the offered boxes on `/node/network`. The nearest one is first, by the public directory and by the time of its answer.
4. The name of the home box must lead to the other box. When the home box may change the record, it does that by itself. If not, the page shows the record to copy.

The entry box reads only the name in the opening of the stream. The certificate and its key stay on the home box, which also gets the address of the visitor. The entry box takes no name that it uses itself, or that another box holds.

After "Stop this way in" the record still leads to the entry box, which refuses the name. Change the record when the name is used in another way.

A box that also carries others over the WireGuard relay (profile `relay`) serves both kinds on the port of the relay, because a router sends port 443 to one place only.

The data of the meeting point is in `storage/app/meeting/data`. A copy is made each day in `storage/app/private/meeting-copy`, and the sealed backup of the files takes it along. To put it back: stop the program, copy the three files to `storage/app/meeting/data`, start it. Without the copy nothing is lost for good: the boxes get new keys by themselves.

`docker-compose.headscale.yml` is the older way to run a coordinator by hand. A box uses one of the two.

How a phone or computer of the household joins (page `/node/my-devices`, guide `/flows/own-device`):

1. The box is on the private network. The owner of the box, or a grown member of the household of the owner, selects "Make the code". The code works once and ends after an hour. It is shown to that person only, and is in no table and no log.
2. The person installs the Tailscale app, puts in the address of the meeting point and then the code. No account of the Tailscale company is needed.
3. The device opens the box at `my.<name of the box>`. The box writes that DNS record (type A, the address of the box on the private network) when it may. If not, the page shows the record to copy. The certificate must cover the name (section 5). Without one the page shows `http://` and the address: the private network encrypts the way, but the browser gives no microphone and no camera there. A public box is opened at its public name.
4. A lost device is removed on the page. Its key and its place end at the meeting point at once, or as soon as the meeting point answers again.

When the role of the meeting point moves, a box follows by itself. A phone cannot: the page then says "Needs a new code".

The internet through the home (the exit node) is off until the owner switches it on, on the same page. Then the box offers itself with `--advertise-exit-node`, and the rules let only the devices that may open this box use it (`autogroup:internet`, `via` this box). That group holds no address of a home network, so a device does not reach other machines at the home this way.

Code: `app/Services/PrivateNetwork/`. Tests: `tests/Feature/PrivateNetworkTest.php`, `tests/Feature/PrivateNetworkWaysTest.php`, `tests/Feature/PrivateNetworkDevicesTest.php`, `tests/js/myDevices.test.mjs`, `tests/deploy/test_private_net.sh`, `tests/deploy/test_entry_way.php`, `tests/js/privateNetwork.test.mjs`.

## 7. A key that comes by a pipe, with no page

A key that is already on another machine of the owner goes to the box by a pipe. It is on no command line and in no page field, and no command prints it.

| Command on the box | What it does |
|---|---|
| `php artisan mesh:dns-token example.org` | Reads the DNS key from standard input and stores it for the domain, the same store as `/operator/dns`. Without `--zone-id` it asks the provider for the zone id with the key. |
| `php artisan mesh:dns-token example.org --check` | Asks the provider what the stored key may do. Prints the zone name, the permission names, whether it may change DNS records and whether it may list tunnels. |
| `php artisan mesh:dns-token example.org --forget` | Removes the stored key of the domain. |
| `php artisan node:tunnel-token-in home.example.org` | Reads the tunnel token from standard input, seals it under the node operator and saves the public address, the same as the page `/node/reach`. The box then starts the tunnel. |

The values of a connected service go the same way: `php artisan connect:service-in <service> --user=<email or id>` reads one JSON object from standard input, field name to value, and saves it for that person the same as the page `/connections/services/<service>/setup`. The key of the service is the field `secret`. `--fields` prints the field names. An optional field that is left out keeps its stored value, and an empty text clears it. `--check` tests the stored connection. `--forget` removes the connection; copied calendar and contact items stay, and the key stays in the vault of the person. A service with an account sign-in still needs the sign-in in a browser. Code: `app/Console/Commands/ConnectServiceInCommand.php`.

The form of the pipe: `ssh <machine with the key> '<a command that prints the key and nothing else>' | ssh <box> 'cd ~/fair-constitution-app && docker compose exec -T app php artisan mesh:dns-token example.org'`.
A command refuses a value that is typed at a terminal. Code: `app/Console/Commands/MeshDnsTokenCommand.php`, `NodeTunnelTokenInCommand.php`, `app/Support/SecretInput.php`. Test: `tests/Feature/KeysByPipeTest.php`.
