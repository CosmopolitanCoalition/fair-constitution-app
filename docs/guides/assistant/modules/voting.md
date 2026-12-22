# Assistant module: Voting

Written by `php artisan assistant:module-docs` from the tool list of the assistant (`app/Services/Assistant/ToolCatalog.php`). Do not edit by hand.

Carries your choices to a ballot. Nothing is cast before you approve the ballot card.

## Set up

1. The tools of this module belong to the personal part of the box, which every box runs. A tool is offered only while the box runs its part.
2. Set up one way to reach the assistant. Each way has its own guide: [the app chat, with speech in the browser](../app.md), [a TV or another large screen](../tv.md), [a room speaker or a satellite](../speaker.md), [the phone channels](../phone.md).
3. Open Settings, then Assistant tools (`/settings/tools`). Each person switches the module, or one tool of it, on or off for their own assistant.
4. The owner of the box can switch the module off for everyone on the box. The head of a household can switch it off for the shared display of the household. A switch only takes away: nobody switches on what an owner above them switched off.

## Tools

### Cast my ballot (`blt_cast_ballot`)

- What it does: Prepare your ranked ballot for a race that is open to you. Give the names in your order of choice. You see the race and the full ranking on a ballot card, and the ballot is cast only after you approve that card.
- Reads: The races open to you and the names on the ballot.
- Writes: One ballot, cast as you, after you approve the ballot card. Your ranking is kept only under a seal on that card and is destroyed when the card is approved, refused or ten minutes old.
- Approval: It makes a change that you can undo.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "Cast my ballot", "Rank my ballot", "Mark my ballot", "Fill in my ballot", "I want to vote", "Vote in the election", "Open my ballot", "Bring up my ballot".
- State: Built.

### Approve on the open ballot (`blt_ballot_approve`)

- What it does: Prepare your approvals for the open ballot, the first phase of an election. Give the names you approve. You see the race and every name on a card, and the approvals are recorded only after you approve that card.
- Reads: The races open to you and the names on the open ballot.
- Writes: Your approvals, recorded as you, after you approve the card. Your choices are kept only under a seal on that card and are destroyed when the card is approved, refused or ten minutes old.
- Approval: It makes a change that you can undo.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "On the open ballot approve", "Open ballot approve", "Approve on the open ballot".
- State: Built.

### Cast my referendum ballot (`blt_referendum_vote`)

- What it does: Prepare your yes or no ballot for a referendum question that is open to you. You see the question and your choice on a ballot card, and the ballot is cast only after you approve that card.
- Reads: The referendum questions open to you.
- Writes: One referendum ballot, cast as you, after you approve the ballot card. Your choice is kept only under a seal on that card and is destroyed when the card is approved, refused or ten minutes old.
- Approval: It makes a change that you can undo.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "Vote yes on the referendum", "Vote no on the referendum", "Cast my referendum ballot", "On the referendum vote", "Vote on the referendum", "Open my referendum ballot", "Vote on the measure", "Approve the measure".
- State: Built.

### Cast my board chair ballot (`blt_board_chair_vote`)

- What it does: Prepare your ranked ballot for the chair of a board where you hold a seat. Give the names in your order of choice. You see the board and the full ranking on a ballot card, and the ballot is cast only after you approve that card. A board vote is public: your ranking is published with your name after the cast.
- Reads: The board chair ballots open to your seats and the names of the seated members.
- Writes: One board chair ballot, cast as you, after you approve the ballot card. Until then your ranking is kept only under a seal on that card. It is destroyed when the card is approved, refused or ten minutes old.
- Approval: It makes a change that you can undo.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "Cast my board chair ballot", "Rank the board chair", "Cast my chair ballot", "Vote for the board chair", "Vote for the chair of the board", "Open my board chair ballot", "On the board chair ballot rank".
- State: Built.

## Limits

1. The assistant acts as the person who speaks or types. It reads and changes only what that person may read and change.
2. A tool that is switched off is not offered and does not run.
3. A tool that asks first shows a card with what it will do. Nothing happens before you approve the card.
