# The guide files

One file for each service: `resources/guides/connect/<service_id>.json`.
The loader is `app/Services/Integrations/ConnectGuides.php`. The page is `resources/js/Components/Connect/ConnectGuide.vue`.
`facebook.json` is the complete reference file.
The test `tests/Feature/ConnectGuidesTest.php` checks every file. It names each fault.

## The service id

- The id of a connector file in `resources/connectors`, or the id of a built-in service (`Integrations::catalog`).
- For an account of an organization with a key: the id in `OrgKeyServices`. Example: `mastodon_token`.
- The person and the organization use the same file.

## The parts

| Part | What it is |
|---|---|
| `service` | The service id. It is the same as the file name. |
| `ask` | Only for a service that is used in two ways. The first question. See below. |
| `need` | A list of texts. What the person must have before the start. |
| `signup` | Only for a service with a known sign-up page. `{ "text": "..." }`: the words of the step "I have no account yet". It holds no link. The address, and who can get a credit for it, stand in `resources/referrals/programmes.json` under the same service id. See `resources/referrals/_schema.md`. |
| `provider_steps` | A list of steps at the provider, in order. |
| `fields` | One entry for each value the person brings back. The key is the field key of the connector, or `secret` for its key. |
| `choose` | A list of choices the page reads from the service. The person picks a name. Set `optional` to true for a choice the service works without. `only` keeps the things of one kind: `{ "path": "*.type", "is": [0, 5] }`. |
| `test` | `ok`: the sentence for a success. `errors`: a list of reasons with their fix. |
| `done` | A list of texts. What the person can do now. |
| `done_links` | A list of links in this app. |
| `organization` | `offered`: true or false. `note`: what is different for an organization, or null. |

### The first question (`ask`)

`{ "field": "post_as", "prompt": "...", "options": [{ "value": "page", "label": "...", "text": "...", "need": [...], "done": [...] }] }`

- Use it when the answer changes the app or the permissions. `linkedin.json` is the example.
- `field` is a setting of the service. The values are the ways in `oauth.modes` of the connector file. The first option is the way with no `modes` entry. `oauth.modes.first` names it. Any other word is refused at the save.
- `need` and `done` of the option stand before the common texts.
- A provider step or a choice with `"for": "page"` shows only for that answer.
- Another answer later means another app. The guide then asks for the values and the sign-in again.

### A provider step

`{ "text": "...", "link": "https://..." or null, "link_label": "..." or null, "copy": ... or null, "save": [...] }`

- One instruction for each step.
- `link` opens in a new tab. Use the exact page of the provider. A link needs a `link_label`.
- `copy` gives the person a Copy button. The value is one of these words, or a literal text to copy:
  - `redirect_uri`: the return address of this box for the service. A service with a sign-in needs one step with it.
  - `webhook_url`: the address the provider sends messages to. `texts`, `stripe`, `paypal` and `btcpay` have one. When the box has no address yet, the page says so.
  - `scopes`: the permissions of the sign-in, as the connector file has them.

- `save` splits the guide in two parts. Leave it out when the person brings all values back at one time.
  - Put it on the step that sends the person back to Statecraft. Its value is the list of the fields that the person saves there. Example: `"save": ["key"]`.
  - The page then shows: the steps up to this one, the box of each named field, the steps after it, and the boxes of the other fields.
  - Use it when the provider needs a value that this box makes at the save. The step with that value comes after the split.
  - One guide has one split at most. Steps and fields must come after it.
  - The page of the service must be able to save a part of the fields. Now `PaymentAccounts` can.

### A field

`{ "label": "...", "where": "...", "link": "https://..." or null }`

- `label` is the word of the provider. Example: Meta says "App ID".
- `where` says where the provider shows the value. The page shows it below the box.
- Every setting of the service needs an entry in `fields` or in `choose`.
- A service with a key needs `secret`.

### A choice

`{ "field": "...", "action": "...", "id": "...", "name": "...", "prompt": "...", "fallback_where": "...", "fallback_link": "https://..." or null }`

- `field` is the setting that keeps the chosen id. A field that is no setting is kept for the next choices only. Example: the server of a Discord channel.
- `action` is a GET action of the connector file. An action marked `internal` is refused. The built-in services have these actions: `texts` has `my_numbers`, `cloudflare` has `my_domains`, `home_assistant` has `players`.
- `names` reads the name of each thing with one more call, for a list that holds only numbers: `{ "action": "page", "param": "page_id", "name": "localizedName" }`. `cut` keeps the part after the last colon. `a|b` in `id` reads the first path that is there.
- `id` and `name` are paths in the answer of the service. Points separate the parts. `*` walks a list. Example: `data.*.id`. For a list at the top, use `*.id`.
- A parameter of the action is filled from the settings and from the choices before it, by the same key.
- `fallback_where` says where the provider shows the id. The person can type it there when the list does not work.
- A required setting of the service stays in `fields`, because the service cannot be saved without it.

### A reason in `test.errors`

`{ "match": "...", "say": "..." }`

- `match` is a part of the words of the provider, or its code. Capitals do not matter. A code of digits must stand alone.
- The first match counts. Put the exact words before the codes.
- `say` gives the plain reason and the fix.
- The same list serves the test and the lists of the choices.

## The texts

- Every text is English. Short sentences. One idea in each. No long dash.
- After a change run `php scripts/i18n/server_text.php --write`, then `node scripts/i18n/awaiting.mjs`.
- No key, no real id and no name of a person in a file.
- A new service also needs its spoken words in `ConnectGuides::SPOKEN`. A key service of an organization needs them too.
- A guide of a thing with a page of its own (`stripe`, `paypal`, `btcpay`, `mollie`, `simplefin`, `enablebanking`, `coinbase`, `kraken`, `mail_imap`, `mail_smtp`) stands in `ConnectGuidesTest::ELSEWHERE`, with its values.
- Take the service out of `ConnectGuidesTest::OWED` when its file is there.

## An outside money connection

A provider of money (`stripe`, `paypal`, `btcpay`, `mollie`, `simplefin`, `enablebanking`, `coinbase`, `kraken`) is no connector file. It needs these things:

1. One adapter class in `app/Services/Payments/Providers`. `PaymentProvider` takes payments. `ReadProvider` reads balances and transactions. A provider that can say what a key may do also has `KeyRights`: a key with too many rights is refused.
2. One line in `config/money.php`.
3. One guide file here. Its `fields` are the boxes of the form, as `PaymentProviders::fields` gives them: `server`, `client_id`, `mode`, `key`, `signing`.
4. Its spoken words in `spoken_words_connect_services` (`resources/js/i18n/locales/en/c_spoken.json`), and its values in `ConnectGuidesTest::ELSEWHERE`.

The rule is in `MoneyRule`: no adapter sends, withdraws, trades or converts. An adapter names every call it makes in `calls()` and makes it with `MoneyCalls::client()`. `tests/Feature/MoneyRuleTest.php` checks every line of the list.

A reader has two more shapes. `ReadsAtOnce` gives the accounts and their transactions in one answer. `ApprovedAtBank` needs an approval of the person at each bank: its guide copies `redirect_uri`, and the person chooses the bank on the page `/connections/outside-money`. `App\Services\Payments\Outside\OutsideMoney` keeps what a reader gives and says when the next read is.

A webhook address and a second part (`save`) are only for a provider that signs its notices.
