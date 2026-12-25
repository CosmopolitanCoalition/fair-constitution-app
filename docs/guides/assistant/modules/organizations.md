# Assistant module: Organizations

Written by `php artisan assistant:module-docs` from the tool list of the assistant (`app/Services/Assistant/ToolCatalog.php`). Do not edit by hand.

Lists the organizations you belong to.

## Set up

1. The tools of this module belong to the organization part of the box and to the personal part of the box, which every box runs. A tool is offered only while the box runs its part.
2. Set up one way to reach the assistant. Each way has its own guide: [the app chat, with speech in the browser](../app.md), [a TV or another large screen](../tv.md), [a room speaker or a satellite](../speaker.md), [the phone channels](../phone.md).
3. Open Settings, then Assistant tools (`/settings/tools`). Each person switches the module, or one tool of it, on or off for their own assistant.
4. The owner of the box can switch the module off for everyone on the box. The head of a household can switch it off for the shared display of the household. A switch only takes away: nobody switches on what an owner above them switched off.

## Tools

### My organizations (`my_organizations`)

- What it does: List the organizations you belong to now.
- Reads: The names of the organizations you are an active member of.
- Writes: Nothing.
- Approval: It reads only. It changes nothing.
- Smallest device level: S2 (a device that speaks and shows what the owner shares).
- Words that start it: "Which organizations am I in", "My organizations".
- State: Partly built.

### Open accounts (`obk_accounts`)

- What it does: Say what your organizations received and paid this year. Give the person's words in text.
- Reads: The open accounts of your organizations: the sums of the year. No name of a payer.
- Writes: Nothing.
- Approval: It reads only. It changes nothing.
- Smallest device level: S2 (a device that speaks and shows what the owner shares).
- Words that start it: "Our accounts", "Our open accounts", "Open accounts", "What did our organization pay", "What did our organization receive", "What did we pay this year", "Running costs", "Our running costs".
- State: Built.

### Write in the open accounts (`obk_write`)

- What it does: Write one cost or one receipt in the open accounts of an organization whose money you manage, or read the costs of its connected services now. A card shows every value. Nothing happens before you approve the card.
- Reads: The names of the organizations whose money you manage.
- Writes: One line in the accounts of the organization, or the costs its connected services report, after you approve it.
- Approval: It asks you first. It acts only after you approve the card.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "Write down a cost", "Write down a receipt", "Write down the cost", "Write a cost", "Write a receipt", "Add a cost", "Add a receipt", "Read our running costs", "Read the running costs".
- State: Built.

## Limits

1. The assistant acts as the person who speaks or types. It reads and changes only what that person may read and change.
2. A tool that is switched off is not offered and does not run.
3. A tool that asks first shows a card with what it will do. Nothing happens before you approve the card.
