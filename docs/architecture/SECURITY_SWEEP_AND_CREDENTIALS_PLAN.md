# Plan: multi-user security sweep, then owned credentials and delegated access

Index of all documents: `docs/README.md`.

## Context

The operator ruled on 2026-12-12 that every outside connection uses one paradigm: a credential belongs to an owner (person, household, organization, community), follows the account to any node, and is used by others only through grants the owner sets. Before that layer is built, sign-in, multi-user access and organization management must be sound, because grants sit on top of them. This plan records what the code does today (read at commit `aab8387c`, which is what Defiant should hold), the defects found, and the build order.

Defiant and Voyager hostnames do not resolve from this PC today. Every finding below is from the repository. Live checks on Defiant are listed under Verification and wait for access.

## Status 2026-12-12

- Phase 1: built, tested and deployed on Defiant (`204b6db3`).
- Phase 2: registration mode built (`2f541120`). Reset link, second factor, sessions list and outside-provider sign-in are open.
- Phase 3: owner, grants, transfer, use log and envelope encryption built, tested and deployed (`e02935de`). The table keeps the name `user_secrets`. Key custody follows the desk recommendation until the operator rules. Open: sync of an owner key to other nodes, second factor before reveal, the delegable organization task.
- Phases 4 and 5: open.

## What the code does today

**Sign-in**
- Email and password on the `web` guard. Throttle 5 per minute per email and IP. Session id regenerates. `app/Http/Controllers/Auth/AuthenticatedSessionController.php`
- A separate `operator` guard for mesh operators. `OperatorSessionController.php`
- TV display sign-in by a signed, single-use, two-minute ticket tied to an API key with scope `kiosk:login`. `KioskEntryController.php`
- Per-user API keys, hashed at rest, scoped, optional expiry. `app/Support/ApiKeys.php`, `AuthenticateApiKey.php`
- Statecraft is an OIDC provider for Matrix only. `routes/oidc.php`

**Data ownership**
- Personal tables are owner-only. Every personal controller fetches the row by `user_id` before it writes. Checked across `app/Http/Controllers/Personal/**`.
- Secrets: `user_secrets`, AES-256-GCM, key derived from `APP_KEY` plus the user id. `app/Support/SecretVault.php`
- Connections: `user_integrations`, one row per person and provider. `app/Services/Integrations/Integrations.php`
- The assistant refuses any store the person does not own. `app/Services/Assistant/AssistantAccess.php`

**Delegation that already exists (reuse these patterns)**
- Organizations: one authority rail, `OrgDelegationService::mayPerform()`, with `org_staff_grants` (organization, grantee, task bucket, status) written by form F-ORG-011.
- Roles are derived from facts, never stored. `app/Services/RoleService.php`, `EnsureRole` middleware.
- Cross-node standing: device keys plus a signed, short-lived attestation of a person's roles. `app/Services/Identity/AttestationService.php`, `ActorIdentityService.php`. `users.home_server_id` names the home node.
- Node-to-node requests are Ed25519 signed. `VerifyPeerSignature.php`
- Invites: `app/Services/Invites/InviteService.php`

**Nesting (as designed in `docs/architecture/NODE_PARADIGM.md`)**
- Four contexts: individual, household, organization, community. A household is an organization type. One box hosts any mix.
- Address is the DNS tree. A person may belong to several households and organizations.
- Built: individual kit, organizations module, community simulation, node profile. Not built: household type, shared stores, consent ledger, DNS.

## Defects found

| # | Finding | Evidence | Severity |
|---|---|---|---|
| 1 | District map endpoints accept writes from a guest. Create, change, delete and activate maps and districts, auto-composite, mass disband, mass halt. No `auth`, no operator check in the handler. | `routes/web.php:694-761`; `LegislatureController.php` holds zero `is_operator` checks | High on a public box |
| 2 | Export halt and export delete accept a guest. | `routes/web.php:640-643`; `JurisdictionController.php:696,714` | Medium |
| 3 | Registration is open to anyone who reaches the URL. The node rulings say the operator onboards each person. | `routes/auth.php`, `RegisteredUserController.php` | High for a household node |
| 4 | A `closed` or `deceased` account can still sign in by password. The API key and kiosk paths check status. The password path does not. | `AuthenticatedSessionController.php` (no status check) | Medium |
| 5 | No password reset screen (CLI command only). No email verification. No second factor or passkey. | `routes/auth.php` comment; `UserResetPasswordCommand.php` | Medium |
| 6 | No sign-in through an outside provider. | No relying-party code exists | Gap |
| 7 | The vault key comes from the box `APP_KEY`. A credential cannot follow the account to another node. A secret has only a person as owner. No grants. No use log. | `SecretVault.php` | Gap (the new paradigm) |
| 8 | No household organization type. | `app/Models/Organization.php:24-32` | Gap |
| 9 | One display holds one person's session. Nothing identifies which household member is speaking or at the screen. | `KioskEntryController.php`, `DeviceController.php:19` | Gap (local multi-user) |
| 10 | `/node/health` shows host data to any signed-in user. | `routes/web.php:171-176` | Low, confirm intent |

## Build order

### Phase 1. Close the holes (no design questions)
- Add `auth` plus an operator check to the district map and export endpoints. Use one shared method, the same line `JurisdictionController` already uses: `abort_unless((bool) $request->user()?->is_operator, 403)`. Read endpoints stay public (standing access policy: a role gates actions, never the page).
- Refuse password sign-in for `closed` and `deceased` accounts, same message as a wrong password.
- Tests: a guest and a non-operator get 401 or 403 on each write route; a closed account cannot sign in.

### Phase 2. Sign-in and onboarding
- Registration mode on the node profile (`NodeProfileService`): `open`, `invite` (default for a new node), `closed`. Invite mode reuses `InviteService`. The demo box keeps `open`.
- Password reset by a one-time operator-issued link first (no mail server needed). Email reset follows the mail server ruling.
- Second factor: TOTP and passkeys (WebAuthn), per person, with recovery codes. Required before a secret is revealed or a grant is created.
- A "signed-in devices" list with sign-out per session.
- Sign-in with an outside provider (generic OpenID Connect relying party, provider list in config, linked to an existing account by the signed-in person). Microsoft is the first provider.

### Phase 3. Owned credentials (the core)
New tables, one migration, real-dated:
- `credentials`: id, `owner_type` (user, organization, community), `owner_id`, provider, kind (oauth, api_key, session), label, sealed payload, key version, expires_at, last_refreshed_at, created_by.
- `credential_grants`: credential_id, grantee type and id (person, or an organization role), `uses` (list of named uses, for example `calendar.read`, `act_as`), expires_at, revoked_at, granted_by.
- `credential_uses`: credential_id, grant_id, actor, use, node, time, outcome. Append-only. The owner reads it.

Rules:
- One rail: `CredentialAccess::mayUse(actor, credential, use)`, modeled on `OrgDelegationService::mayPerform`. Decided at call time. A grant withdrawn between page load and use refuses the call.
- A grant gives use, never the secret. The node makes the call. Reveal stays owner-only, behind the second factor.
- Organization-owned and household-owned credentials: granting follows that body's rule. Start with the organization agent plus an `org_staff_grants` bucket `manage_credentials`.
- Transfer of ownership is a recorded act: new owner accepts, payload is re-sealed under the new owner's key, old grants end.
- Encryption: envelope. Each credential gets its own data key. The data key is wrapped by an owner key. This replaces the `APP_KEY`-plus-user-id derivation. It is the n8n model (one instance key, credentials encrypted at rest, shared by reference) with a per-owner layer added.
- Account-level reach: the wrapped data key syncs to the nodes the owner chose, re-wrapped for each receiving node's public key. Reuse the pattern in `BallotKeyRewrapService` and the signed peer channel. A node the owner did not choose never receives it.
- Migrate `user_secrets` and `user_integrations` rows into `credentials` with owner = the person. `Integrations::load()` and `client()` keep their signatures and read through the new rail, so every existing connection keeps working.

### Phase 4. Provider adapters
- One adapter interface: `authorizeUrl`, `exchange`, `refresh`, `client`, `ping`. Adapters live beside `Integrations.php`.
- A generic OAuth2 adapter (authorization code with PKCE, refresh token kept sealed, refresh before expiry by a scheduled job, device-code flow where a provider offers it).
- Microsoft first (Graph: calendar, contacts, mail). The existing `events/sync` and `contacts/sync` endpoints take its data.
- Setup wizard per adapter through `resources/js/lib/setupRecipes.js`.
- The operator creates the app registrations and test accounts. I build to the point where the person enters credentials.

### Phase 5. Household and local multi-user
- Add `household` as an organization type. Membership and delegation use the existing organization rails. Household presets for delegation come later.
- A display can hold a household session: a person picker on the kiosk, each person unlocking with a PIN or passkey. Voice identification is a later item.

## Decisions for the operator (to go in the rubric, not blocking Phase 1)

1. Registration default for a new node. Desk recommendation: invite only.
2. Key custody. Desk recommendation: node-held envelope keys, so refresh and automation run unattended. The alternative, a key only the person's passphrase opens, stops every background use.
3. Who may grant an organization's credential. Desk recommendation: the agent plus a delegable bucket. A vote can be added per organization later.
4. Second factor: required for everyone, or only for reveal and grant actions. Desk recommendation: the second.

## Critical files

- `routes/web.php`, `app/Http/Controllers/LegislatureController.php`, `JurisdictionController.php` (Phase 1)
- `app/Http/Controllers/Auth/*`, `routes/auth.php`, `app/Services/Node/NodeProfileService.php` (Phase 2)
- `app/Support/SecretVault.php`, `app/Services/Integrations/Integrations.php`, `app/Http/Controllers/Personal/ConnectionsController.php`, `ServicesController.php`, new `app/Services/Credentials/*` (Phases 3 and 4)
- `app/Models/Organization.php`, `app/Services/Organizations/OrgDelegationService.php` (Phase 5)
- `docs/architecture/PACKAGES_AND_CREDENTIALS.md`, `docs/plans/ui/tools/work.json`, `gen_app_rubric.py` (records)

## Verification

- Each phase ships feature tests on the sqlite fixture connection. PHP cannot run on this PC. Tests run on Defiant: `docker compose exec app php vendor/bin/phpunit <file>`.
- Phase 1: `curl -X POST` as a guest against each write route on Defiant returns 401, 403 or 419. Then one signed-in non-operator check.
- Phase 2: sign in, reset, second factor and provider sign-in walked in the operator's Edge, one route at a time, with screenshots.
- Phase 3: tests for owner use, grantee use, refused use after revoke, transfer, and that no response ever carries the secret. Existing `PersonalWorkspaceApiTest` and `ReceptionistApiTest` still pass after the migration.
- Phase 4: the operator connects a test Microsoft account. Calendar events appear and a token refresh is logged in `credential_uses`.
- Live sweep on Defiant once reachable: route list against the guest-write table, the registration mode, the session cookie flags, and the pending receptionist deploy.

## Not in this plan

- Device discovery and device management, Sonos, music, and the remaining assistant items stay in their accepted order after this work.
- The n8n documentation is read at the start of Phase 3 to confirm the envelope design. No n8n code is copied.
