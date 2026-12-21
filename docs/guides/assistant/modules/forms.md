# Assistant module: Forms

Written by `php artisan assistant:module-docs` from the tool list of the assistant (`app/Services/Assistant/ToolCatalog.php`). Do not edit by hand.

Lists the forms your roles allow and files one after you approve it.

## Set up

1. The tools of this module belong to the personal part of the box, which every box runs. A tool is offered only while the box runs its part.
2. Set up one way to reach the assistant. Each way has its own guide: [the app chat, with speech in the browser](../app.md), [a TV or another large screen](../tv.md), [a room speaker or a satellite](../speaker.md), [the phone channels](../phone.md).
3. Open Settings, then Assistant tools (`/settings/tools`). Each person switches the module, or one tool of it, on or off for their own assistant.
4. The owner of the box can switch the module off for everyone on the box. The head of a household can switch it off for the shared display of the household. A switch only takes away: nobody switches on what an owner above them switched off.

## Tools

### Forms I may file (`frm_forms_here`)

- What it does: List the forms your current roles allow. Give place (community, organization, court or personal) to keep the list to what is in front of you.
- Reads: The roles you hold now and the list of forms.
- Writes: Nothing.
- Approval: It reads only. It changes nothing.
- Smallest device level: S2 (a device that speaks and shows what the owner shares).
- Words that start it: "What can I file", "Which forms can I file", "Forms I may file".
- State: Built.

### File a form (`frm_file_form`)

- What it does: File one form in your own name. Give the form id and the field values. It asks for each missing value, shows a card with every value, and files only after you approve. A secret ballot or a key is never filed this way.
- Reads: The field list of the form.
- Writes: One filing in the record, in your name, after you approve it. The form makes the same checks as on its page.
- Approval: It asks you first. It acts only after you approve the card.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "File the form", "File form", "Endorse a candidate", "I want to endorse", "Take back my endorsement".
- State: Built.

## Limits

1. The assistant acts as the person who speaks or types. It reads and changes only what that person may read and change.
2. A tool that is switched off is not offered and does not run.
3. A tool that asks first shows a card with what it will do. Nothing happens before you approve the card.
