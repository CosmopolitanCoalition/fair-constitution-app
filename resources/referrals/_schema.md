# Sign-up credits

Some outside services pay a person or an organization when a new user signs up through a special link.
These two files say which services do that and who gets the credit when nobody chose.
The one class that makes a sign-up link is `app/Services/Integrations/SignupCredits.php`. It reads the files through `SignupProgrammes.php`.
This is not the invitation of members (`OrgReferrals`). That is another thing.

## For a fork: replace `codes.json`

Your copy of the software needs one change only: `codes.json`.

1. Write the name of your organization in `receiver`.
2. Join the programme of a service yourself. Read its terms. Accept them yourself.
3. Write your public code in `codes`, by the id of the service. Write the code only. Do not write the whole link.
4. Leave a code empty (`""`) when you have none. The person then gets the plain link.
5. Run `php artisan test tests/Feature/SignupCreditsTest.php`. It names each fault of the two files.

A code in this file is public. It is no password. Never put a key or a password here.

## Codes with no changed file

- The owner of a box adds codes and sets a default on the page Settings, Sign-up credits.
- An officer adds the codes of an organization on its page, under Accounts and payments. The members can choose it at once. Everybody else can when the owner of the box allows it.
- The choice a person saved stands first. Then the default of the box. The default of `codes.json` is the last one. "Nobody" is always in the list.

## `programmes.json`

One entry for each service. The key is the id of its guide file in `resources/guides/connect`.

| Part | What it is |
|---|---|
| `name` | The name of the service, as a person knows it. |
| `signup` | The plain sign-up address. It pays nobody. |
| `hosts` | The host names a sign-up link may go to. Every link is checked against this list. |
| `link` | The link with a credit. `{code}` stands where the code goes. Null when the format is not known. |
| `code` | The form of a code, as a pattern. Null when there is no `link`. |
| `code_where` | Where the receiver finds the code. English text. |
| `new_user` | What the new user gets, or null. The text stands after "You get". |
| `receiver` | What the receiver gets, or null. |
| `price_same` | True only when the terms say that the price of the new user does not change. The page then says so. |
| `terms` | The address of the terms, or null when there is no programme. |
| `checked` | The day a person last read the terms. |
| `state` | See below. |

The states:

- `open`: each user of the service can have a code.
- `needs_approval`: the service must accept the receiver first. Fill `link` and `code` when it did and the format is known.
- `listed_domains`: the link may stand only on web addresses the service has in a list. A box has its own address, so the app gives the plain link.
- `none`: the app knows no programme that fits. The app gives the plain link.

## What the app does not do

- It counts no click and no sign-up. It tells the receiver nothing.
- It takes no whole address from a person, only a code.
- It never hides who is paid. The words stand beside the button.
