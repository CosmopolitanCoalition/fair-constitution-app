# Assistant module: Outside money

Written by `php artisan assistant:module-docs` from the tool list of the assistant (`app/Services/Assistant/ToolCatalog.php`). Do not edit by hand.

Reads the balances and transactions of the banks and exchanges you connected. It never moves money.

## Set up

1. The tools of this module belong to the personal part of the box, which every box runs. A tool is offered only while the box runs its part.
2. Set up one way to reach the assistant. Each way has its own guide: [the app chat, with speech in the browser](../app.md), [a TV or another large screen](../tv.md), [a room speaker or a satellite](../speaker.md), [the phone channels](../phone.md).
3. Open Settings, then Assistant tools (`/settings/tools`). Each person switches the module, or one tool of it, on or off for their own assistant.
4. The owner of the box can switch the module off for everyone on the box. The head of a household can switch it off for the shared display of the household. A switch only takes away: nobody switches on what an owner above them switched off.

## Tools

### My bank balances (`omy_read`)

- What it does: Read the balances and the last transactions of the banks and exchanges the person connected. It can move no money. Give the person's words in text. When they name a household or an organization, its accounts are read.
- Reads: The balances and transactions this box keeps of your outside accounts, and of a household or an organization whose money you manage.
- Writes: Nothing.
- Approval: It reads only. It changes nothing.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "My bank balances", "My bank balance", "What is my bank balance", "What are my bank balances", "My bank accounts", "How much money is in the bank", "How much is in my bank account", "My bank transactions", "What are my last bank transactions", "Read my bank transactions", "My outside money", "My exchange balance", "What is my exchange balance", "My crypto balance", "What is my crypto balance", "How much crypto do I have".
- State: Built.

## Limits

1. The assistant acts as the person who speaks or types. It reads and changes only what that person may read and change.
2. A tool that is switched off is not offered and does not run.
3. A tool that asks first shows a card with what it will do. Nothing happens before you approve the card.
