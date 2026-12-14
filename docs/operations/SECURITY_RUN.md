# Security run

The security run checks the rails of the node one by one. Each lane of the run owns one section.
The live run on a box (wrong passwords against the running node, a port scan, a restore on a blank
machine) is the operator's step. The tests and scripts named here run on the test box and send
nothing off the machine.

<!-- hostile-node:start -->
## Hostile node

Work row W-0658. A linked node that turns hostile sends forged entries, replays old deliveries,
answers proof questions falsely and floods this node. Each attempt must be refused, recorded, and
shown on the mesh health page (Settings, Mesh health, section "Refused messages") with the node,
the time and the reason.

### What guards it

| Attempt | Guard | Answer | Record reason |
|---|---|---|---|
| A body changed after signing | VerifyPeerSignature, signature over method, path, time and body | 401 | bad_signature |
| A signature by another key, or a claim to speak for a third node | the pinned key of the node named in the header | 401 | bad_signature |
| A message from a node that is not linked, or no longer linked | the status of the node row at the time of the message | 401 | unknown_node or not_linked |
| A message with a time more than 5 minutes off | cga.federation_replay_window | 401 | stale_time |
| The same message again (first form) | each service: a message that arrives twice changes nothing | 200, no change | none |
| The same message again (second form) | the nonce, taken once only (PeerSignatureV2) | 401 | replayed |
| A message meant for another node (second form) | the audience header must be this node | 401 | wrong_audience |
| An entry for a request or a place the sender has no part in | each service, for example JoinLinks: only the node a request was sent to decides it | 403, 404, 409 or 422 | refused_entry for 403, 409 and 422 |
| A forwarded write that names another origin | WriteRouterService: the origin is the signing node | 403 | refused_entry |
| A sync tail with a broken hash chain | FederationSyncService, chain recompute | 200 with result rejected_tamper | sync_rejected |
| A false answer to a proof question about a kept copy | ReplicationOwner::prove | the part is marked bad | false_proof |
| A body over the limit | cga.federation_max_body_bytes (32 MB) | 413 | too_large |
| A body with a wrong type in a field | the peer channel turns the fault into an answer | 422 | bad_shape |
| An address of this machine or its network in a handshake | PeerAddressGuard with SelfAddress::mayMove | the address is not kept | none |
| An attestation for a person of this node | AttestedForwardedActor: only the home node of the person vouches | 403 | refused_entry |
| A grant or attestation by a node that is not linked now | the trust of the issuer at the time of use | 403 | refused_entry |
| A new key for a linked node while the community accepts at once | JoinApproval: a new key always waits for the operators | join pending | none |
| A flood from one node | cga.federation_peer_requests_per_minute (600), counted per node, ends after the minute | 429 with Retry-After | flood |

The same refusal from the same node on the same path within a minute adds to one record row.
Rows older than 30 days are removed in small batches. The numbers are settings in `config/cga.php`
with the environment names `CGA_FEDERATION_*`.

### The tests on the test box

1. Run `php artisan test --filter=SecurityHostileNodeTest`.
2. Every test must pass. A failed test is a defect: report it with the test name.

The tests simulate each node with a real key pair. Nothing is sent off the machine.

### The two-box run (the operator's step)

Box A plays the attacker. Box B is the box under test. Box A must be linked to box B.

1. On box B, open Settings, Mesh health. Note the section "Refused messages".
2. On box A, run `php artisan mesh:hostile-check https://<address of box B>`.
3. Compare the column "Answered" with the column "Must answer". Each row must match.
4. On box A, run `php artisan mesh:hostile-check https://<address of box B> --flood=700`.
   The last line must show answers 429 after the limit of box B.
5. On box B, reload the mesh health page. Each refused step must show with box A, the time and
   the reason. The flood shows as one line with its count.
6. On box B, check that its own pages still open during the flood.
7. On box B, end the link to box A. On box A, run step 2 again. Every step must now answer 401,
   and box B must show "not linked now" for box A.

### The second signed form

The first form of the signature does not name the node a request is for, and carries no value
that is taken once. A node that received a signed request could send it on to a third node that
trusts the sender, within five minutes. The second form closes this. Turn it on in this order:

1. Update every linked box to this code.
2. On every box, set `CGA_FEDERATION_SIGN_V2=true`. Each box now sends the second form.
3. When every box sends the second form, set `CGA_FEDERATION_REQUIRE_V2=true` on every box.
   A first-form request on a linked route is then refused with the reason old_signature.
4. Run the two-box run again. The rows "v2-repeat" and "v2-other" must answer 401.

To undo, set both back to false. No data changes.
<!-- hostile-node:end -->
