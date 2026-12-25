# Assistant module: Documents to sign

Written by `php artisan assistant:module-docs` from the tool list of the assistant (`app/Services/Assistant/ToolCatalog.php`). Do not edit by hand.

Says which documents wait for your signature, and sends, confirms or cancels one after you approve it. You sign by your own hand in the signing program.

## Set up

1. The tools of this module belong to the personal part of the box, which every box runs. A tool is offered only while the box runs its part.
2. Set up one way to reach the assistant. Each way has its own guide: [the app chat, with speech in the browser](../app.md), [a TV or another large screen](../tv.md), [a room speaker or a satellite](../speaker.md), [the phone channels](../phone.md).
3. Open Settings, then Assistant tools (`/settings/tools`). Each person switches the module, or one tool of it, on or off for their own assistant.
4. The owner of the box can switch the module off for everyone on the box. The head of a household can switch it off for the shared display of the household. A switch only takes away: nobody switches on what an owner above them switched off.

## Tools

### Documents to sign (`sgr_list`)

- What it does: Say which documents wait for the signature of the person, which signed ones wait for the confirmation, and how many people signed the ones that are out.
- Reads: The documents you sign or sent, and who signed them.
- Writes: Nothing.
- Approval: It reads only. It changes nothing.
- Smallest device level: S2 (a device that speaks and shows what the owner shares).
- Words that start it: "Which documents wait for my signature", "What documents do I have to sign", "Do I have something to sign", "My documents to sign", "Who has not signed yet", "Has everybody signed".
- State: Built.

### Send for signature (`sgr_send`)

- What it does: Send an agreement, a contract or a document of an organization for signature by phone. Give the title of the document. For a document of an organization give the full names of the members who sign it in people. A card shows the document, and it goes out only after you approve it.
- Reads: The titles of the documents you can send, and the names of the members of the organization.
- Writes: One request at the signing program, after you approve it.
- Approval: It asks you first. It acts only after you approve the card.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "Send for signature", "Send the agreement for signature", "Send my agreement for signature", "Send the contract for signature", "Send the document for signature", "Send it for signature".
- State: Built.

### Confirm my signature (`sgr_confirm`)

- What it does: Confirm in the app the signature the person made in the signing program. Give the title of the document. The signature counts then. A card shows the document first.
- Reads: The documents you signed.
- Writes: Your signature on the agreement or the contract, in the record, after you approve it.
- Approval: It asks you first. It acts only after you approve the card.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "Confirm my signature", "Confirm the signature", "I confirm my signature".
- State: Built.

### Cancel a signature request (`sgr_cancel`)

- What it does: Cancel a document that is out for signature. Give the title of the document. The signing links stop working. A card shows the document first.
- Reads: The documents you can cancel.
- Writes: The end of one request, after you approve it.
- Approval: It asks you first. It acts only after you approve the card.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "Cancel the signature request", "Cancel the document for signature", "Take back the document for signature".
- State: Built.

## Limits

1. The assistant acts as the person who speaks or types. It reads and changes only what that person may read and change.
2. A tool that is switched off is not offered and does not run.
3. A tool that asks first shows a card with what it will do. Nothing happens before you approve the card.
