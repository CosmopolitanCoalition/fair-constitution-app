<?php

use App\Http\Controllers\Federation\AdoptionController;
use App\Http\Controllers\Federation\BrokerCredentialShareController;
use App\Http\Controllers\Federation\CertGrantController;
use App\Http\Controllers\Federation\CertRequestController;
use App\Http\Controllers\Federation\DirectMessageController;
use App\Http\Controllers\Federation\FlipController;
use App\Http\Controllers\Federation\GeodataController;
use App\Http\Controllers\Federation\HostedDomainsController;
use App\Http\Controllers\Federation\JoinLinkController;
use App\Http\Controllers\Federation\MeshOperatorController;
use App\Http\Controllers\Federation\PeerController;
use App\Http\Controllers\Federation\ReadWriteController;
use App\Http\Controllers\Federation\ReplicationController;
use App\Http\Controllers\Federation\RoleGrantController;
use App\Http\Controllers\Federation\SyncController;
use App\Http\Controllers\Federation\UpgradeConsentController;
use App\Http\Controllers\Federation\VoiceTokenController;
use App\Http\Controllers\Federation\WriteController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Federation mesh routes (Phase F, WF-JUR-06)
|--------------------------------------------------------------------------
|
| Server-to-server endpoints, mounted under /api/federation by bootstrap/app.php
| OUTSIDE the web group — NO session, NO CSRF. Authenticated by Ed25519
| peer signature (VerifyPeerSignature, alias `federation.signed`), not by user
| session. Modes: public (identity only), tofu (first-contact handshake),
| pinned (an established trusted peer).
|
| F2 adds /audit-tail, /sync, /checkpoint; F3 adds /flip — all `pinned`.
|
*/

// Public identity — how a peer first learns our server_id + public key.
Route::get('/identity', [PeerController::class, 'identity'])
    ->middleware('federation.signed:public');

// First contact — a peer presents its identity (trust-on-first-use).
Route::post('/handshake', [PeerController::class, 'handshake'])
    ->middleware('federation.signed:tofu');

// Liveness — established peers only (CLK-20).
Route::post('/heartbeat', [PeerController::class, 'heartbeat'])
    ->middleware('federation.signed');

// ── Full Faith & Credit sync (F2) — established peers only ────────────────
Route::get('/audit-tail', [SyncController::class, 'auditTail'])
    ->middleware('federation.signed');
// ── Paginated foundation drain (seed redesign) — a joining mirror pulls the geodata
// FOUNDATION (cosmic_addresses → jurisdictions → worldpop_rasters → geoboundary_metadata →
// constitutional_settings) one signed KEYSET page per table, UPSERTing as it goes. The visible,
// resumable replacement for the opaque pg_restore seed tarball. Pinned peers only.
Route::get('/foundation/page', [SyncController::class, 'foundationPage'])
    ->middleware('federation.signed');
Route::post('/sync', [SyncController::class, 'receive'])
    ->middleware('federation.signed');
Route::get('/checkpoint', [SyncController::class, 'checkpoint'])
    ->middleware('federation.signed');

// ── Authority flip (F3) — a peer hands us a partition subtree ─────────────
Route::post('/flip', [FlipController::class, 'receive'])
    ->middleware('federation.signed');

// ── Operational bundle (G5/G5a) — the DATA half of a governed authority flip: a
// pinned peer delivers the subtree's per-election keys SEALED to us; we open them
// (only we can) and re-wrap each under our KEK, fail-closed. The manifest half
// rides /flip; this carries what must never touch the routine sync tail.
Route::post('/flip/operational', [FlipController::class, 'receiveOperational'])
    ->middleware('federation.signed');

// ── Join-key adoption (G2) — a would-be mirror presents a join key (tofu) ──
Route::post('/adopt', [AdoptionController::class, 'adopt'])
    ->middleware('federation.signed:tofu');

// ── Forwarded write (G4) — a pinned peer forwards a write we are authoritative
// for; executed through the NORMAL ConstitutionalEngine, recorded exactly-once.
Route::post('/write', [WriteController::class, 'write'])
    ->middleware('federation.signed');

// ── Operator-identity gossip (G-OP-2) — a pinned peer announces a mesh operator
// identity + its signed device-key bindings; we ingest what we can authenticate
// against each binding's bound-by server's pinned key.
Route::post('/operator/announce', [MeshOperatorController::class, 'announce'])
    ->middleware('federation.signed');

// ── Read-write petition (G3c) — a pinned mirror asks to become a read-write peer
// for a jurisdiction subtree. Recorded as an intake; granting is the governed
// flow (G6 / G-VER), never this endpoint.
Route::post('/request-read-write', [ReadWriteController::class, 'request'])
    ->middleware('federation.signed');

// ── Upgrade consent (G-VER / A2) — a co-affected pinned peer delivers its Meter C
// mesh consent for one of our open upgrade proposals. Standing (authoritative for a
// jurisdiction in the affected subtree) is enforced by the service, not the route.
Route::post('/upgrade/consent', [UpgradeConsentController::class, 'store'])
    ->middleware('federation.signed');

// ── Broker channel (Mesh Roles ★9/★11) — a pinned peer asks an in-mesh broker for a
// TLS cert (signed request → the same Broker::issue as Box C, authority_keys from the
// gossiped broker_authorizations); /cert-grant delivers an authority's minted cert_grant
// to the grantee (verified against the authority's OWN pinned key, never the relayer's).
Route::post('/cert-request', [CertRequestController::class, 'certRequest'])
    ->middleware('federation.signed');
Route::post('/cert-grant', [CertGrantController::class, 'receiveGrant'])
    ->middleware('federation.signed');
// W-0498: a linked box asks which own domains this box granted to it. Names and the CNAME record only.
Route::post('/hosted-domains', [HostedDomainsController::class, 'list'])
    ->middleware('federation.signed');
// Mesh Roles ★17 — cross-instance JOIN: an authority delivers a minted capability_grant to the
// grantee; we apply it ONLY if it verifies against the authority's pinned key + names this box.
Route::post('/role-grant', [RoleGrantController::class, 'receiveGrant'])
    ->middleware('federation.signed');

// ── Cross-node voice token (Phase 5 — foci AV reach) — a light node's home authority forwards a TRAVELING
// player's LiveKit-token request to a CAPABLE peer, which verifies the home-vouched attested actor (coarse/
// open commons gate — no residency-of-J) and mints a token with ITS OWN SFU secret, returning {token,
// sfu_url} so the player's media dials that peer's SFU directly (bypassing the light node).
Route::post('/voice/token', [VoiceTokenController::class, 'mint'])
    ->middleware('federation.signed');

// ── Broker credential failover (roles campaign Phase 4) — a primary broker pushes its per-domain Cloudflare
// credential SEALED to a designated failover broker (the ONE authorized exception to "the token never
// leaves the box"). Trusted-only + fail-closed: the authenticated pinned sender must be on this box's
// per-domain accept opt-in, and the sealed payload must name this box + that same sender. The token is
// never echoed.
Route::post('/broker/credential-share', [BrokerCredentialShareController::class, 'receive'])
    ->middleware('federation.signed');

// ── Geodata manifest (G3c, N3) — a pinned peer pulls our signed dataset manifest.
// Large/license-bound rasters ride this SEPARATE channel, never the audit tail;
// each manifest is signed by its origin (verified against the origin's pinned key).
Route::get('/geodata/manifest', [GeodataController::class, 'manifest'])
    ->middleware('federation.signed');

// ── Geodata SEED bytes (roles-campaign Phase 0b) — a joining mirror range-pulls the
// foundation tarball the manifest names, BEFORE it drains the audit corpus (the seed's
// jurisdiction rows must exist for the audit-replay to rebuild institutions on them).
// Opaque byte pages; integrity is the origin-signed manifest sha256, request-auth is pinned.
Route::get('/geodata/seed/page', [GeodataController::class, 'seedPage'])
    ->middleware('federation.signed');

// Join requests and peer links (W-0528) - a pinned peer delivers a join request, the decision on
// one, a withdrawal, or the end of a link. A message that arrives twice changes nothing.
Route::post('/join-link', [JoinLinkController::class, 'receive'])
    ->middleware('federation.signed');

// Lane connect-node (W-0614) - a node that is not known yet sends a connect request, a confirmation or a refusal. Signed with the key in the body; the service checks it against the stored key.
Route::post('/node-connect', [\App\Http\Controllers\Federation\NodeConnectController::class, 'receive'])
    ->middleware(['federation.signed:tofu', 'throttle:30,1,cnn-wire']);

// Person-to-person messages (W-0546) - a pinned peer delivers one message for a person of this node. A message that arrives twice changes nothing.
Route::post('/direct-message', [DirectMessageController::class, 'receive'])
    ->middleware('federation.signed');

// Consent ledger (W-0503) - a pinned peer delivers one signed entry: a grant, a change, a withdrawal or a release. An entry that arrives twice changes nothing.
Route::post('/consent-entry', [\App\Http\Controllers\Federation\ConsentEntryController::class, 'receive'])
    ->middleware('federation.signed');

// Lane linked-shares (W-0617) - a pinned peer reads what this node shares under one join link, or the bytes of one shared file. GET only. Each item passes GrantedRead at the time of the read.
Route::get('/linked-shares', [\App\Http\Controllers\Federation\LinkedSharesController::class, 'read'])
    ->middleware(['federation.signed', 'throttle:120,1,lsh-wire']);
Route::get('/linked-shares/file', [\App\Http\Controllers\Federation\LinkedSharesController::class, 'file'])
    ->middleware(['federation.signed', 'throttle:60,1,lsh-wire-file']);

// Copies held for other boxes (W-0505) - a pinned peer sends a sealed part, a proof question, a read-back, a drop or a revoke.
Route::post('/replication', [ReplicationController::class, 'receive'])
    ->middleware('federation.signed');
// Node capability (W-0550) - a pinned peer reads one public thing this node serves: its community
// list, or the public summary of one community. GET only. The answer is signed by this node.
Route::get('/node-read', [\App\Http\Controllers\Federation\NodeReadController::class, 'read'])
    ->middleware(['federation.signed', 'throttle:120,1']);
// A pinned peer with no map data asks this box for a place (BorrowedPlaces). Nothing is written.
Route::post('/speech', \App\Http\Controllers\Federation\HomeSpeechController::class)
    ->middleware(['federation.signed', 'throttle:120,1,home-speech']);
Route::post('/own-person', \App\Http\Controllers\Federation\OwnPersonController::class)
    ->middleware(['federation.signed', 'throttle:30,1,own-person']);
Route::post('/places', \App\Http\Controllers\Federation\PlacesController::class)
    ->middleware(['federation.signed', 'throttle:120,1,fs-places']);
// Lane posts-reach (W-0541) - a pinned peer reads the posts this node offers it under one link, or one file of such a post. GET only. The one rule is checked at each read.
Route::get('/post-reach', [\App\Http\Controllers\Federation\PostReachController::class, 'list'])
    ->middleware(['federation.signed', 'throttle:60,1,jv-prc-wire']);
Route::get('/post-reach/file', [\App\Http\Controllers\Federation\PostReachController::class, 'file'])
    ->middleware(['federation.signed', 'throttle:240,1,jv-prc-wire-file']);
// Relay for a box behind a router (W-0499) - a pinned peer asks for a relay over an approved link, or says that a relay ended.
Route::post('/relay', [\App\Http\Controllers\Federation\RelayController::class, 'receive'])
    ->middleware('federation.signed');

// W-1112 - the private network between linked boxes: a member asks for its place and a one-time key, and the boxes agree which one is the meeting point in use.
Route::post('/private-network', [\App\Http\Controllers\Federation\PrivateNetworkController::class, 'receive'])
    ->middleware(['federation.signed', 'throttle:240,1,private-network']);

// Hosted inboxes (W-0508) - a linked box reads the offers, opens, collects or ends an inbox for a person below, or hands over mail for one.
Route::post('/hosted-inbox', [\App\Http\Controllers\Federation\HostedInboxController::class, 'receive'])
    ->middleware(['federation.signed', 'throttle:240,1,hosted-inbox']);

// Lane subkeys (W-0530) - a pinned peer sends a model call under a shared key, a notice that a share is live or ended, or the release of a share. The key never leaves the node that holds it.
Route::post('/assistant-relay', [\App\Http\Controllers\Federation\AssistantRelayController::class, 'receive'])
    ->middleware(['federation.signed', 'throttle:240,1,sbk-relay']);

// first-run-links (W-0613) - a pinned peer posts its signed reach document after its outside address changed. This node keeps it and sends the next delivery to the new address.
// Lane S2 (wn-reach-check) - a pinned peer asks this node to try its ports 80 and 443 from outside. Only the caller's own address is tried.
Route::post('/reach-probe', [\App\Http\Controllers\Federation\ReachProbeController::class, 'receive'])
    ->middleware(['federation.signed', 'throttle:6,1,wn-reach-probe']);

Route::post('/reach-notice', [\App\Http\Controllers\Federation\ReachNoticeController::class, 'receive'])
    ->middleware(['federation.signed', 'throttle:30,1,jv-frl-reach-notice']);

// household-two-box lane (W-0618) - a pinned peer sends a household proposal for a member of this node, that member's signed answer, or the result of a proposal.
Route::post('/household-vote', [\App\Http\Controllers\Federation\HouseholdVoteController::class, 'receive'])
    ->middleware(['federation.signed', 'throttle:60,1,jv-htb-wire']);
// resource-offers lane (W-0506) - a pinned peer delivers a resource offer, the answer to one, a withdrawal or an end. A message that arrives twice changes nothing.
Route::post('/resource-offer', [\App\Http\Controllers\Federation\ResourceOfferController::class, 'receive'])
    ->middleware(['federation.signed', 'throttle:60,1,jv-rof-wire']);
// W-1111 - a pinned peer offers a code change that joined there, or answers an offer of this node. The message is data: the owner here reads it and decides. A message that arrives twice changes nothing.
Route::post('/code-offer', [\App\Http\Controllers\Federation\CodeOfferController::class, 'receive'])
    ->middleware(['federation.signed', 'throttle:30,1,cdw-wire']);
// W-1116 - a pinned peer sends the map entries its people, organizations and operator opened to linked nodes, and says which ones are gone. A message that arrives twice changes nothing.
Route::post('/map-entries', [\App\Http\Controllers\Federation\MapEntriesController::class, 'receive'])
    ->middleware(['federation.signed', 'throttle:120,1,map-entries-wire']);
// Lane profile-card (W-0679) - a pinned peer delivers one contact exchange message under an approved person link. A message that arrives twice changes nothing.
Route::post('/contact-exchange', [\App\Http\Controllers\Federation\ContactExchangeController::class, 'receive'])
    ->middleware(['federation.signed', 'throttle:60,1,pfc-wire']);
// Lane credential-homes (W-0681) - a pinned peer sends the sealed owner key and credentials for a home, a removal, a pull, a renewed token or use lines. A message id is taken once only.
Route::post('/credential-home', [\App\Http\Controllers\Federation\CredentialHomeController::class, 'receive'])
    ->middleware(['federation.signed', 'throttle:120,1,crh-wire']);

// Lane node-block-receipts (W-0695) - a pinned peer answers a filing this node carried to it: accepted or refused. Only the node the filing went to answers it; the same answer twice changes nothing.
Route::post('/filing-answer', [\App\Http\Controllers\Federation\FilingAnswerController::class, 'receive'])
    ->middleware(['federation.signed', 'throttle:120,1,jv-nbr-answer']);
// Lane shared-economy (W-0704) - a pinned peer sends one payment to an account here (POST), or reads the entries this node shares with it and the balance of this node's account in one of them (GET). The link, the consent grant and the account rules are checked in SharedLedger. A payment that arrives twice is posted once.
Route::post('/shared-ledger', [\App\Http\Controllers\Federation\SharedLedgerController::class, 'receive'])
    ->middleware(['federation.signed', 'throttle:120,1,sec-wire']);
Route::get('/shared-ledger', [\App\Http\Controllers\Federation\SharedLedgerController::class, 'read'])
    ->middleware(['federation.signed', 'throttle:120,1,sec-wire-read']);
// Lane media-copies (W-0754) - post media stays on the owner's node. A linked node asks for a permit for one reader, reads one file in ranges, checks which kept files are still offered, or receives a notice to remove its copies. A notice that arrives twice changes nothing.
Route::get('/post-media/permit', [\App\Http\Controllers\Federation\PostMediaController::class, 'permit'])
    ->middleware(['federation.signed', 'throttle:240,1,jv-mdc-permit']);
Route::get('/post-media/range', [\App\Http\Controllers\Federation\PostMediaController::class, 'range'])
    ->middleware(['federation.signed', 'throttle:600,1,jv-mdc-range']);
Route::get('/post-media/check', [\App\Http\Controllers\Federation\PostMediaController::class, 'check'])
    ->middleware(['federation.signed', 'throttle:60,1,jv-mdc-check']);
Route::post('/post-media/notice', [\App\Http\Controllers\Federation\PostMediaController::class, 'notice'])
    ->middleware(['federation.signed', 'throttle:120,1,jv-mdc-notice']);

// Lane node-watch-copies (W-0742, W-0668) - a pinned peer asks this node to watch it, decides or ends a watch, announces a quiet time, or checks that this node is up; a pinned peer sends a sealed copy of its backup in chunks, reads a chunk back or deletes a copy. A message that arrives twice changes nothing.
Route::post('/node-watch', [\App\Http\Controllers\Federation\NodeWatchController::class, 'receive'])
    ->middleware(['federation.signed', 'throttle:60,1,jv-nwc-wire']);
Route::get('/node-watch/check', [\App\Http\Controllers\Federation\NodeWatchController::class, 'check'])
    ->middleware(['federation.signed', 'throttle:120,1,jv-nwc-check']);
Route::post('/node-copy', [\App\Http\Controllers\Federation\NodeCopyController::class, 'receive'])
    ->middleware(['federation.signed', 'throttle:600,1,jv-nwc-copy']);
// Lane home-shares (W-0723) - another node of the same person sends its changed calendar or task items under a person link and a sync grant, and gets this node's changed items back. A message that arrives twice changes nothing.
Route::post('/own-sync', [\App\Http\Controllers\Federation\OwnSyncController::class, 'receive'])
    ->middleware(['federation.signed', 'throttle:120,1,jv-hsh-own-sync']);
// Lane satellite-node (W-0726) - a satellite node of the same person sends a spoken request or asks for the speech of an answer, under its own-box link and the grant to call the assistant.
Route::post('/voice-relay', [\App\Http\Controllers\Federation\VoiceRelayController::class, 'receive'])
    ->middleware(['federation.signed', 'throttle:120,1,sat-voice-relay']);
// Lane main-media - a helper box of the same person lists a folder of the person's media library, or asks for a short-lived address of one file, under its own-box link and the grant to read the library. Only that person's library is read.
Route::post('/main-media', [\App\Http\Controllers\Federation\MainMediaController::class, 'receive'])
    ->middleware(['federation.signed', 'throttle:240,1,sat-main-media']);
// Work row W-0544 - a pinned peer gives or takes back the permission to send streams through it, or a permitted peer starts, keeps or stops one stream here. The addresses of the places arrive sealed to this node.
Route::post('/repeater', [\App\Http\Controllers\Federation\RepeaterController::class, 'receive'])
    ->middleware(['federation.signed', 'throttle:120,1,zx-repeater']);
// Work row W-0545 - a pinned peer asks to broadcast a room of this node for one of its people, starts, keeps or ends that broadcast, or sends the decision of the host. Only the requests of the node the signature names are read. A message that arrives twice changes nothing.
Route::post('/cohost', [\App\Http\Controllers\Federation\CohostController::class, 'receive'])
    ->middleware(['federation.signed', 'throttle:240,1,zz-cohost']);
// authority-handover lane (W-0690) - a pinned peer asks for one place, or the holder answers, sends the place and its sealed election keys, or undoes the handover. A message that arrives twice changes nothing.
Route::post('/authority-handover', [\App\Http\Controllers\Federation\AuthorityHandoverController::class, 'receive'])
    ->middleware(['federation.signed', 'throttle:30,1,ahv-wire']);
// Work row W-0996 - a pinned peer with an approved community link sends one chunk of the working rows of its communities. This node keeps the newest copy of each row, sealed where the row is private. A chunk that arrives twice changes nothing.
Route::post('/mesh-copy', [\App\Http\Controllers\Federation\MeshWireController::class, 'copy'])
    ->middleware(['federation.signed', 'throttle:1200,1,yq-mesh-copy']);
// Work row W-0998 - a pinned peer proposes a value for a setting of the mesh, answers a proposal, or sends the result with the signed answers.
Route::post('/mesh-setting', [\App\Http\Controllers\Federation\MeshWireController::class, 'setting'])
    ->middleware(['federation.signed', 'throttle:60,1,yq-mesh-setting']);
// Work row W-0998 - a pinned peer starts a resync: this node proves its key over the random value sent, and says how far the copy it keeps reaches.
Route::post('/mesh-resync', [\App\Http\Controllers\Federation\MeshWireController::class, 'resync'])
    ->middleware(['federation.signed', 'throttle:30,1,yq-mesh-resync']);

// Row W-0824 - a pinned peer that holds a signed right to one name asks this box, which keeps the DNS key, to change the records of that name.
Route::post('/dns-records', [\App\Http\Controllers\Federation\DnsRecordsController::class, 'receive'])
    ->middleware(['federation.signed', 'throttle:30,1,nmx-dns-records']);
// Row W-0501 - a pinned peer asks this box to try its mail port (25) from outside. Only the caller's own address is tried.
Route::post('/mail-probe', [\App\Http\Controllers\Federation\MailPathController::class, 'probe'])
    ->middleware(['federation.signed', 'throttle:6,1,nmx-mail-probe']);
// Row W-0501 - a pinned peer asks this box to carry its mail, changes what it asked for, or ends it. Only a box the owner permitted is taken.
Route::post('/mail-path', [\App\Http\Controllers\Federation\MailPathController::class, 'receive'])
    ->middleware(['federation.signed', 'throttle:30,1,nmx-mail-path']);

// Lane mapserve (W-0794) - a pinned peer reads the map baseline files of this node: the signed list (manifest, spec, manifest sha256, source commit), or one byte range of one file. GET only. A file name must be a line of the manifest.
Route::get('/baseline/list', [\App\Http\Controllers\Federation\BaselineController::class, 'list'])
    ->middleware(['federation.signed', 'throttle:30,1,mps-baseline-list']);
Route::get('/baseline/file', [\App\Http\Controllers\Federation\BaselineController::class, 'file'])
    ->middleware(['federation.signed', 'throttle:1200,1,mps-baseline-file']);
