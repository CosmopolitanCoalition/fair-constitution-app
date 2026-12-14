# Security run

The security run is the operator's step. Each lane writes one section. The tests named in each
section run on the sqlite fixture connection and never reach the network.

## Data at rest and restore

Lane sec-rest, rubric row W-0660. Test: `tests/Feature/SecurityAtRestTest.php`.

### What is stored, and how

The forms:

- **envelope**: `CredentialVault`. A node key made from `APP_KEY` wraps one key per owner. The
  owner key wraps one data key per row. The data key seals the value with AES-256-GCM.
- **vault**: `SecretVault` ("v1."). AES-256-GCM with a key made from `APP_KEY` and the row's id.
- **crypt**: Laravel `Crypt`, under `APP_KEY`.
- **kek**: wrapped by a key that its own service makes from `APP_KEY`.
- **sha256** and **bcrypt**: one-way hashes. The value is only checked, never read back.
- **plain**: clear text. The reason is in the last column.

| Table | Column | Form | What it holds |
|---|---|---|---|
| user_secrets | ciphertext, wrapped_key | envelope | tokens, keys, app passwords, stream keys, hook and payment secrets, certificate keys |
| user_secrets | hint | plain | last 4 characters of a value of 12 or more, so the owner can tell keys apart |
| credential_owner_keys | wrapped_key | envelope | each owner key, under the node key |
| assistant_memories | ciphertext | envelope | what the assistant keeps of a person |
| voice_prints | ciphertext | envelope | a voice print |
| web_push_keys | sealed_key | envelope | the push signing key (older rows: private_key under crypt) |
| web_push_subscriptions | subscription | crypt | a device push address |
| user_two_factor | secret_encrypted | crypt | the second-factor seed |
| user_two_factor | recovery_codes | sha256 | each recovery code |
| api_keys | key_hash | sha256 | personal API keys and device keys |
| device_pairings | code_hash, poll_hash | sha256 | the pairing code and the device poll secret |
| account_reset_links | token_hash | sha256 | a reset link |
| room_broadcasts | sealed_addresses | crypt | stream addresses with their keys |
| room_broadcasts | push_token_hash | sha256 | a stream push token |
| users | password | bcrypt | the sign-in password |
| display_pins, locked_area_pins | pin_hash | bcrypt | the display PIN and the locked-area PIN |
| users | remember_token | plain | the framework token; the cookie that carries it is encrypted with APP_KEY |
| personal_drafts | sealed | vault | unsent draft text |
| dm_messages | body_sealed | vault | a direct message |
| dm_reports | copy_sealed | vault | the copy of a reported message |
| message_translations | translated_sealed | vault | a translated message |
| assistant_approvals | sealed | kek | a ballot choice waiting for the person |
| elections | ballot_key_wrapped | kek | the ballot wrap key of an election |
| instance_settings | private_key_encrypted | crypt | the node signing key |
| oidc_signing_keys | private_pem_encrypted | crypt | the sign-in signing key |
| article_mail_readers | email | crypt | a reader address (email_hash is the lookup) |
| outside_channels | hook_token | plain | part of a webhook address; the signing secret is the guard |
| payment_connections | notice_token | plain | part of a notice address; the provider signature is the guard |
| sites | verify_token | plain | published in DNS by design |
| personal_notes | body | plain | note text; a locked note is a read gate, not sealed at rest |
| matrix_identities | device_master_key | plain | no code writes this column |

A refused filing keeps no secret and no private text in its audit row. Secret names are dropped.
Private text is kept as its SHA-256 digest and its length (`App\Domain\Engine\RefusedPayload`).

### Backups

- `backup:people` writes the rows of real people. Each table file is sealed with AES-256-GCM in
  frames of 1 MB, and the list of files (`manifest.json`) is signed. A changed byte, a cut file, a
  file moved from another table or another backup, or a changed list is refused before any row is
  written. Households and the owner keys of real people are in this backup, so a restored
  credential opens.
- The key is `BACKUP_SEAL_KEY` when it is set, else the `APP_KEY` of the box that made the backup.
  The backup holds only a short key id. The key is never in the backup folder.
- `backup:database`, `backup:files` and `backup:matrix` are not sealed yet. Keep them on an
  encrypted disk or an encrypted bucket. `backup:database` includes `user_secrets` and
  `credential_owner_keys`, which stay sealed under `APP_KEY` inside it.
- After `security:rotate-app-key`, a people backup made before the rotation opens only with the
  old key, unless `BACKUP_SEAL_KEY` was set. Keep the old key with those backups until they age out.

### The key

Keep one copy of the key apart from the backups: on paper, or in a password manager. Without it a
sealed backup cannot be restored, and the sealed columns above cannot be read. Read the key on
the box with `grep -E '^(APP_KEY|BACKUP_SEAL_KEY)=' .env`. Do not put it in the backup target.

### Restore drill on a blank machine

The operator runs these steps. Nothing here runs by itself.

1. On the running box, make a fresh backup and check it:
   `php artisan backup:people` (it ends with "Check passed").
   Note the folder it names, the number of people, and the row count of each table.
2. Copy that folder to the blank machine. Copy the file backup too when the drill covers files
   (`backup:files`, newest folder under the backup root).
3. On the blank machine, install the app from the repository and start the stack.
4. Put the old key into the new `.env` before the first run: the `APP_KEY` line of the old box,
   and the `BACKUP_SEAL_KEY` line when the old box had one. Then
   `php artisan config:clear` and `php artisan migrate`.
5. Check the backup with no write: `php artisan backup:restore-people --from=<folder> --into=drill --drop`.
   Every table line must show the same count in the backup and in the scratch place.
6. Negative check: run the same command once with `--ask-key` and type a wrong key. It must refuse.
7. Write the rows: `php artisan backup:restore-people --from=<folder> --live`.
   It ends with "Restore done".
8. Prove every row is there: run `php artisan backup:restore-people --from=<folder> --live --missing-only`.
   Every table must show 0 written.
9. Files: `php artisan backup:restore-files --from=<files folder> --into=<empty scratch folder> --keep`,
   then copy the scratch folder into the storage folder of the new box.
10. Sign in as a real person. Check: the household page lists the same members, a stored
    credential reveals with the password, the second factor asks for a code, notes and tasks are there.
11. Record the date, the backup folder name, the counts of step 1 and step 8, and any refusal, in
    the W-0660 row.
