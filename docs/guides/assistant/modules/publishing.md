# Assistant module: Decks and outside posts

Written by `php artisan assistant:module-docs` from the tool list of the assistant (`app/Services/Assistant/ToolCatalog.php`). Do not edit by hand.

Builds a deck, drafts outside posts, sets the time of a draft and reads your post queue. It makes only drafts. You approve each post yourself. It also reads your archive, your paid ads and the numbers of your posts.

## Set up

1. The tools of this module belong to the personal part of the box, which every box runs. A tool is offered only while the box runs its part.
2. Set up one way to reach the assistant. Each way has its own guide: [the app chat, with speech in the browser](../app.md), [a TV or another large screen](../tv.md), [a room speaker or a satellite](../speaker.md), [the phone channels](../phone.md).
3. Open Settings, then Assistant tools (`/settings/tools`). Each person switches the module, or one tool of it, on or off for their own assistant.
4. The owner of the box can switch the module off for everyone on the box. The head of a household can switch it off for the shared display of the household. A switch only takes away: nobody switches on what an owner above them switched off.

## Tools

### Build a deck (`ptl_deck`)

- What it does: Build a pitch deck from one of your notes or from a concept, in a project you name, in the project in front, or in a new project named from the concept. Your own model connection writes the first draft; without one the template deck is made. A card shows every value, and the deck is made only after you approve it. The deck is a draft. Nothing leaves this box.
- Reads: The content projects you see and your own notes.
- Writes: One deck in a project you own or manage, and a new project when none is named, after you approve it.
- Approval: It asks you first. It acts only after you approve the card.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "Build a deck", "Make a deck", "Build a pitch deck", "Make a pitch deck", "Draft a deck".
- State: Built.

### Draft outside posts (`ptl_drafts`)

- What it does: Write one draft post for each connected outside account of the owner of a content project, fitted to the rules of each platform, from the title, the description and the transcript. It uses the owner's own model connection; without one it makes one plain text from the title and the description. A card shows every value first. It makes only drafts: no post is approved or sent. You approve each post on the Outside posts page.
- Reads: The content projects you see, their description and transcript, and the names of the outside accounts of the owner.
- Writes: Draft posts in the queue of the owner, after you approve it. Never an approval and never a send.
- Approval: It asks you first. It acts only after you approve the card.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "Draft posts for", "Draft posts", "Write posts for", "Draft the posts", "Draft social posts".
- State: Built.

### Schedule a post (`ptl_schedule`)

- What it does: Set the publish time of one draft post: give the platform, the time in your own time zone and, when there are more drafts, a few words of the post. A card shows every value first. Only the time changes: the post is not approved and not sent, and an approved post loses its approval. You approve it on the Outside posts page.
- Reads: Your open posts and those of your organizations.
- Writes: The publish time of one post, after you approve it.
- Approval: It asks you first. It acts only after you approve the card.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "Schedule the", "Schedule my", "Set the time of the".
- State: Built.

### My post queue (`ptl_queue`)

- What it does: Say what is in your queue of outside posts, and in the queues of your organizations, one sentence for each post: its platform, its first words, its state and its time.
- Reads: Your posts that have not gone yet, and those of your organizations.
- Writes: Nothing.
- Approval: It reads only. It changes nothing.
- Smallest device level: S2 (a device that speaks and shows what the owner shares).
- Words that start it: "What is in my post queue", "My post queue", "Post queue", "My outside posts", "My scheduled posts".
- State: Built.

### Followers (`flc_followers`)

- What it does: Say how many people follow the connected accounts of your organizations, or your own: the number of each account, the day it was read, the change since 30 days, and the total. Give the person's words in text.
- Reads: The kept numbers of followers of your organizations and of your own connections.
- Writes: Nothing.
- Approval: It reads only. It changes nothing.
- Smallest device level: S2 (a device that speaks and shows what the owner shares).
- Words that start it: "How many followers", "How many people follow", "How many subscribers", "How many Discord members", "How many members on Discord", "How many members do we have on", "What is our reach", "Our reach", "My reach", "Follower count".
- State: Built.

### Toolkit requests (`tkr_queue`)

- What it does: Say how many toolkit requests of the sites you edit wait for an answer, are approved and are on their way, and the place and the day of the next ones.
- Reads: The toolkit requests of the sites you edit: the counts, the places and the days. No name and no address.
- Writes: Nothing.
- Approval: It reads only. It changes nothing.
- Smallest device level: S2 (a device that speaks and shows what the owner shares).
- Words that start it: "Toolkit requests", "Show the toolkit requests", "How many toolkit requests", "Who asked for a toolkit", "My toolkit requests".
- State: Built.

### Work on a toolkit request (`tkr_act`)

- What it does: Approve or refuse one toolkit request, order the toolkit from the print service of the site, or mark it as sent or received. Give the action, and in which the name or the place of the person, or nothing for the next one. A card shows the person, the place and, for an order, if it is a real order that costs money. Nothing happens before you approve the card.
- Reads: The toolkit requests of the sites you edit.
- Writes: The state of one request, or one order at the print service of the site, after you approve it.
- Approval: It asks you first. It acts only after you approve the card.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "Approve the toolkit", "Approve the next toolkit", "Refuse the toolkit", "Refuse the next toolkit", "Order the toolkit", "Order the next toolkit", "Mark the toolkit as sent", "Mark the next toolkit as sent", "Mark the toolkit as received", "Mark the next toolkit as received".
- State: Built.

### My post archive (`smm_archive`)

- What it does: Say how many posts your archive holds from each outside service, and read the first words of the newest ones, or of the ones that hold your words. Name an organization to hear its archive.
- Reads: Your archive of posts from other services, and the archives of the organizations you publish for. Never a private message.
- Writes: Nothing.
- Approval: It reads only. It changes nothing.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "What is in my archive", "My post archive", "Search my archive for", "Find in my archive", "My old posts about", "My old posts", "How many posts are in my archive".
- State: Built.

### Numbers of my posts (`smm_figures`)

- What it does: Say how often your newest outside posts were seen, liked, answered and shared, in each place and on this site.
- Reads: The kept numbers of your posts.
- Writes: Nothing.
- Approval: It reads only. It changes nothing.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "How are my posts doing", "How did my posts do", "How did my last post do", "The numbers of my posts", "Numbers of my posts", "How many people saw my post".
- State: Built.

### My paid ads (`smm_ads`)

- What it does: Say where each of your paid ads stands: its state, its total and what it spent.
- Reads: Your paid ads and the ads of the organizations you publish for.
- Writes: Nothing.
- Approval: It reads only. It changes nothing.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "My paid ads", "My ads", "How are my ads doing", "What did my ads cost", "What did my ads spend".
- State: Built.

### My open profile (`smm_profile`)

- What it does: Say the name people on open social networks follow you by, how many follow, and how many ask.
- Reads: Your open profile and the number of its followers.
- Writes: Nothing.
- Approval: It reads only. It changes nothing.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "My open profile", "Who follows my open profile", "What is my open profile", "Who asks to follow me".
- State: Built.

### Rooms of my organizations (`smm_rooms`)

- What it does: Say which rooms your organizations have for you.
- Reads: The names of the rooms you may enter in your organizations.
- Writes: Nothing.
- Approval: It reads only. It changes nothing.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "Rooms of my organization", "The rooms of my organization", "Which rooms does my organization have", "My organization rooms".
- State: Built.

### Post an old post again (`smm_repost`)

- What it does: Make a draft of one post of your archive for each account you name. A card shows the post and the accounts. It makes only drafts: you approve each one on the Outside posts page.
- Reads: Your archive of posts and the names of your connected accounts.
- Writes: Draft posts in your queue, after you approve the card. Never a send.
- Approval: It asks you first. It acts only after you approve the card.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "Repost", "Post again", "Post my old post", "Share my old post again".
- State: Built.

### Start a paid ad (`smm_ad_start`)

- What it does: Start one paid ad that is made at the service and paused. A card shows the ad, the service and the exact total, and the ad starts only after you approve it. The service bills your own ad account.
- Reads: Your paid ads.
- Writes: The start of one ad at the outside service. It costs money.
- Approval: It asks you first. It acts only after you approve the card.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "Start my ad", "Start the ad", "Start my paid ad", "Start the paid ad".
- State: Built.

### Stop a paid ad (`smm_ad_stop`)

- What it does: Stop one paid ad now. Give its name when you have more than one.
- Reads: Your paid ads.
- Writes: The stop of one ad at the outside service. It costs nothing.
- Approval: It makes a change that you can undo.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "Stop my ad", "Stop the ad", "Stop my paid ad", "Stop the paid ad", "Stop my ads".
- State: Built.

## Limits

1. The assistant acts as the person who speaks or types. It reads and changes only what that person may read and change.
2. A tool that is switched off is not offered and does not run.
3. A tool that asks first shows a card with what it will do. Nothing happens before you approve the card.
