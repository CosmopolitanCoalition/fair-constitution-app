# Security run

The security run checks the rails of the node one by one. Each lane of the run owns one section.
The live run on a box (wrong passwords against the running node, a port scan, a restore on a blank
machine) is the operator's step. The tests and scripts named here run on the test box and send
nothing off the machine.

<!-- permission-rails:start -->
## Permission rails

Written by `scripts/ops/security_rails_doc.py` from the data table in `tests/Feature/SecurityRailsTest.php`.
Do not edit the lines between the markers by hand. Run the script again.

### Run sheet

1. On the test box, run `php artisan test --filter=SecurityRailsTest --log-junit storage/logs/security-rails.xml`.
2. Run `python3 scripts/ops/security_rails_doc.py --junit storage/logs/security-rails.xml`.
3. The column Result shows passed, failed or skipped for each attempt. A failed row is a defect: report it.
4. Run `python3 -m unittest device-control/test_removable.py` for the device-control row.

Each row is one attempt by a person without the right. The test asserts the refusal and its record.

| Rail | Decides | Guards | Test | Attempt | Refusal | Recorded | Result |
|---|---|---|---|---|---|---|---|
| Roles | App\Http\Middleware\EnsureRole over App\Services\RoleService (ResolvesRoles) | route middleware role:R-xx; no route uses it today, the engine reads the same derived roles | test_role_rail_refuses_a_person_without_the_role | a signed-in person without R-09 posts to a route that needs R-09 | 403 | nothing | not run |
| Node kits | App\Services\Node\NodeKits via App\Http\Middleware\EnforceNodeKits | every path of a kit, for example POST /household | test_kit_rail_refuses_a_page_of_a_kit_that_is_off | a signed-in person makes a household while the household kit is off | 403 with kit household | nothing | not run |
| Audience rings | App\Services\Sharing\Audience::may and ::set | PUT /settings/audience/item and every shared read (notes, calendars, contacts, files) | test_audience_rail_refuses_a_person_who_is_not_the_owner | a person opens the note of another person to the public | 422 and may() stays false | nothing; item_audiences stays empty | not run |
| Credential grants | App\Services\Credentials\CredentialAccess::mayUse and ::open | every use of a stored credential; the /connections/secrets routes | test_credential_rail_refuses_and_records_a_use_without_a_grant | a person without a grant opens and deletes the credential of another person | open() returns null; the delete answers 404 | credential_uses row with outcome refused | not run |
| Organization staff tasks | App\Services\Organizations\OrgDelegationService::mayPerform | share issue, hiring, organization credentials, broadcasts and household acts of an organization | test_org_task_rail_refuses_a_person_without_a_grant | a person who is not the agent and holds no grant asks for the shares task | false | nothing | not run |
| Household acts | App\Services\Household\HouseholdKit::refusal and ::gate | invite, remove, roles, rename, toolkit, preset and rules of a household | test_household_rail_refuses_a_person_who_is_not_a_member | a person who is not a member invites someone into the household | 422 with the head-only sentence | nothing | not run |
| Locked folder | App\Support\LockedArea (checkPin, exclude, hides) and LockedAreaController::unlock | POST /locked-area/unlock; every list and read of a locked item; readers with no session such as the assistant and API keys | test_locked_folder_refuses_a_wrong_pin_and_keeps_a_reader_without_a_session_out | a wrong PIN on the owner session, then a read with no session | 422; the locked note stays out of the list and out of a read with no session | locked_area_pins.failed counts the wrong try; blocked_until is set after too many | not run |
| Assistant tools | App\Services\Assistant\AssistantAccess::call | every tool call of the assistant (AssistantService::runTool) and every store it reads | test_assistant_rail_refuses_and_records_a_tool_of_a_role_not_held | a person with no organization role calls my_organizations | allowed false, reason role-not-held | assistant_refusals row | not run |
| Operator gate (is_operator) | is_operator checks in the handlers and App\Support\DisplaySession::operator | POST /node/kits and every operator write of the setup, map and node pages | test_operator_gate_refuses_a_person_who_is_not_the_operator | a signed-in person who is not the operator switches a kit off | 403 | nothing | not run |
| Operator guard (auth:operator) | the operator session guard | the operator plane, for example POST /api/simworld/halt | test_operator_guard_refuses_a_citizen_session | a signed-in citizen with no operator session halts the simulation | 401 | nothing | not run |
| Display guest mode | App\Http\Middleware\ScopeSharedDisplay with App\Support\DisplaySession | every address except the picker and the guest pages, while a display is in guest mode or locked | test_display_guest_mode_refuses_a_write | a guest on a shared display saves a note | 403 | nothing | not run |
| Screen takeover | App\Services\Display\ScreenGuard::mayTakeScreen | the notifier before it shows a notice in full screen | test_screen_guard_refuses_a_notice_below_top_priority | a notice of normal priority asks to take the screen | false | nothing | not run |
| Box service secret (stream server) | App\Http\Controllers\Broadcast\StreamServerController (X-Broadcast-Secret) | GET /internal/broadcast/jobs and POST /internal/broadcast/auth | test_stream_server_secret_refuses_a_wrong_secret | a caller with a wrong secret asks for the jobs and for a relay sign-in | 403 and 401 | nothing | not run |
| Box service secret (device control) | device-control/device_control.py H._auth (X-Device-Token) | every call to the device-control service on the box | device-control/test_removable.py test_a_call_without_the_token_is_refused | a call with no token and with a wrong token | 401 | nothing; the answer waits half a second | runs outside phpunit |
| Monitor push secret | App\Services\Monitoring\MonitorSources::pushAllowed | POST /api/v1/monitor/{source}/push | test_monitor_push_refuses_a_wrong_secret | a push with a wrong secret | 404, the same answer as an unknown source | nothing | not run |
| Owner-only pages | is_operator in BackupsController; App\Services\Admin\AdminCommands::mayUse for the change lab and the admin commands | POST /node/backups/check and the /node/lab/changes writes | test_owner_only_pages_refuse_a_person_who_is_not_the_owner | a signed-in person who is not the owner starts a backup check and switches the change lab on | 403; no job is queued | nothing | not run |
| Peer signature | App\Http\Middleware\VerifyPeerSignature | every /api/federation write, for example POST /api/federation/join-link | test_peer_signature_refuses_and_records_a_forged_message | a known peer sends a message with a forged signature | 401 | audit chain entry peer.signature_rejected (rejected) | not run |
| API key scope | App\Http\Middleware\AuthenticateApiKey | every /api/v1 route, for example PATCH /api/v1/notes/{id} | test_api_key_scope_refuses_a_write_with_a_read_key | a key with notes:read only changes a note | 403 | nothing | not run |
| District map editor | App\Http\Middleware\EnsureMapEditor | the district map writes under /api/legislatures/{legislature_id} | test_map_editor_rail_refuses_a_person_off_the_board | a signed-in person who is not the operator and holds no board seat makes a map | 403 | nothing | not run |
| Row owner | the own() and owned() loaders of each controller | every route that takes the id of a row, for example PATCH /workspace/api/notes/{id} | test_row_owner_rail_refuses_the_id_of_another_person_row | one person changes and deletes the note of another person by its id | 404 | nothing | not run |

### Write routes open by design

The sweep test fails for any route that changes data (POST, PUT, PATCH, DELETE) with no sign-in, signature or secret middleware, unless the route is in this list. Horizon routes are left to its own gate.

| Route | Kind | Why it is open |
|---|---|---|
| /register | sign-in | registration; the node setting decides if it is open |
| /login | sign-in | password sign-in, throttled |
| /login/verify | sign-in | the second factor step after a right password |
| /login/passkey/options | sign-in | passkey challenge |
| /login/passkey | sign-in | passkey sign-in |
| /reset/{token} | sign-in | reset link; the 48 character token is the guard |
| /operator/login | sign-in | operator sign-in, throttled per name and address |
| /dev/login-as | sign-in | local dev only; DevToolsEnabled; never registered outside the local environment |
| /api/setup/mode | first run | the first question of an empty node; settles once, atomically |
| /api/setup/bootstrap/migrate | first run | open before the founder exists; after that the handler needs the operator |
| /api/setup/bootstrap/create-founder | first run | refused once any account exists |
| /api/setup/personal/purpose | first run | refused once the first run is past this step |
| /api/setup/personal/owner | first run | refused once the node has an owner or any account |
| /api/setup/wizard/step1/detect | first run | reads counts only; writes nothing |
| /locale | public form | the language of a guest session; writes the session only |
| /articles/{slug}/mail | public form | asks for article mail; a confirm mail is sent first |
| /article-mail/{reader}/confirm | public form | confirms article mail from the link in the mail |
| /pay/{button}/checkout | public form | a public pay button |
| /receipt-check | public form | checks a ballot receipt; reads only |
| /pair/enter | public form | a new screen collects its approved pairing; the poll token is the guard |
| /api/v1/devices/pair | public form | a new device asks for a pairing code; a person approves it |
| /api/v1/devices/pair/poll | public form | the device polls with its own secret |
| /api/legislatures/{legislature_id}/population-probe | read by POST | a read-only probe of the draw tool |
| /api/legislatures/{legislature_id}/subdivisions/remainder | read by POST | a read-only probe of the draw tool |
| /api/legislatures/{legislature_id}/split-probe | read by POST | a read-only probe of the draw tool |
| /api/legislatures/{legislature_id}/autoseed-lines/preview | read by POST | a read-only preview of the draw tool |
| /api/legislatures/{legislature_id}/split-balance | read by POST | a read-only balance of a drawn line |
| /pay/notice/{token} | inbound hook | payment notice; the 48 character token names the account |
| /hooks/routines/{secret} | inbound hook | routine hook; the 48 character secret is the guard |
| /api/v1/outside/hook/{token} | inbound hook | telephone provider text; token and provider signature |
| /api/v1/outside/twilio/{token}/{event}/{call?} | inbound hook | Twilio; token and X-Twilio-Signature |
| /api/v1/monitor/{source}/push | inbound hook | monitor push; the secret of the source is the guard |
| /internal/broadcast/auth | inbound hook | the stream server; the shared secret or a push token |
| /api/etl/geodata/pump-kick | inbound hook | the geodata worker; only an active run id advances the pump |
| /api/etl/geodata/chain-kick | inbound hook | the geodata supervisor; a bounded, idempotent kick of a scheduled command |
| /oauth/token | inbound hook | OIDC token; client secret and PKCE |
| /oauth/userinfo | inbound hook | OIDC userinfo; the bearer access token |
| /storage/{path} | framework | the file address of the local disk (serve on); the framework takes a write only with a signed, timed address |
<!-- permission-rails:end -->

### Findings of the permission rails lane (W-0656)

Each finding was read end to end from the route to the code that runs.

- Fixed. `/api/export/jurisdictions` (GET and POST), its list and its download had no sign-in and no
  operator check. A visitor could start an export of any table the export chooser offers (every
  table except a short deny list, so personal tables too), read the archive names from the list
  and download the archive. Now each needs a session (route) and the operator (handler).
- Fixed (second layer). `accept-maps`, `reopen-maps`, `activate-legislature`, `simulate`,
  `finish-activations`, `reset-subtree-boot` and `/building/provision` refused a visitor only in the
  handler. Each route now also needs a session, as the sweep test requires.
- Checked, no defect found. Controller writes that take the id of a row load the row through its
  owner or a rail first (`own()`, `owned()`, `CredentialAccess::manages`, `HomeRooms::mayEdit`,
  `mayManage`, `mayEnd`). The search covered every `DB::table(...)->where('id', ...)` write and
  every find-by-id in `app/Http/Controllers`, outside the civic engine controllers.
- Records nothing on refusal: roles, kits, audience rings, organization staff tasks, household
  acts, the operator gate and guard, display guest mode, screen takeover, the box service secrets,
  owner-only pages, API key scope and the map editor. The table above says where the others record.
