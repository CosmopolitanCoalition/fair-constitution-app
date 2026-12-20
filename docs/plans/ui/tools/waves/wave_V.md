# Wave V

64 rows in 10 lanes. Goal: close at least 55. No wave starts before the operator orders it.

Source of the rows: `work.json` (fields `wave` and `lane`). This file is made from it.

## Rules for every lane

1. Build only the rows of the lane, in the order given. Add no row to the list.
2. A row is closed only when its done-when text is met and the proof (test name, file and line) is written in the row.
3. A row that is not finished stays open in its own row, with one line that says what is left.
4. A fault found in new code is repaired in the same lane, in the same wave.
5. A choice that belongs to the operator is not made by the lane. The row stays open and the lane reports the choice to the desk.
6. Map data, geometry, districting and the seat law are not changed. No constitutional test is weakened. The two file lists in tests/Feature/BallotSecrecyPinsTest.php are not widened.
7. No password, key or token is written in the code, a test or a message. A key field is never type=password.
8. New text for a person goes through the translation catalogue (English only in this wave).
9. The lane runs its own tests. It does not run the full PHP suite, the PostgreSQL-only pins or the simulation.
10. The lane works in its own work folder on its own branch and touches only the files of its area. A change needed in another area is reported to the desk.
11. The lane ends with a report: rows closed with proof, rows left open with what is left, tests run with their result.

## Desk steps

1. Read the usage figures. Update the Status tab on every box.
2. Start one builder for each lane in its own work folder, then one reviewer for each lane.
3. Join the lane branches on main in the order of this file. Run the wave-close test set.
4. Update the five boxes with a full update. Look at the changed pages in the browser and on the box display.
5. Close rows on proof only. Report rows closed against the goal, rows left open, and usage spent.

## Lane 1: Guided flows

Branch `build/zv-flows`. 8 rows.

### 1. W-0881 Judge nomination guide: the committee path, and a real proposal test

Size: M.

Done when: the practice of nominate-judge shows the committee path (F-LEG-038 designation, then a proposal in the committee); a test shows a seated member propose a real nominee through the flow and the authorisation vote open.

### 2. W-0882 Emergency powers practice: show the power end at its date

Size: M.

Done when: the practice of emergency-powers moves to the end date of a power that was not renewed and the step shows the power as ended; a test pins it.

### 3. W-0885 Advocate guide: registration, client filing and brief steps, and a real motion test

Size: M.

Done when: a test shows a registered advocate with the training passed file a real motion through advocate-first-case; the guide has steps for advocate registration (F-IND-015), a case filing for a client (F-ADV-001) and a brief (F-ADV-004).

### 4. W-0886 Judge: the Art. IV §5 challenge and the judicial remedy

Size: L.

Done when: the practice run ends with a judicial_remedy law version beside the original.

### 5. W-0888 Union or disintermediation vote

Size: M.

Done when: the practice run shows both constituent chambers agreeing.

### 6. W-0889 Live flow sync: each participant has a guided view of one real event

Size: L.

Done when: two signed-in members and the speaker each see their own next step for the same sitting, and a recognition by the speaker changes the member screens within one poll.

### 7. W-0890 Live sitting: member hand and clerk views that follow the floor

Size: L.

Done when: in one real sitting the Speaker, a member and a clerk each see their own next step; the member can raise a hand and sees the recognition within one poll; the clerk view drafts the minutes.

### 8. W-0891 Live hearing: the witness screen changes when the judge calls the stand

Size: L.

Done when: in a real hearing a judge puts a person on the stand from the hearing guide, and that person's open witness guide shows the stand view within one poll; a test pins it.

## Lane 2: Every device and voice acts

Branch `build/zv-devices`. 8 rows.

### 1. W-0923 Phone as remote and keyboard for a TV

Size: M.

Done when: A remote page on the phone sends key and text acts to a chosen paired screen of the same person; the TV runs them through tvInput; a test pins the act kinds and the owner check.

### 2. W-0924 The remote's voice key starts the assistant

Size: S.

Done when: A voice or assistant key of the remote (and a long press of Enter where none exists) opens the drawer listening; tested with synthetic key events.

### 3. W-0926 Glance cards on the car home

Size: S.

Done when: The car home shows next event (with its place opened in the navigation link), unread messages count and the next civic deadline as large cards, each also readable by voice.

### 4. W-0928 Connection state and failed sends in the frame

Size: S.

Done when: The frame shows a plain 'no connection' line when offline; a failed send keeps the form values and offers Try again; tested by stubbing a network failure.

### 5. W-0929 Frame keyboard shortcuts

Size: S.

Done when: Documented shortcuts open the assistant, move between the five spaces and focus search; they are off inside text fields and listed on a help card; a test pins them.

### 6. W-0930 Frame search across pages and items

Size: M.

Done when: A search field in the frame finds registry pages and the person's readable items (bills, cases, organizations, places); it works with keyboard, the TV keyboard and a spoken 'search for'.

### 7. W-0931 District editing by list for keyboard, touch and TV

Size: L.

Done when: A list editor moves a child place from one district to another with buttons and keys, shows the seat effect, and files through the same server checks; it shows on desktop, tablet and TV.

### 8. W-0932 Name the district map for screen readers

Size: S.

Done when: Both map containers carry a role and a label that names the place and the map; an axe check of both pages passes for the map region.

## Lane 3: Courts, legislature and public finance

Branch `build/zv-civic`. 6 rows.

### 1. W-0696 Let an institution add, name and arrange its own standing rooms

Size: M.

Done when: A court clerk or legislature officer opens the institution page, adds a second courtroom or a committee room with a name and category, and reorders the rooms. /rooms lists the new room under that institution. A person without that role cannot add a room.

### 2. W-0697 Organization setting: board and group meetings public or private

Size: S.

Done when: An organization officer sets 'Meetings are public' in the organization settings. A signed-out visitor can then open the board room and its record. When the officer sets it back to private, the visitor is refused and members still enter.

### 3. W-0699 Organizations and households decide motions and hold recorded meetings with the existing engines

Size: M.

Done when: A member of an organization proposes a motion. Members vote under the organization's decision rule (majority, supermajority or unanimity). The result and the vote are recorded on the organization page. The same works for a household. A recorded meeting with an agenda can be held without a constitutional clock.

### 4. W-0705 Translate public records into the reader's chosen languages, or remove the promise

Size: M.

Done when: Publish a public record in English on a node with two languages enabled. Within one sweep the record shows in the second language for a reader who chose it, with a 'machine translated' or 'reviewed' mark. If the operator rules it out, the registration and My record pages no longer say records are translated.

### 5. W-0706 Place milestones and economy achievements: award them and show them on the milestone wall

Size: S.

Done when: Certify the first election in a jurisdiction: the milestone ACH-JUR for that place appears on the public milestone wall with no user id. Run a stipend for a jurisdiction: its first-stipend milestone appears. File a tax return: the personal economy achievement is earned. No catalog entry still carries awaiting_ui = true for a page that exists.

### 6. W-0709 Make parent setting changes reach child jurisdictions that have no setting of their own

Size: S.

Done when: Amend civic_stipend_floor at the planet root by legislative act. A child jurisdiction that never amended it resolves the new value, and its stipend run pays the new floor. A child that amended its own value keeps it.

## Lane 4: Rulings of 12-19 and the tours

Branch `build/zv-rulings`. 6 rows.

### 1. W-0941 The petition page no longer says a non-vote counts as a no; one test certifies a question

Size: M.

Done when: The keys pd_ballot_note and ra_pd_ballot_body state the votes-cast rule. A test certifies a majority question with 100 residents, 30 yes and 10 no, and it passes.

### 2. W-0947 The page shows an act that was not applied with its reason; a test files again with a new name

Size: M.

Done when: The proposal page shows the status not applied and the reason in plain words. A test passes two proposals for a department of one kind through their votes, the second ends as not applied, the proposer files a third with another kind or name, and it creates the department.

### 3. W-0962 On the ballot page the spoken ranking shows in the ranking on the screen, and the open ballot page takes spoken approvals

Size: L.

Done when: A person has the ranked ballot page open on the own screen and ranks by voice. After each spoken change the ranking on that screen shows the same order as the read-back. The order reaches only the screen of that person, and it is kept nowhere outside the ballot store. A person has the open ballot page open and says a word that marks or clears an approval; the page shows the mark. The cast stays one cast on a clear yes through the same path as a hand cast. A test speaks one ranking on the ranked ballot page and one approval on the open ballot page, and reads the result from the page.

### 4. W-0963 The training notice opens the training; the governors' page starts it too

Size: M.

Done when: The notice of a new office carries the address of the training and a tap opens it; a test pins the address. The governors' tools page starts the training for an untrained governor, or the row records why not.

### 5. W-0965 Founding text: the words of the section, and the review of the other citations

Size: M.

Done when: With the setting on, a step with a source shows the words of the section from a committed text file and the line that the app's rules are the ones in force. Each of the 143 founding citations in the 32 flow files is kept or removed with a recorded reason. The setting stays off by default.

### 6. W-0977 Research: a second biometric option for confirmation, alone or with the voice

Size: M.

Done when: A written comparison of the options a household box can use with no cloud service: a passkey on the person's phone or watch (fingerprint or face on that device), a fingerprint reader on the box, and a face check by the box camera. For each: the hardware needed, the cost, what is stored and where, and how it joins the voice check. One option is named for the build. The screen stays the fallback.

## Lane 5: Assistant

Branch `build/zv-assistant`. 5 rows.

### 1. W-0596 Two general tools: find the forms I may file; file one after an approval card

Done when: Ask the assistant "what can I file here?": the list matches the forms the person's roles allow. Ask it to file one: an approval card shows every field value. After approval the filing is in the record with the person as the filer. A person without the role or the training is refused, the same as by a click.

### 2. W-0597 A navigate tool on every device, built from the page registry

Done when: Ask "open my tasks" on a phone, a desktop and a TV: the page opens. Ask for a page whose kit is off: the assistant says that part is switched off.

### 3. W-0566 Screenshot on request

Done when: The assistant can describe what is on the display, including other apps, when asked.

### 4. W-0598 "This" works for an election, race, bill, petition, case, organization and place

After: W-0524 (wave U).

Done when: Open one of each of the seven kinds. Ask "what is this?": the assistant names the item in front. Ask for an act on it: the approval card names that item.

### 5. W-0599 Community read tools: open elections, my representatives, bill status, agenda, my cases, my balance

Done when: Ask each of the six questions as a resident of a place with data. Each answer matches the page that shows the same thing. A person never gets the cases or the balance of another person.

## Lane 6: Mesh between nodes

Branch `build/zv-mesh`. 7 rows.

### 1. W-0497 DNS zones for the community tree

Done when: A community box serves its own zone. A child box is delegated from its parent. A name resolves from the root down to a household box. The demo tree resolves on the demo box.

### 2. W-0619 Mesh health page: peers, pending deliveries, retry

Done when: Open the mesh health page: it lists each linked node, the time of the last contact and the deliveries that wait. Stop the second node: deliveries show as waiting. Start it and press Retry: they are delivered.

### 3. W-0517 Personal assistant memory store

After: W-0522 (wave U).

Done when: The assistant writes and recalls notes in a store owned by the user. The user can read, edit and delete each note. Per datastore, the assistant's read, quote and write permissions come from the user's civic role and the owner's post-relationship policy. Notes never reopen lost access. The store follows the user across nodes. Also, from W-0531: The Assistant memory store has a screen to read, edit and delete notes. Notes belong to the user, travel across nodes, and follow the owner policy for sealed notes.

### 4. W-0690 Hand a place's write authority to a community node by a governed vote

Size: L.

Done when: On node A, node B asks for write authority over one place. The place's seated legislature (or the operator board when none is seated) votes on a page. On a pass, authority moves to node B, node B receives the sealed election keys and re-wraps them, and node A shows the place as held by node B. On a fail or a refused re-wrap, nothing moves and both nodes show the reason.

### 5. W-0691 Block a linked node so its signed requests are refused

Size: M.

Done when: On node A an operator opens the linked node B and presses Block. Node B's next signed request (sync, write, join link, consent entry) gets a refusal. The mesh health page shows B as blocked with who blocked it and when. Unblocking needs the same operator approval as a new key.

### 6. W-0695 Show a receipt for a filing carried to another node and tell the person if it is refused

Size: S.

Done when: With two linked nodes, a person files a form for a place the other node owns. The page shows 'Filed, carried to <node>' with a reference and updates to accepted or refused. When the other node refuses, the person gets a notice in their inbox with the reason.

### 7. W-0754 Post media stays on the owner's node; a reader's node keeps a local copy for a time

Done when: With two linked nodes: a video posted on node A plays on node B. Node B then plays it again with node A switched off. After the owner deletes the post, node B removes its copy at the next contact. The copy store never exceeds its set size.

## Lane 7: Household, life areas and node setup

Branch `build/zv-household`. 7 rows.

### 1. W-0494 Community add-on switch: simulation or real community

Done when: The operator can run the community kit as the simulation (current demo data and maps) or as a real community that hosts its own members. The switch shows in the node profile. No map re-import.

### 2. W-0603 Organizations and sub-organizations own calendars, task lists, notes, files and media

Done when: As an officer create a calendar, a task list, a note, a file and a media library owned by an organization. A member sees them. A person who leaves the organization loses sight at once. A sub-organization owns its own set.

### 3. W-0604 Labels, tags and projects on notes, contacts, tasks, mail and media, with one filter on every list

Done when: Put the same label on a note, a contact, a task, a mail message and a film. Open each list and pick the label in the filter: each list shows only the labelled items. One project shows all five kinds together.

### 4. W-0605 Folders for notes; several contact books; several media libraries per person

Done when: Create two note folders, two contact books and two media libraries. Move an item from one to the other. Each list can show one or all.

### 5. W-0607 A locked folder or library with a second unlock

After: W-0605 (wave V).

Done when: Lock a folder. Open it on a personal device with each unlock method the device offers. Leave it idle: it closes. Try to open it on a shared TV: it never opens.

### 6. W-0608 The assistant never uses a locked item on a shared screen or in a room answer

After: W-0607 (wave V).

Done when: Put a note with a known word in the locked folder. Ask the room display and the shared TV about it: no answer uses it. Ask on the personal device after the unlock: the answer may use it.

### 7. W-0504 Per-item audience permissions (the who-sees-what rings)

After: W-0503 (wave T).

Done when: Each data class can be set per audience: me, household, organization, community, chosen peers, public. The default outside me is none. Every read path checks it. Pins cover each class on page 8 of the mesh diagram.

## Lane 8: Media, content and workout

Branch `build/zv-media`. 6 rows.

### 1. W-0625 Workout data model: exercises, programs, days, sessions, sets

Done when: Run the migration and the test set: a program has days, a day has exercises and a session records sets. Deleting a program keeps the past sessions.

### 2. W-0646 Deck factory: a concept becomes a pitch deck with PDF export

Done when: Enter a concept of a few lines: a deck with a title, a problem, an answer and an ask is built. Edit one slide. Export a PDF: it opens with the same slides.

### 3. W-0647 Assistant tools: build a deck, draft posts, schedule a post

After: W-0642 (wave U), W-0646 (wave V).

Done when: Ask the assistant to build a deck from a note, to draft posts for a video and to schedule one post for a time. Each makes a draft and an approval card. Nothing is published without the approval.

### 4. W-0749 Long posts: articles, a blog page and a newsletter

Done when: A person writes an article and publishes it. It shows on the site blog page and in followers' feeds. A reader who chose mail gets it by mail. The writer sees the list of followers.

### 5. W-0751 Kinds of post: short video scroll, picture set, short text, long video

Done when: On the posts page a person switches between All, Short videos, Pictures, Text and Live. The short video view shows one video at a time and moves to the next on a swipe or a key. Each view shows only posts the person may see.

### 6. W-0752 Feed by source: places, organizations, friends, family

Done when: A person picks one source or several. The feed shows only posts from those sources. A person who leaves an organization stops seeing its member posts.

## Lane 9: Home, monitoring and single box

Branch `build/zv-home`. 6 rows.

### 1. W-0737 Voice watches: 'tell me when ...', list and cancel

Done when: Say 'tell me if WAN latency tops 80 ms': a watch is created. 'List my watches' names it. Exceed the limit: the assistant says so. 'Cancel that watch' removes it.

### 2. W-0682 Household and organization contact lists

Size: S.

Done when: In a household, add a contact to the household contact list. A second household member sees and edits it. A person outside the household does not see it. The same works for an organization.

### 3. W-0719 Household: choose one or two people per setting, with no default rule

Size: S.

Done when: Create a new household. No decision rule is preset. For each household setting (membership, shared spaces, succession, joining a node) the household can set one person or two people. Set two people on membership: adding a member waits until a second adult approves. Set one person on shared spaces: one adult can change it alone.

### 4. W-0720 Organization staff task to grant use of organization credentials

Size: S.

Done when: In an organization, the agent grants a staff member the credentials task through staff delegation (F-ORG-011). That staff member, not the agent, can then grant another member use of an organization credential. After the task is revoked the staff member can no longer grant. Each grant and revoke shows in the organization's audit record.

### 5. W-0698 Short readable links for shareable pages (elections, bills, cases, organizations, rooms, streams)

Size: M.

Done when: Open an election, a bill, a court case, an organization, a room and a broadcast. Each address bar shows a short id or slug, not a 36-character UUID. The old UUID link still opens the same page.

### 6. W-0694 Translate button on messages in rooms and direct conversations

Size: S.

Done when: In a public room, a message in Spanish shows a Translate control. Pressing it shows the message in the reader's language. In a private room the control does not send the text to a cloud service and says so.

## Lane 10: First start, installers and websites

Branch `build/zv-install`. 5 rows.

### 1. W-0813 PC installer: a Debian USB stick that opens on the Statecraft intro, then the first start, then home, with the base, the communities and the maps

Done when: A blank PC started from the stick installs Debian and Statecraft with no question. The first screen the person sees is the Statecraft intro in the approved design. The first start follows, then the home page. The box holds the base with the communities and the map data, with the row counts of the manifest. Proven in a virtual machine on the desk PC before the operator uses it on Voyager.

### 2. W-1048 Events on a node site: a public calendar, an event page, events for members only

After: W-1034 (wave U).

Size: M.

Done when: A node site shows a calendar block and event pages from a calendar of its owner. An event can be for members of a level only. An import reads the events of a WordPress export.

### 3. W-1049 Forms on a node site: a contact form and a request form, with the entries kept for the owner

Size: M.

Done when: A node site has a form block with fields the owner sets. Each entry is kept for the owner, with a notice. Spam limits apply. No entry is sent to an outside service unless the owner connects one.

### 4. W-1051 The helper plugin of both sites: a video player by subject, translation progress, a survey, date fields, a member profile

Size: M.

Done when: Each shortcode is mapped to a node block or page, or to a reason it is dropped, in a table in this row. The video player block plays the library of the owner by subject.

### 5. W-1053 Site operations the plugins do today: cache purge at the edge on update, image shrinking, crawler rules for sign-in pages, avatars, a Discord role link

Size: M.

Done when: A table in this row maps each to a node function or a new row. The node purges the edge cache of a site when a page is published, through the owner's connection.
