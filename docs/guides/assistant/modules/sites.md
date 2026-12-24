# Assistant module: Websites

Written by `php artisan assistant:module-docs` from the tool list of the assistant (`app/Services/Assistant/ToolCatalog.php`). Do not edit by hand.

Says how your sites, their imports and their moves are, and makes the file that moves a site to another box after you approve it.

## Set up

1. The tools of this module belong to the personal part of the box, which every box runs. A tool is offered only while the box runs its part.
2. Set up one way to reach the assistant. Each way has its own guide: [the app chat, with speech in the browser](../app.md), [a TV or another large screen](../tv.md), [a room speaker or a satellite](../speaker.md), [the phone channels](../phone.md).
3. Open Settings, then Assistant tools (`/settings/tools`). Each person switches the module, or one tool of it, on or off for their own assistant.
4. The owner of the box can switch the module off for everyone on the box. The head of a household can switch it off for the shared display of the household. A switch only takes away: nobody switches on what an owner above them switched off.

## Tools

### My websites (`sit_status`)

- What it does: Say which of your sites are public or a draft, and how far an import or a move of a site is.
- Reads: The sites you edit, and your imports and moves of sites.
- Writes: Nothing.
- Approval: It reads only. It changes nothing.
- Smallest device level: S2 (a device that speaks and shows what the owner shares).
- Words that start it: "How is my site", "How are my sites", "How is my website", "How are my websites", "My websites", "How is the site import", "How far is the site import", "How is the move of my site", "How far is the move of my site", "Is my site public", "Is my website public".
- State: Built.

### Move a site to another box (`sit_move`)

- What it does: Make the file that moves one of your sites to another box. Give the name of the site. The file holds no key and no answer of a form. A card shows the site, and the file is made only after you approve it.
- Reads: The pages, pictures, products and settings of the site you name.
- Writes: One file on this box, after you approve the card. The site stays as it is.
- Approval: It asks you first. It acts only after you approve the card.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "Make the file to move my site", "Make the file to move my website", "Pack my site for another box", "Pack my website for another box", "Pack the site", "Pack the website".
- State: Built.

## Limits

1. The assistant acts as the person who speaks or types. It reads and changes only what that person may read and change.
2. A tool that is switched off is not offered and does not run.
3. A tool that asks first shows a card with what it will do. Nothing happens before you approve the card.
