# Packages for a node, and credentials as owned assets (2026-12-09)

## Packages

| Need | Choice | State |
|---|---|---|
| Home devices | Home Assistant | guided setup built |
| Monitoring | Zabbix | guided setup built |
| Outside access | Cloudflare (token, tunnel) | guided setup built |
| Media player and previews | in-house (Kodi is not used) | player and preview tool built |
| Mail | Stalwart proposed. Postfix with Dovecot for people who want each part separate | operator to choose in the rubric |

Mail notes. Postfix with Dovecot is still the usual set of parts, and Mailcow is the common full bundle. Mailcow needs about 4 GB of memory by itself.
Stalwart is one program with SMTP, IMAP, JMAP and spam filtering, and is much smaller. It is younger, and some features are paid.
A home connection often cannot send mail directly, so a relay is likely needed whichever is chosen.
Comparison read: https://ahasend.com/blog/choosing-self-hosted-mail-server-2026-ten-complete-servers-compared

## Credentials as assets (design, not built)

Today a stored secret belongs to one person (`user_secrets`).

```mermaid
flowchart LR
  Owner[Owner: person, organization or community] --> C[Credential]
  C --> G[Grant: who, which use, until when]
  G --> Use[Node uses it for the grantee]
  Use --> Log[Entry the owner can read]
```

- A credential has one owner: a person, an organization or a community.
- Others get a grant to use it, not to read it. The node makes the call for them.
- A grant names the use, has an end date and can be withdrawn.
- For an organization or community, giving a grant follows that body's own rules (a role, or a vote).
- Every use is written to a log the owner can read.
- To decide before building: how the key that opens an organization's credential is held when its officers change, and what happens when a credential must be used on another node.
