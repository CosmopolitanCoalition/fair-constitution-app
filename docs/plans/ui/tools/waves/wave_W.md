# Wave W

42 rows in 9 lanes. Goal: close at least 35. No wave starts before the operator orders it.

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

Branch `build/zw-flows`. 5 rows.

### 1. W-0892 Live board meeting: chair and members

Size: M.

Done when: a chair and two members hold a real meeting with each one seeing their own next step.

### 2. W-0894 Start an organization guide: name one delegate, and a real founding test

Size: M.

Done when: the start-organization flow has a staff delegation step (F-ORG-011); a test shows a real organization founded through the flow with its board provisioned and one delegate.

### 3. W-0895 Worker seats practice: show the first seat appear when the employer grows

Size: M.

Done when: the practice of worker-representation shows the sample employer below the first threshold with no worker seat and then above it with one; a test pins both states.

### 4. W-0897 Shareholder: issue and trade shares

Size: M.

Done when: shares issued in practice show the trade and the owner seat change; nothing is written.

### 5. W-0898 Organization meeting, motion and dispute

Size: M.

Done when: a member files a real internal motion through the flow at an open meeting.

## Lane 2: Every device and voice acts

Branch `build/zw-devices`. 5 rows.

### 1. W-0933 Hover-only help gets a tap and focus path

Size: S.

Done when: Each help box opens on tap and on focus and closes with Escape; no 'group-hover:block' help remains in those files.

### 2. W-0934 Touch map editing on tablet

Size: S.

Done when: The list editor of the keyboard wave shows on tablet; touch pan and zoom stay; the editor is usable at 1024x600.

### 3. W-0975 The residency maps and the setup mini map pan by remote

Size: S.

Done when: The maps of the residency page and the setup mini map take the remote mode of the other maps: OK enters, the arrows pan, Back leaves. The list of maps with keys off in the sweep test is empty.

### 4. W-0935 Live captions in calls and civic rooms

Size: L.

Done when: A room participant turns on captions; each speaker's words show under the stage within a few seconds; the hearing record keeps no caption unless the room records; proven with recorded audio on dev.

### 5. W-0936 Attach a photo or file to evidence and briefs

Size: M.

Done when: An advocate attaches a file or a camera photo to F-ADV-003 or F-ADV-004; the file is stored with the filing and shown on the docket; a test files one in demo mode.

## Lane 3: Courts, legislature and public finance

Branch `build/zw-civic`. 5 rows.

### 1. W-0712 Allow Type B seats per child of 0 through the constitutional amendment only

Size: S.

Done when: On a test jurisdiction, a setting amendment for type_b_seats_per_child = 0 passes through the amendment process. The next sizing pass gives that legislature zero Type B seats, sets no grouping flag, and the race check accepts no Type B races. A plain settings edit to 0 is refused. Other jurisdictions keep their chambers.

### 2. W-0717 Pick the next district map by the census rule and apply it at the next term

Size: M.

Done when: Load a new census year for a legislature that has an active map. A derived draft map is marked as the next map without a manual flip. The current map stays active until the term ends. At the first election of the next term the races use the new map. A recorded legislative act can name a different map and that map is used instead.

### 3. W-0693 Atlas: opt-in person pixel, organization points and node points

Size: M.

Done when: A signed-in person clicks 'Put yourself on the map' on /atlas. After reload, one nameless point appears at a coarse grid cell near their residence and the people count is 1. They click again to leave and the point is gone. An organization with an address and a linked peer node each show as one point on their layers.

### 4. W-0718 Setup choice for the map background: local file, web service, or both

Size: S.

Done when: On a fresh node, setup shows three choices for the map background. Choose the web service: the residency map shows a background with no local file present. Choose both: the map shows the web background while the local file downloads, then uses the local file. The choice can be changed later in settings without a rebuild.

### 5. W-0721 Opening a place that waits to boot moves its boot to the front

Size: S.

Done when: Start a subtree activation with many pending places. Open the page of a place deep in the queue. That place boots next, before places at shallower depth, and its page shows it as ready within one boot step.

## Lane 4: Assistant

Branch `build/zw-assistant`. 5 rows.

### 1. W-0600 Personal tools for household, messages, posts, settings and devices

Done when: Ask the assistant to invite a household member, send a message, write a post, change a setting and switch a device. Each act that changes something shows an approval card and then happens.

### 2. W-0557 Tasks, routines and dashboards (J-0081 to J-0088)

Done when: One task system, a local calendar, a routine catalogue and dashboards work from Statecraft data.

### 3. W-0601 Routines can call any tool

After: W-0557 (wave W).

Done when: Build a routine with one personal tool and one community read tool. Run it by button and by time: both steps run. A step that needs an approval waits for it.

### 4. W-0525 Tool catalog service and per-owner switches

Done when: The tool list on the Assistant tools page comes from a registry the n8n tool-catalog workflow also reads. Per-owner on and off switches save. Dry-run works from the page. A drafted tool appears inactive and publishes only after the owner approves.

### 5. W-0602 Ballot path: the assistant may carry the ranking and keeps nothing outside the person's space; coverage pin

After: W-0596 (wave V).

Done when: Tell the assistant a ranking for an open race and approve the card: the ballot is cast with that ranking. Search the conversation store, the memory store, the approval record and the logs: the ranking is in none of them. A test lists every form with no tool and fails when that list changes without a note.

## Lane 5: Mesh between nodes

Branch `build/zw-mesh`. 3 rows.

### 1. W-0541 Community social platform with privacy scopes

After: W-0504 (wave V).

Done when: A post with a chosen privacy scope reaches the right audience on a household node and a community node. Media sharing and publishing options exist.

### 2. W-0827 Import a person's posts from other platforms, dated by the original post date

Done when: A person imports an export file from one platform and the posts show in their feed at the original dates.

### 3. W-0506 Volunteered resources and community allotments

After: W-0503 (wave T), W-0505 (wave T).

Done when: A person or box offers storage, compute and bandwidth with ceilings, hours and allowed audiences. A community sets a replication target, a quota per member, a minimum a member host must offer, and roles for larger nodes (backup host, relay, compute helper). Also, from W-0529: Offers of storage, compute, bandwidth and hours save per owner, are enforced by the replication and subkey code, and appear in an explainable chart that shows which box holds each copy and why. Also, from W-0507: One screen shows what this node offers, what is held elsewhere, what it holds for others, community allotments and the relationships in plain words. Every sentence is generated from the ledger. Clicking a line shows the grant and ends it.

## Lane 6: Household, life areas and node setup

Branch `build/zw-household`. 4 rows.

### 1. W-0533 Household kit switches the kits for real

After: W-0491 (wave T), W-0493 (wave U), W-0494 (wave V).

Done when: The kit switches on This node change what the box runs and what the menu shows. Individual stays locked on. A household of one exists for every person.

### 2. W-0575 Every node starts with every part; simulation jobs stop when nothing runs

Done when: Install on a clean machine: every part is on and no step asks for a node size. With no simulation running, watch the scheduler for ten minutes: no simulation job starts. Start a simulation: the jobs start again.

### 3. W-0579 Merge pages that do the same job; explanation inside the working page

Done when: Each pair on the comparison list is one page. Each old address redirects to the page that remains. No page holds explanation only. Longer teaching is in the Learn menu.

### 4. W-1032 Voyager: the sound server hangs; repair it on the box

Size: S.

Done when: The cause on Voyager is found and written in this row. After the repair wpctl status answers in less than one second, three times in a row and again after a restart of the box. The display of Voyager gets the device state from /workspace/device in less than one second. A test sound plays on the speaker of the box. If the install script caused the fault, the script is corrected so a new box does not have it.

## Lane 7: Media, content and workout

Branch `build/zw-media`. 6 rows.

### 1. W-0626 Exercise library as plain facts with a link field a person fills

After: W-0625 (wave V).

Done when: Open the exercise list: each entry has a name, the muscles and the equipment as plain facts, and an empty link field. Paste a public video address: it opens from the entry.

### 2. W-0627 Programs page: write, import, export, share with a household

After: W-0625 (wave V).

Done when: Write a program by hand. Export it to a file and import the file on a second account. Share the program with a household: a member sees it and can start it.

### 3. W-0628 Workout mode on TV and phone: one live session, large rest countdown, remote keys

After: W-0627 (wave W).

Done when: Start a session on the TV. The phone shows the same session. Finish a set with the remote: a large rest countdown runs on both screens. A second session cannot start while one is live.

### 4. W-0629 Voice: "done", "next" and "pause" work only during a session

After: W-0628 (wave W).

Done when: During a session say "done", "next" and "pause": each acts. With no session the same words do nothing.

### 5. W-0630 Progress history per exercise

After: W-0625 (wave V).

Done when: After three sessions open an exercise: a list and a chart show weight and repetitions by date.

### 6. W-0631 Conversation upkeep: compaction, a usage meter, an always-first guide

After: W-0588 (wave U).

Done when: Hold a long conversation in the drawer: older turns fold into a summary and later answers still use them. The drawer shows the usage of the conversation. A guide note marked always-first is sent first on every turn.

## Lane 8: Home, monitoring and single box

Branch `build/zw-home`. 6 rows.

### 1. W-0555 Screens and navigation parity (J-0049 to J-0054, J-0073 to J-0079)

Done when: Tab groups, an app launcher, an on-screen keyboard, system alerts and device control work on the display.

### 2. W-0587 Map pages: a read-only map with a list on phone, tablet and TV

Done when: Open a district map on a phone, a tablet and a TV: a read-only map and a list show, and no editor shows. On a desktop the editors still work.

### 3. W-0708 Learn drawer text for the personal, household, node and device pages

Size: M.

Done when: Open the Learn drawer on Calendar, Household, Node home, Sharing and Device settings. Each shows plain text written for that page, with how-to steps. A check lists every page row in registry/surfaces.js and fails when a page has no Learn entry.

### 4. W-0520 Assistant surfaces and documentation, module by module

After: W-0510 (wave T).

Done when: The app chat with browser speech to text and voice capture, the TV, the speaker and satellites, and phone channels each have a documented setup. Documentation ships with each module as it is built.

### 5. W-0553 Self-improvement lab, owner only

Done when: The assistant stages a change, checks it, and deploys it only after the owner approves, with backup and rollback.

### 6. W-0755 Workflow editor on the node

Done when: A person builds a routine with a trigger, two steps and one branch in the editor, saves it, runs it and sees each step's result on the chart.

## Lane 9: First start, installers and websites

Branch `build/zw-install`. 3 rows.

### 1. W-0814 Live mode: try Statecraft from the USB stick with no install

Done when: A PC started in live mode shows the shell. Its disk is unchanged after power off.

### 2. W-1025 The laptop on the E: drive runs as the fifth box and joins every wave close

Size: M.

Done when: Docker Desktop runs on the laptop. The app on the E: drive answers on localhost:8080 with 0 pending database changes and a current interface. The wave close updates it with the other four boxes and runs the practice proof on it. The Status tab lists it as box five with its code version.

### 3. W-1026 A Windows template made from the fifth box

After: W-1025 (wave W).

Size: L.

Done when: One written and scripted path installs the app on Windows from nothing to the first start screen. The desk runs it on the laptop in a clean folder and records each step and its time. What still needs a blank Windows machine is stated in this row.
