# Wave U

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

Branch `build/zu-flows`. 8 rows.

### 1. W-0870 Petition practice goes on to the referendum

Size: S.

Done when: The practice run of sign-petition continues after the threshold: the sample board checks the petition (F-ELB-005) and a referendum opens; a test holds a real accepted signature through the flow.

### 2. W-0872 Stand for office: the board check in practice

Size: M.

Done when: The practice run of stand-for-office shows the sample election board validating the candidacy (F-ELB-002); a test holds a real accepted candidacy through the flow and R-06 derived.

### 3. W-0873 Referendum practice: a supermajority question that fails

Size: S.

Done when: The practice run of vote-referendum has a supermajority question that ends at 60 percent yes, fails, and the result screen says why.

### 4. W-0874 A guided flow for a constitutional challenge

Size: M.

Done when: A resident files a real challenge (F-IND-016) through a flow and sees its court; the practice run walks the finding, the remedy and the override.

### 5. W-0875 Speak in a public hall (testimony in the hall)

Size: S.

Done when: testimony filed through the flow shows in the hall.

### 6. W-0876 Election board practice: order a recount

Size: M.

Done when: The practice run of certify-election orders a recount or audit (F-ELB-006) and shows the count again; a test holds a real certification accepted through the flow.

### 7. W-0877 New legislator first day: the oath and the training

Size: M.

Done when: A flow offered on gaining R-09 files the oath and seating (F-LEG-001), then the committee ranks, then opens the legislature training; a newly certified member ends it seated, with ranks filed and the training passed.

### 8. W-0878 Bill flow: amend the bill, and enact it in practice

Size: M.

Done when: A member amends a real bill through the flow (F-LEG-007, kind amendment); the practice run carries the sample bill through the floor vote to an enacted law with its first version.

## Lane 2: Every device and voice acts

Branch `build/zu-devices`. 8 rows.

### 1. W-1027 The assistant drawer on a phone and a desktop runs the voice commands of the page in front

Size: M.

Done when: A person has a page open on a phone or in a desktop browser and says or types a page command in the assistant drawer. The control of that page is pressed, opened, set or focused, as on a box display. A control that files is pressed only after its approval card is approved. A secret field takes no value and a ballot page stays sealed. The report of the controls is kept one minute and is stored nowhere. A test runs one command through the drawer at a phone width and at a desktop width.

### 2. W-0916 Tell the phone when an approval card waits

Size: S.

Done when: A new approval card raises one P2 signal to the person; the push opens the drawer on the card; the signal names the tool and never a ballot choice.

### 3. W-0917 Approvals in the car layout

Size: M.

Done when: In the car a low-risk card is approved by a spoken yes inside a window; a high-risk card says 'approve it on your phone' and the phone gets the card; a test pins both.

### 4. W-0918 Civic events reach the person

Size: M.

Done when: A ballot window opening, a chamber vote called, a committee meeting called, a hearing set, a jury order and a petition threshold each raise one signal to the people it concerns; quiet hours apply; a test pins each source.

### 5. W-0919 Notices open the item, not a list

Size: S.

Done when: Each notice carries the address of its item; tapping it on the phone opens that item; sw-rules safePath still keeps it on this node.

### 6. W-0920 A failed backup tells the owner, and a direct spoken backup question

Size: S.

Done when: A failed or missed backup raises one P2 signal to the operator. 'Did the backup run' is answered by voice from the backup status with no guide open. A test pins both.

### 7. W-0921 Guard a ballot or vote on a shared display

Size: S.

Done when: On a kiosk session the ballot, referendum and chamber vote pages show a 'mark this on your own phone' card with a QR code instead of the controls; a test pins it.

### 8. W-0922 QR hand-off from any shared screen

Size: M.

Done when: A frame control on tv and tablet shows a QR code for the current page; scanning it on the signed-in phone opens the same page with its draft.

## Lane 3: Courts, legislature and public finance

Branch `build/zu-civic`. 6 rows.

### 1. W-0686 Apply a passed executive office alteration to the office

Size: S.

Done when: Constituent legislatures pass an alteration of an elected executive office (for example a change of executive type or seat count). After the vote closes, the executive office shows the changed fields and the audit log records the change.

### 2. W-0714 A jurisdiction adds or amends its own additional articles

Size: M.

Done when: A legislature member proposes an additional article with text. With constituents, a multi-jurisdiction vote of kind additional_articles opens and passes only at a constituent supermajority. Without constituents, a legislature supermajority adopts it. The adopted article text appears on the jurisdiction's page with its version history.

### 3. W-0715 Joint and reserved powers registry, with war declaration and term-limited military allocation

Size: M.

Done when: A powers page lists each joint and reserved power and the levels that may use it. A war declaration act is refused below the encompassing level and passes only at a legislature supermajority. A military resource allocation ends by itself at the end of the legislative term, the way emergency powers end at 90 days.

### 4. W-0716 Age of majority and consent as an amendable setting

Size: S.

Done when: The settings register shows age of majority, default 18, amendable by an encompassing jurisdiction's act. A household member with a birth date under that age is marked a minor. Voting and candidacy for that person are not affected by the setting.

### 5. W-0710 Close a dissolved middle layer: copy its records, move open cases, close its court and chambers, resize its former children

Size: M.

Done when: Pass a disintermediation on a test tree. The middle layer's legislature, executive and court show as closed and its judges' appointments end. Each former child holds a copy of the middle layer's committee, executive-order and court records with history. Each open case shows a venue order by its justices naming a former child. The former children's Type B seats recompute against the new parent. A union shows the same record copy in reverse.

### 6. W-0692 Draft session minutes from the record and check that every act is published

Size: S.

Done when: Close a legislature session that held a motion, a vote and a roll call. The adjourn form opens with a draft that lists attendance, each motion, each vote count and each outcome, and the Speaker can add text before sealing. A record-check page for that legislature lists every governance event in the audit log and shows no event without a public record. Remove one record in a test and the page flags it.

## Lane 4: Rulings of 12-19 and the tours

Branch `build/zu-rulings`. 8 rows.

Read first for W-1086: branch `build/yt-rulings` holds one untested commit for it, if wave T did not take it.

### 1. W-0938 The hours a legislature adopted bind the Speaker's closing time

Size: M.

Done when: When the legislature has adopted floor-vote hours, a closing time the Speaker asks for that is later than those hours is refused with a plain reason. A test adopts 12 hours, asks for 48 and is refused, then asks for 6 and is accepted.

### 2. W-0940 A committee vote appears in the minutes of the meeting it was cast in

Size: S.

Done when: The minutes record of a committee meeting lists each vote cast during the meeting with its result, with no typing by the chair. A test opens a meeting, casts a vote, files the minutes and finds the vote in them.

### 3. W-1022 Tour runner: the word repeat, and a short summary at the end of each guide before the next one opens

Size: L.

Done when: In the tour the viewer says or presses repeat. The line of the step on screen is said again and the tour stays on that step. When a guide ends, the screen shows and the voice says a short summary of what the guide did, and offers the next guide. The next guide opens on next, or after the time to read. A JS test covers the word repeat and the summary. This row is part of the gate before the snapshot (W-0985).

### 4. W-1024 Tours: a check for page families with no tour, and the desk run of every tour on a box screen with the voice

After: W-1022 (wave U).

Size: L.

Done when: A check fails when a built page family has no tour and no listed reason. The check for the flow files is built. After the first look (W-1031), the desk runs the whole list end to end in tour mode on the own screen of a box, with the voice and the text on the screen, and records the result for each tour in this row. This row is part of the gate before the snapshot (W-0985).

### 5. W-1028 The tour plays the first start and the meeting transcript guide

Size: M.

Done when: The tour plays first-start and meeting-transcript from the first step to the last on sample data. Nothing on the box changes: no setting, no account, no recording and no transcript stays. The list cannot of the tour file is empty. tour:prove walks 47 of 47 flows with the head of the audit chain unchanged. This row is part of the gate before the snapshot (W-0985).

### 6. W-1029 A tour shows the other branches of a flow, not only the first walk

Size: M.

Done when: For a flow whose scenario holds more than one walk, the tour plays each walk, or the viewer picks a branch from a list that names each one in plain words. The door page and the tour bar show which branch plays. tour:prove walks every walk of every flow and states the count. A JS test plays a second walk of one flow to its end. This row is part of the gate before the snapshot (W-0985).

### 7. W-1030 The tour script sends the right answers of the check questions to the page, where a signed-in person can read them

Size: S.

Done when: The desk reads what a passed check gives a person (practice completion, training for an office) and records it in this row with the code. If it gives anything, the right answers are not in the page data of a tour: in watch mode the node answers the check step of a tour run itself, a test opens a tour page as a signed-in person and finds no right answer in the page data, and a second test plays a check step in watch mode to its end. If it gives nothing, a test pins that, and the row closes with that record. This row is part of the gate before the snapshot (W-0985).

### 8. W-1086 A vouch still counts when the voucher later loses standing

Done when: A test: a voucher leaves before the count is reached and the count falls by one.

## Lane 5: Assistant

Branch `build/zu-assistant`. 5 rows.

### 1. W-0523 Assistant chat service behind the drawer

After: W-0518 (wave T).

Done when: The drawer sends a turn with its page context to a server endpoint. The brain router picks the tier, builds a context pack from permitted stores, calls the chosen brain, stores per-turn usage, and returns the reply. The stub reply is gone.

### 2. W-0524 Drawer context, approvals and speech

After: W-0523 (wave U).

Done when: The drawer receives the item the person is looking at (task, event, contact, bill). A-class actions show an approval card inside the drawer and wait for the owner. Speech to text works in the supported browsers and falls back to typing elsewhere. Text to speech reads replies on request.

### 3. W-0588 One conversation on the node for typed and spoken turns

After: W-0523 (wave U).

Done when: Type a question in the drawer on a desktop. Ask a spoken follow-up at the room display. Open the drawer on a phone: both turns are in one conversation in the right order.

### 4. W-0591 Send to screen: the asking device or a named device follows an assistant act

After: W-0588 (wave U).

Done when: Say or type "show my calendar on the TV": the TV opens the calendar. With no device name the asking device opens it.

### 5. W-0522 Enforce datastore policy in the permission check

Done when: Each read, quote and write by the assistant resolves the datastore policy: the user's civic role, the owner's audience, and the post-relationship rule set by community representatives, household owners or officers. A test ends a relationship and shows each of the three rules (end at once, keep read, sealed) taking effect.

## Lane 6: Mesh between nodes

Branch `build/zu-mesh`. 5 rows.

### 1. W-0550 Node capability: what runs here and what comes from another node

Done when: The app reads the hardware and the installed kits, runs what it can locally, and asks a trusted node for the rest. The user sees the same screens.

### 2. W-0729 Share node folders on the home network

Size: M.

Done when: From a Windows PC on the same network, open the node's shared folder with a household member's own sign-in. Read and write a file. A person outside the household cannot open the share.

### 3. W-0681 Owner credential key synced to the nodes the owner chooses

Size: M.

Done when: On node A connect an outside account. On node A choose node B as a home for your credentials. Sign in on node B: the same connection works without entering the secret again. Node C, not chosen, holds no wrapped key for you. Remove node B: its wrapped key is deleted and the connection stops working there.

### 4. W-0704 Share the economy between linked nodes with the account owner kept private

Size: M.

Done when: Link two nodes. Pay from a wallet on node A to an account on node B. Both nodes show the same balances and the same ledger entry. On node B, the owner of the node A account cannot be read from any table or page; on node A the owner sees it.

### 5. W-0679 Profile card with outside links, proofs and contact exchange

Size: L.

Done when: Open /.well-known/webfinger?resource=acct:<person>@<node> and get a JSON reply that points to the person's profile card. Add an outside link with audience 'public' and one with audience 'household': a signed-out reader sees only the public one. Prove a link by a back-link or challenge code: it shows as proven. Between node A and node B, each side picks which network kinds it discloses; after both approve, the approved handles appear in each person's contacts.

## Lane 7: Household, life areas and node setup

Branch `build/zu-household`. 7 rows.

### 1. W-0526 Install, remove and check bundles

Done when: Picking a bundle on the Tools to add page starts its containers from a compose profile, runs a health check, and shows the result. Removing a bundle stops it and keeps native data. Memory and disk numbers come from measurement, not estimates.

### 2. W-0519 Assistant from the first login: operator key in onboarding

After: W-0518 (wave T).

Done when: After account creation the operator's key offers the assistant at once, including in the from-scratch flow. The assistant guides setup. The user can move to their own or a community key later.

### 3. W-0612 First run turns links on and names the node

Done when: Finish the first run on a new node: it has a name, links are on and the reach document answers with that name.

### 4. W-0613 The saved outside address becomes the address other nodes answer to

After: W-0612 (wave U).

Done when: Save an outside address on the reach page. Read the reach document: it gives that address. A linked node sends its next delivery to that address.

### 5. W-0493 Household kit: presets, succession triggers, shared spaces

After: W-0491 (wave T), W-0492 (wave T).

Done when: A household can choose a delegation preset, name succession triggers, and share a calendar, tasks and files. A family that runs as a business can switch on the organization toolkit.

### 6. W-0615 A new node is approved by the body it joins; the owners can change the setting

After: W-0493 (wave U), W-0528 (wave T).

Done when: A new node asks to join a household: the decision rule of the household decides. The same for an organization and a community. Before approval the node is not a known node. The owners switch the setting to accept with no approval: the next node is accepted at once.

### 7. W-0551 Voice loop quality (Voyager rows J-0001 to J-0023)

Done when: Long listening, approval without the wake word, microphone closes after an answer, failures say why, and speech accuracy is measured.

## Lane 8: Media, content and workout

Branch `build/zu-media`. 6 rows.

### 1. W-0640 Assistant tools for cuts, translation and status

After: W-0636 (wave T), W-0637 (wave T).

Done when: Ask "make a vertical clip of the first minute", "translate the captions to Spanish" and "where is my video". The first two start the job after an approval card. The third gives the status.

### 2. W-0745 Media page: play files the browser cannot decode

Done when: On the Defiant display, open an AVI file, a WMV file and a file with an AC3 sound track from the media page. Each one plays full screen with sound, by a hand-off to a local player or by a converted stream. A file that plays in the browser still uses the browser player.

### 3. W-0449 Video manager: upload a master, audio and caption tracks; assign films to surfaces for the Learning Drawer

Done when: /videos/manage lists every film (registry and uploaded) with availability, track counts and assigned surfaces; an operator or R-23 holder uploads a silent master, audio files and caption files that land under MEDIA_DIR with the canonical names and appear in the library and the player; a film can be assigned to any registered surface and the lesson page and the Learn drawer open that film; reading stays open; pins cover the gate, the upload, the filename language resolution and the assignment.

### 4. W-0642 A queue of outside posts with a publish time and an approval per item

Done when: Draft three posts with publish times. Each waits for an approval. An approved post goes out at its time. A post with no approval does not go out.

### 5. W-0644 A check before sending: length and format rules per platform

After: W-0642 (wave U).

Done when: Write a post that is too long for one platform and attach a file in a format a second platform refuses: the check names both problems before sending and nothing is sent.

### 6. W-0542 Broadcast a live room from your own node

Done when: A person in a live room starts and stops a broadcast of the room and screen share, in horizontal or vertical framing, with scene and mute controls.

## Lane 9: Home, monitoring and single box

Branch `build/zu-home`. 6 rows.

### 1. W-0732 Assistant: each brain has its own voice and passes a short brief on switch

Done when: Say 'switch to local': the reply comes in a different voice and one line says the switch. After a carry switch the new brain answers a follow-up that needs the earlier context. A request beyond the local brain gets an offer to use the paid model, never a silent switch.

### 2. W-0744 Local model stays loaded so voice replies are fast

Done when: After 30 idle minutes, a spoken request to the local model answers without a model load delay.

### 3. W-0733 Assistant modes: Home, Network, Dictation, Developer, Comms, Media, Studio

Done when: Say 'network mode': the screen changes to the network layout and network words are recognised first. Only a top-priority alert changes the screen without a request.

### 4. W-0734 Screen layouts by voice: split, three, quad, six, eight tiles

Done when: Say 'quad layout' then 'put Zabbix on screen 2': four tiles show and tile 2 holds Zabbix. 'Close screen 2' reflows the rest. The assistant panel is one tile.

### 5. W-0735 Voice: 'undo that' reverts the last device, media or mode action

Done when: Turn the lights off by voice, then say 'undo that': the lights come back on. Change the layout, then say 'back': the prior layout returns.

### 6. W-0736 One notifier with priorities P1, P2, P3 and quiet, presence and flood rules

Done when: A P1 test signal interrupts and may change the screen. A P2 is said once. P3 waits for the digest. During quiet hours or dictation P2 waits. With nobody home it goes to the phone. Twenty related signals give one summary.

## Lane 10: First start, installers and websites

Branch `build/zu-install`. 5 rows.

### 1. W-1034 Bring a WordPress site into a node site: pages, posts, media, menus and old addresses

Size: L.

Done when: A command and a page take a WordPress export file and its media folder and make a draft node site: every page and post, the media, the menus, and a redirect for each old address. A report lists each page with what was mapped and what was not. A test imports a sample export with Elementor layouts. Nothing is published without the owner.

### 2. W-1035 Search engine functions on a node site: titles, descriptions, sitemap, robots file, redirects, share cards, structured data

Size: M.

Done when: Each page of a node site has a title and description the owner can set, a share card, and structured data for its kind. The site serves a sitemap and a robots file. Old addresses redirect. A test reads each of these from a sample site. The row lists what existed before and what was added.

### 3. W-1043 Templates carry the Coalition and the Foundation as community organizations, with the constitutional parts

Size: M.

Done when: A box made from any template (PC, Raspberry Pi, cloud) shows the Cosmopolitan Party Foundation and the Cosmopolitan Coalition of United Earth as organizations from the first start, marked as carried by the template, with no made-up members. The constitutional engine is present on a box used only for a household or an organization. A test makes a fresh box and reads both.

### 4. W-1045 Memberships as on the two sites: levels, dues, approval, invite only, group accounts, a member directory, a membership card, badges, a reason on leaving

Size: L.

Done when: A table in this row maps each membership function to the node function that does it, with file and line, or to a new row. A member list can be imported from a CSV file. A page of a node site can be shown to members of a level only.

### 5. W-1047 Courses from LifterLMS become node learning tracks

After: W-1034 (wave U).

Size: M.

Done when: An import reads a LifterLMS course export and makes a draft track with its lessons, media and quizzes. A report lists what was not mapped.
