# Wave T

65 rows in 10 lanes. Goal: close at least 55. No wave starts before the operator orders it.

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

Branch `build/zt-flows`. 8 rows.

Read first: the stopped wave T left branch `build/yt-flows` in `.claude/worktrees/agent-aa3234579eb5ef0c2` (no commit, 25 uncommitted files). It is not tested. Keep what passes the tests of its row.

### 1. W-0850 Journey pages use the guided flow engine

Size: L.

Done when: Each journey arc of config/cga/journeys.php either opens its guided flow or is retired; a journey step is marked done from the filed record, not by hand; a guided flow runs in demo mode on a scale_demo box and its acts are removed with the demo session.

### 2. W-0856 The flow linter refuses a role that does not exist

Size: S.

Done when: The check fails on a flow whose audience or offer rule names a role id that RoleService does not derive (for example R-99), and a test holds it.

### 3. W-0862 Chamber vote practice: a two-chamber split

Size: M.

Done when: The practice run of chamber-vote has a branch with two chambers where one chamber adopts, the other fails, and the result screen says the act fails.

### 4. W-0863 Hearing flow: start with the acceptance of the case; practice a jury that does not agree

Size: L.

Done when: The court-hearing flow has a first step that accepts the case and forms its panel (F-JDG-001). A practice run of jury-service has one juror vote differently, shows that no verdict is recorded, and shows what the judge may do then (row W-0981).

### 5. W-0864 Board chair practice: a board at worker parity

Size: M.

Done when: The practice board has 2000 or more workers and shows worker seats equal to owner seats; a test holds a real chair vote accepted through the flow.

### 6. W-0866 Office cards show the open work rows

Size: M.

Done when: On the community home, the office card of a member with an open floor vote shows one row that names the bill and opens the chamber-vote flow at the cast step.

### 7. W-0867 The assistant chat starts a guide, and files a real step with the card

Size: M.

Done when: Typed words to the assistant (for example: show me how to sign a petition) open the practice flow on the person's screen; in a real run the assistant reads each step and files its form with the confirmation card; one run on a real speaker is recorded.

### 8. W-0869 Become a resident: proof of the confirmed end

Size: S.

Done when: A test on PostgreSQL holds a real run under the instant rule: a person with no residency ends the flow with the home confirmed, R-03 derived and the list of places shown. Under the check-in rule the flow says how many days remain.

## Lane 2: Every device and voice acts

Branch `build/zt-devices`. 8 rows.

Read first: the stopped wave T left branch `build/yt-devices` in `.claude/worktrees/agent-a5d39de0af455bd3d` (6 commits for W-0904, W-0905, W-0909, W-0910 (and W-0912)). It is not tested. Keep what passes the tests of its row.

### 1. W-0904 The assistant files a floor vote against the real handler, typed and by voice

Size: M.

Done when: A test with the real form engine and the real floor vote handler, not a double: a member tells the assistant the vote in typed words and approves the card, and the vote row is equal to the row the page path writes. A second test does the same by voice: the box reads the vote back and a spoken yes files it once, with the mark that it was confirmed by voice. A person who is not a member is refused by the handler.

### 2. W-0905 Microphone on the bill text field; a real bill through the approval card

Size: M.

Done when: The bill text field on the Bills page and in the propose-bill guide offers the microphone on touch and TV. A test with the real form engine introduces a bill through the approval card and the bill row is equal to the row from Bills.vue.

### 3. W-0909 A member files a board motion by voice and confirms it by voice, against the real handler

Size: M.

Done when: A test with the real form engine and the real handler of the internal motion (F-ORG-012), not a double: a board member says the motion to the assistant, the box reads it back, and a spoken yes files it once with the mark that it was confirmed by voice. The motion row is equal to the row the board page writes. A spoken no files nothing. A person who is not on the board is refused by the handler.

### 4. W-0910 Spoken and typed paths for the exchange, market and transfers

Size: M.

Done when: Each of these forms has a field list marked high risk, so ApprovalWindow refuses a spoken yes (ApprovalWindow.php:57) and the card is approved on a screen; a demo-mode test places a market order by typed words.

### 5. W-0971 A seated juror records the jury vote by voice

Size: M.

Done when: A seated juror with no screen records the vote on the verdict by voice in the jury-service guide. The box reads the vote back in a private turn and a spoken yes records it once. The record keeps that the juror voted and not how. A test covers a recorded vote, a changed vote and a spoken no. If the vote stays on the page, the row records the reason in plain words.

### 6. W-0913 Voice navigation to a named item

Size: M.

Done when: show_page (or a new tool) resolves a spoken item name to its page for bills, cases, elections, organizations and jurisdictions the person may read; a test opens a named bill.

### 7. W-0914 Spoken acts inside a live civic room

Size: M.

Done when: 'Raise my hand', 'lower my hand', 'join the hearing', 'leave the room' and 'mute me' act in a civic room from the room loop and from the drawer; a test pins each phrase.

### 8. W-0915 Spoken mail send, texts and calls tools

Size: M.

Done when: draft_mail, texts and phone have handlers in AssistantTools::HANDLERS with approval before send or dial; the catalog shows them 'built'.

## Lane 3: Courts, legislature and public finance

Branch `build/zt-civic`. 6 rows.

### 1. W-0703 Public finance actions: enact levies and revenue, file taxes, authorise borrowing, award and pay grants

Size: L.

Done when: On one node, a legislature passes an act that creates a revenue stream with a levy; a resident files a tax return against it; an act authorises a borrowing; an executive member awards an open grant application and pays it. The Treasury page then shows the levy, the filing, the borrowing and the grant payment, each with a ledger entry and an audit sequence number, without demo seeding.

### 2. W-0684 Court review of an issued executive order

Size: M.

Done when: A resident files a challenge naming an issued executive order. A seated court hears it. A finding against the order sets the order to struck, and the order page shows the case link and the struck state.

### 3. W-0685 Court-ordered dissolution of an organization

Size: S.

Done when: A court case against an organization ends in a dissolution order. The organization becomes dissolved, its board closes, and the organization's dissolution list shows the entry as judicial with the case link. The 'Phase E' placeholder text is gone.

### 4. W-0687 Legislature act to dissolve a court

Size: S.

Done when: A legislature member proposes dissolution of the jurisdiction's court. The chamber adopts it. The court shows dissolved, it refuses new filings, and its judges' terms show closed.

### 5. W-0688 A constitutional finding that names several offending laws

Size: S.

Done when: A court issues one finding naming two offending laws. Each law gets its own veto window and remedy window, and each can be remedied on its own path. The finding page lists both laws.

### 6. W-0707 Link each court to the court of its parent jurisdiction so appeals go up

Size: M.

Done when: Create a court in a child jurisdiction while its parent jurisdiction has a court. The child court's record names the parent court. File an appeal on a case in the child court: the appeal case opens in the parent court, not the same court en banc.

## Lane 4: Rulings of 12-19 and the tours

Branch `build/zt-rulings`. 8 rows.

Read first: the stopped wave T left branch `build/yt-rulings` in `.claude/worktrees/agent-aa72096e3f7e5e5e7` (5 commits for W-1076, W-1082, W-1086, and 7 uncommitted files). It is not tested. Keep what passes the tests of its row.

### 1. W-1082 The intake of a handover is bounded for a large place, or proven on a real box

Size: M.

Done when: One of two outcomes. Either the intake runs in bounded steps that can resume, shows its progress, and a refused key still leaves no opened row of the place. Or the one transaction is kept and is proven on a real box with a place of the largest size a node holds, with the time and the memory recorded in this row. The proof on two real boxes is row W-1063.

### 2. W-1060 Committee presence names who confirmed it, or the page states that it is the own mark of the member

Size: S.

Done when: One of the two is built and the row states which. Either the record of each presence mark names a second member who confirmed it, and only confirmed marks count for the chair for the day. Or the page and the meeting record state that presence is the own mark of each member and name the members who marked. A test covers the chosen rule.

### 3. W-1080 A caller sets the confirmation levels voice print and other biometric

Size: M.

Done when: A spoken yes whose voice matched the stored voice print of the person is recorded as voice print. An act confirmed by a device check of the person (a passkey with user verification) is recorded as other biometric. A spoken yes with no match stays voice. A test files one act for each of the two levels and reads the value on the record page.

### 4. W-1073 The executive and the court that the system opens at a breakpoint carry no law id

Size: S.

Done when: Each reader of the law of an executive or of a court gives a plain answer for an institution that the system opened: the opening record with its setting and its count of residents. No page and no act fails on the missing law id. A test opens both at a breakpoint and reads the page of each and one later act on each.

### 5. W-1079 A second sort column can be added by touch and by a remote

Size: S.

Done when: A control that needs no keyboard adds a second sort column and removes it, in the shared table and in SortedRows. It works by touch, by the OK key of a remote and by a screen reader. A test adds a second column with no Shift key and reads the order of the rows.

### 6. W-1083 The geodata review table sorts on the server

Size: M.

Done when: The review table sends its sort to the server through App\Support\TableSort and a list of columns. Each sorted page comes from a bounded query that an index serves. The table leaves the list of tables with no sort in tests/js/tableSort.test.mjs. A test sorts by two listed columns and refuses a column that is not listed.

### 7. W-1076 A committee, a court and a public board have a path to give the presiding person the power to stop the transcript

Size: M.

Done when: A committee decides by a vote of the committee, a court by an order of its presiding judge or its panel, and a public board by a vote of the board. Each decision writes the power through TranscriptPower with the act that decided it. The power can be taken back the same way. One test for each of the three bodies gives the power, stops the transcript with a reason, and takes the power back.

### 8. W-1077 A call room names the household it belongs to

Size: M.

Done when: A person who opens a private room can name one of their households for it, and the room keeps that link. The transcript service of the room is the choice of that household. A room with no link works as today. A test gives one person two households with two services, opens one room for each, and reads which service each room used.

## Lane 5: Assistant

Branch `build/zt-assistant`. 5 rows.

### 1. W-0589 Continue here: last page, the item in front, the open draft

Done when: On one device open a note and start an edit. Sign in on a second device: a Continue card offers the same page, the same item and the draft.

### 2. W-0590 One change feed per person: an edit on one screen appears on the others

Done when: With two screens signed in as one person, add a task on one. It appears on the other within a few seconds with no reload.

### 3. W-0592 Drafts follow the person; ballot rankings and secrets never do

After: W-0589 (wave T), W-0590 (wave T).

Done when: Start a draft message on one device and find it on a second. Start a ballot ranking and type a key value on one device: neither is on the second device, in the change feed or in the continue record. A test pins both.

### 4. W-0594 The player position and alert state follow the person

Done when: Play a film on one device to the middle and stop. Open it on a second device: it offers to resume from that point. Dismiss an alert on one device: it is dismissed on the other.

### 5. W-0518 Assistant keyset: self-hosted, personal cloud and community-issued keys

Done when: The user picks a brain source per assistant: own model, own cloud key in the vault, or a subkey issued by a household, organization or community. A subkey relays to models through its issuer's internal keys, with a quota per subkey relationship. Node operators share their key layer securely. The user can switch at any time. A key lends compute only.

## Lane 6: Mesh between nodes

Branch `build/zt-mesh`. 6 rows.

### 1. W-0499 Home box reach: relay for boxes behind a router

Done when: A household box behind a home router joins the mesh through a community relay. The relay sees only ciphertext it cannot read.

### 2. W-0500 Client finds its nearest box

Done when: A client reads the address chain from the right and connects to the nearest box that offers the datastore, with failover to the next. The client shows which box it uses and lets the person pick another.

### 3. W-0503 Consent ledger and signed grants between boxes

Done when: Every offer and grant is a signed record: who, what, how much, until when. Either side can end it. The ledger is the single source for the sharing screen and the relationship chart.

### 4. W-0505 Self-selecting replication: encrypted copies, proofs, repair, revoke

After: W-0503 (wave T).

Done when: An owner chooses what is copied and to which hosts. The data is encrypted with a key only the owner holds and split into chunks. Hosts prove they still hold it. A failing host is flagged and the copy is repaired elsewhere. Revoking a host deletes its copy and rotates the key for new data.

### 5. W-0528 Peer links from the Sharing page

After: W-0503 (wave T).

Done when: A proposed link on the Sharing page becomes a signed grant request to the other box. The other side approves or refuses. Either side can end the link. The list shows live state and the path in use.

### 6. W-0546 Messaging that replaces WhatsApp, Signal and Telegram

Done when: One person messages, sends media and calls another by address, on the same node or across nodes, with end-to-end encryption.

## Lane 7: Household, life areas and node setup

Branch `build/zt-household`. 7 rows.

### 1. W-0563 One wake word, several microphones

Done when: Two microphones that hear the wake word give one answer.

### 2. W-0621 Music library: search, playlists, play by room

Done when: Search for a track, build a playlist and say "play it in the kitchen": the kitchen speaker plays it.

### 3. W-0510 Interfaces area: install the web app, issue keys, pair a voice satellite

Done when: An operator and user screen walks through installing the web app, issuing scoped keys, and pairing a Jarvis voice satellite, with the paired devices listed and revocable.

### 4. W-0726 Voice satellite that sends its speech to the node

Size: M.

Done when: A Pi with no Docker and no speech model runs the voice loop after a documented install. It hears the wake word, the node turns the request into text, and the reply comes back as speech from the node. A device without the paired voice key gets a refusal.

### 5. W-0491 Household of one for every person

Done when: Every user, new and existing, belongs to a household organization of one. A migration backfills existing users in bounded chunks. Joining a second person turns it into a shared household without moving data.

### 6. W-0492 Relationship roles and onboarding by invite

After: W-0491 (wave T).

Done when: The operator invites a person and names the relationship (friend, partner, parent, coworker, user-defined). The role is stored on the membership and is usable in permission rules. R-xx civic roles stay unchanged for organizations.

### 7. W-0651 Close an account and export a person's data

After: W-0491 (wave T).

Done when: A person exports their data from a page and gets a file with their notes, contacts, calendar, tasks, messages and files. The person closes the account from a page: sign-in is refused, the household passes to the named successor and the public record of the person's acts stays.

## Lane 8: Media, content and workout

Branch `build/zt-media`. 6 rows.

### 1. W-0633 Media worker that starts only when switched on; bounded, resumable jobs with progress

Done when: With the worker off no media process runs. Switch it on and queue a job: progress shows in steps with elapsed time and time left. Stop the worker in the middle of a job and start it: the job resumes and loses one step at most.

### 2. W-0634 Content projects owned by a person or an organization

Done when: Create a content project as a person and as an organization. Members of the organization see its project. The files of a project stay with its owner.

### 3. W-0635 Raw recording in: transcript, last take, trim, master, audio, captions, thumbnails

After: W-0633 (wave T), W-0634 (wave T).

Done when: Put one raw recording into a project. The worker returns a transcript, the last take of each repeated line, a trimmed master, an audio file, a caption file and thumbnails.

### 4. W-0636 Cuts and formats: clips, vertical and square variants, shorts

After: W-0635 (wave T).

Done when: From one master make a clip by time range, a vertical variant, a square variant and a short under one minute. Each plays and holds its captions.

### 5. W-0637 Text translation with one owner and a glossary per owner

After: W-0635 (wave T).

Done when: Translate a caption file to one language. Add a glossary term and translate again: the term is used. The glossary of another owner is not used.

### 6. W-0639 A content board on every device

After: W-0634 (wave T).

Done when: Open the content board on a phone, a desktop and a TV: each project shows its stage (recording, cut, captions, translated, published) and the job in progress.

## Lane 9: Home, monitoring and single box

Branch `build/zt-home`. 6 rows.

### 1. W-0731 Voice: short sounds replace spoken confirmations

Done when: Say 'lights off': a done sound plays and no sentence is spoken. An error, an acknowledgement, a notice and dictation start and end each play their own sound.

### 2. W-0670 Districts map page: finish the read cost work

Done when: A districts page at Earth, India and Brazil scope answers in under 10 seconds on Defiant with a cold cache. The output is the same as before. Covers: a covering index for the parent lookups, stored page data per map, geometry simplified once per jurisdiction, column lists in place of full rows with geometry, one pass for districtsAt, and a canvas map in the browser.

### 3. W-0671 Database settings follow the disk type of the host

Done when: The settings are derived from the host at start: disk type, memory and cores. A spinning disk and a solid-state disk each get fitting values. No fixed number.

### 4. W-0672 A page stops its work when the browser has left

Done when: When the visitor has left, the server stops the page's remaining database work. A test shows it.

### 5. W-0761 Referendum ballot fingerprints are never published

Done when: Each referendum question publishes its sorted fingerprint list and root before the tally. A receipt checks against the public record.

### 6. W-0763 The assistant ballot card stores a person's ranking in the database for ten minutes

Done when: A waiting ballot card leaves no row that joins the person to the ranking. A test checks the tables after a card is made.

## Lane 10: First start, installers and websites

Branch `build/zt-install`. 5 rows.

### 1. W-0779 A published community data bundle and a real download on a box

Size: L.

Done when: A community data bundle is published with its measured size shown on the step. A fresh box with no linked box downloads it in chunks, a stopped download resumes, and the map is accepted. The run is recorded in the row.

### 2. W-0828 Demo on the legislature, executive and court pages, light theme, translations

Done when: With the demo on, the legislature, executive and court detail pages of the node's own place show the made-up members, departments and judges, and a page read writes no row. The demo bands are seen on a light theme screen. The c_demo texts exist in all 76 languages.

### 3. W-0837 Restore in the first start finishes the box setup, not only the sign-in

Done when: After a restore in the first start the person signs in and the box setup shows as done for every step the backup holds. A test covers it.

### 4. W-0838 First start: the employee-owned organization choice registers as employee-owned

Done when: The employee-owned choice registers the employee-owned kind, and a test pins each organization choice against the kind it registers.

### 5. W-0839 The box's own voice speaks the chosen language in the first start

Done when: In the first start the box voice speaks the language the person chose, for every language that has a voice on the box, and says in plain words when it has none.
