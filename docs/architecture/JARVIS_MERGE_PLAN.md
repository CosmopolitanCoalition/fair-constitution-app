# Jarvis merge plan: Voyager features into Statecraft on Defiant

Index of all documents: `docs/README.md`.

Status: draft for the operator. Written 2026-12-03 by the Defiant session.
Rule: the code is the authority. Facts below come from the live Voyager code (files dated 2026-11-18 and 2026-11-19) and the live Defiant box. Plan documents on Voyager are older than the code and are not used as fact.

## 1. Goal and finish line

Finish line: the operator says "Hey Jarvis" in the room. A webcam microphone on Defiant hears it. Jarvis answers aloud on the Defiant speakers. The answer comes from Statecraft, through the signed-in person's own permissions.

Order of work: first the wake word and voice reply (phase 1). Then the brain (phase 2). Then the screens (phase 3). Then every other feature (phase 4). Voyager keeps running until the parity gate (phase 5).

## 2. What exists today

Voyager (live, 192.168.1.210):
- Voice loop `voice/jarvis_voice_loop.py`: microphone, wake word (`pymicro_wakeword`, model `hey_jarvis`), record until quiet, Whisper, route, Piper speech. Follow-up window of 6 s. Stop word. The wake word during speech interrupts speech.
- Three small voice services in Docker (Wyoming protocol): Whisper `small-int8` on 10300, Piper `en_GB-alan-medium` on 10200, openWakeWord on 10400.
- Chat service `voice/chat_service.py`: one continuous conversation stored in SQLite, brain switch (Claude, Ollama, Opus) by voice, the "Claude Code" command line as the Claude brain.
- Fast intents `voice/fast_intents.py`: exact commands with no model (notes, tabs, call, devices, stop).
- Screen shell `jarvis-app/web/jarvis-shell.js`: one 2,509-line file, about 229 KB. Tabs: Jarvis chat, Chats, Notes, System, Phone, Calendar, Texts, Contacts, Mail, Media, Voice, Apps, Pipelines.
- Other services: softphone (baresip), media player (mpv), music library, display relay, HUD state, n8n workflows, Home Assistant link (Home Assistant itself runs on another box).
- About 8,000 lines of Python in `voice/`.

Defiant (live, 192.168.1.220), checked 2026-12-03:
- Statecraft stack healthy at commit `e021276a`. The assistant chat has a permission check and a phrase router. No model is attached yet.
- `sway`, `kodi`, `mpv`, `pipewire` and `wpctl` are installed. A PipeWire echo-cancel filter is already loaded.
- The default sound card is the built-in analog card. No capture or video device from the webcam was visible yet, because the webcam was being plugged in during the check.
- 7.7 GB memory, 4.1 GB available. Four cores. Intel graphics. No GPU for models.
- The account `administrator` has `sudo` and is in the `audio`, `video` and `docker` groups.

## 3. Rules that bind this plan

1. No credentials, media, transcripts or memory leave Voyager (two-flows ruling). Only code and design move. Keys are entered by the operator on Defiant.
2. Jarvis on Defiant acts only as the signed-in person and only with the rights that person holds (`AssistantAccess`). Single-user mode maps to the operator's own Statecraft user.
3. Private media folders are never read aloud, shown or sent to a cloud model. The Voyager rule is kept as written.
4. Nothing sends, posts, spends or deletes without a spoken or clicked yes from the operator.
5. Each Voyager feature is rebuilt as Statecraft code (Vue page, controller, service, route, test, work row). No Voyager file is run as a foreign program inside Statecraft after phase 4.
6. Voyager stays unchanged and running during phases 1 to 4. The microphone moves only at phase 5.

## 4. Phases

### Phase 0. Preconditions (operator and desk)
- Operator: webcam plugged in, Defiant speakers or a USB speaker chosen. The monitor has no speakers.
- Desk: confirm the webcam shows as an audio source (`arecord -l`, `wpctl status`). Confirm ports 10200, 10300, 10400 are free. Confirm memory headroom for Whisper.
- Operator: sign Claude in on Defiant (or enter an API key). The desk never types credentials.
- Desk: take a dated, data-free snapshot of the Voyager code (`voice/*.py`, `wake-arbiter`, `jarvis-app/web`, `telephony` test harness) into a folder outside the Statecraft tree. Record the file dates and hashes. Exclude `~/.jarvis_keys`, `.jarvis_media.json`, `chat.db`, `data/`, `library/`, `NOTES_EXPORT.md` and `STANDING_MEMORY.md`.

Done when: the webcam microphone records a test tone level, and the snapshot has a hash list with no secret match from the repo secret scan.

### Phase 1. Wake word and voice reply on Defiant (the finish line)
Build order:
1. Voice services on Defiant: Whisper, Piper, openWakeWord as a compose profile in this repo (`docker-compose.voice-assistant.yml`), with host-sized limits and no hard-coded ports in code.
2. Microphone path: webcam source through the existing PipeWire echo-cancel filter. Speaker as the echo-cancel sink.
3. Voice loop port: take the Voyager loop as the base. Change only paths, the Piper and Whisper hosts, and the state file location. Run it as a systemd service `statecraft-voice-loop` under the `administrator` session.
4. Brain for phase 1: the same split as Voyager. Fast local intents first. Free-form speech goes to Claude through the signed-in method from phase 0.
5. Spoken reply on the speakers. Wake word during speech interrupts. Stop word works.

Tests (the operator hears them):
- Say "Hey Jarvis": chime plays.
- Say "what time is it": Jarvis answers aloud.
- Say "stop" mid-answer: speech stops.
- Say "Hey Jarvis" over the answer: speech stops and a new turn starts.
- Ten minutes of room noise and TV sound: no false wake, no echo loop.

Done when all five pass on Defiant with Voyager's microphone unplugged from this test. Voyager stays on for its own use.

### Phase 2. Brain through Statecraft
- Replace the free-form route with `AssistantService`. The service checks the person's rights before every tool call.
- Attach the model endpoint (`ASSISTANT_ENDPOINT`, `ASSISTANT_MODEL`, `ASSISTANT_API_KEY`), entered by the operator. Claude first. Ollama is optional and small on this hardware.
- Port the one continuous conversation: Statecraft stores the turns per person, with a rolling summary and a Memory view that shows what is sent to the model.
- Port brain switching by voice ("switch to Claude", "use Opus").
- Fast intents move into a Statecraft intent table (code, not a script), so each intent is one row with a test.

Done when a spoken question about the demo ("how many seats does the legislature have") gets a Statecraft answer, and a request for another person's private data is refused.

### Phase 3. The screens, as Statecraft pages
The operator likes the Jarvis screens as they are. Each tab is rebuilt as a Vue page in the Statecraft design system and keeps its layout. Remote and voice navigation stay (arrow keys, OK, Back, Home, number keys).

Order (cheapest and most used first):
1. Jarvis chat (one conversation, Memory view).
2. Notes (sections, search, dictate, pin, archive).
3. System (CPU, memory, disks, containers, services; read only).
4. Apps and navigation (go home, open a tab by voice).
5. Calendar (day, week, month).
6. Chats (standing chats with role, brain and model).
7. Voice (recent runs, settings, answer style).
8. Phone, Texts, Contacts, Mail (each needs credentials entered by the operator; none are copied).
9. Media (library explorer, in-app player, full screen controls; the private mount stays hidden from the assistant).
10. Pipelines (read-only workflow viewer).

Display: a Sway session on Defiant starts a full-screen browser at the Statecraft URL. The wake-word card and the call card draw as an overlay page, not as a separate native window.

Done when each tab loads from Statecraft, passes its route test, and the Statecraft page parity list shows it.

### Phase 4. Remaining features and open-source work
1. Inventory table: every row of `surface_registry.py` (about 50 features) gets one of these labels: rebuilt, to rebuild, n8n workflow, Home Assistant only, plan only. The table lives in `work.json` as one row per feature.
2. Homebrew first: notes pipeline, call card, media click rules, picture-in-picture, TV volume duck, device control, place registry, dictation.
3. n8n workflows (pods, devices, tools) are read from the Voyager export and rebuilt as Statecraft workflow definitions that the in-house engine runs. No credentials are copied.
4. Smart home: Home Assistant stays the device layer. Statecraft calls it with a token the operator enters.
5. After the homebrew list is done: study open-source projects feature by feature and build in-house versions. Each study is one work row: source, license, feature list, and what is built.

### Phase 5. Parity gate and cutover
- Parity check: every Voyager voice phrase on the registry has a Defiant test, and every Voyager tab has a Defiant page.
- Operator moves the microphone and the TV or monitor from Voyager to Defiant.
- Voyager stays as backup for two weeks, then retires as a client. It later returns as a Defiant client under the two-flows ruling (W-0540 ready gate).
- The Vinculum touch screen is a separate screen with its own design. It starts after cutover.

## 5. Risks and checks

| Risk | Check |
|---|---|
| Whisper uses too much memory next to the demo stack | Measure after install. Lower the model size before anything else. |
| Reply delay of 2 to 5 s (a new `claude -p` process per turn) | Keep the process warm in phase 2. Speak the first sentence early. |
| Webcam microphone picks up the speaker | Echo-cancel filter and the 1.5 s quiet zone from the Voyager loop. |
| Whisper invents "Thank you" on silence | Port the Voyager silence filter. Test with a quiet room. |
| Two Jarvis boxes hear the same wake word | Use the Voyager wake arbiter, or keep only one microphone live at a time. |
| Phase 3 grows large (about 2,500 lines of shell) | One page per work row. Ship each page when its test passes. |
| Voyager code changes while we port | Snapshot has dates and hashes. Diff before each phase. |

## 6. Questions for the operator

1. Which speakers go on Defiant, and when? The monitor has none.
2. Claude on Defiant: command-line login or API key?
3. Should the Jarvis voice name stay `en_GB-alan-medium`?
4. Is the operator user in Statecraft the one Jarvis acts as in single-user mode?

## 7. Work rows

Phase rows go into `docs/plans/ui/tools/work.json` after the operator accepts this plan. No new markdown list is made.

## 8. Ported feature inventory (2026-12-09, from the code)

Built means the code is on Defiant. Seen means it was observed working on the box.

| Voyager feature | In Statecraft | State |
|---|---|---|
| Wake word, spoken replies, echo cancel, follow-up window, stop words | voice-assistant/statecraft_voice | Built. Seen by the operator. Defiant's mic setting bypasses echo cancel. |
| Live words while speaking (phrase by phrase, streaming engine, Whisper fallback) | loop.py, JarvisOverlay.vue | Built. Overlay seen. Not heard by voice. |
| Conversation panel with state and reply | JarvisOverlay.vue | Built. Seen. |
| Question and approval cards, by screen, remote or voice | Approvals.php, ask-approval.py | Built. Approval card and spoken reject seen. |
| Dictation to the scratch pad | loop.py | Built. Not seen. |
| Show any screen by voice, calendar views, scroll, back | VoiceCommands.php | Built. Show calendar, month view, box health seen. |
| Search, filter and open items in lists by voice | VoiceCommands.php, spokenAct.js | Built. Not seen. |
| Player that stays across screens: large, small, next, previous, skip | Player.vue | Built. No media connected. |
| Room volume, mute, microphone, camera (screen and voice) | RoomDevices.php, device-control | Built. Buttons seen working by the operator. One named owner only. |
| Call card and call words | CallCard.vue | Built. No softphone connected. |
| Remote control arrows and Back | remoteKeys.js | Built. Not tried with a remote. |
| Quiet room while listening | JarvisOverlay.vue (pauses media) | Built. Not seen. |
| Answer style by voice | VoiceCommands.php | Built. Not seen. |
| What is going on line for the model | AssistantService::rightNow | Built. No model connected. |
| System screen: programs, containers, services | Node/Health | Built. Seen. |
| Workflow viewer with step graph | Pipelines.vue | Built. No n8n connected. |
| Memory view, standing conversation | Personal/Jarvis | Built earlier. |
| Call a contact by name, read back, spoken yes | VoiceCommands.php | Built. No softphone connected. |
| TV and light words through Home Assistant (never locks) | VoiceCommands.php | Built. Not connected. |
| Switch between the main model and a local model by voice | AssistantService, Connected services | Built. No local model connected. |
| What is on my screen, read this | JarvisOverlay.vue, VoiceCommands.php | Built. Seen. |
| Dictation to the chat message box | VoiceAssistantApiController | Built. Not seen. |
| Subtitles, media tiles, autoplay | Player.vue, MediaController | Built. No media connected. |
| Echo cancel setup for a new box | voice-assistant/audio/10-echo-cancel.conf.example | Written. Not tried on a new box. |
| Admin command mode and the improvement lab (owner, on the box only) | host-admin/box_admin.py | Built. No web route. Needs a coding agent on the box to call it. |

| Guided setup for connected tools (Home Assistant first) | setupRecipes.js, ServiceSetup.vue | Built. No Home Assistant connected. |

| Tab groups; words panel place and opacity by voice | JarvisBar.vue, JarvisOverlay.vue | Built. |
| Open Home Assistant or Zabbix by voice | VoiceCommands.php, apps.py | Built. Neither connected. |
| Zabbix and Cloudflare guided setup | setupRecipes.js | Built. Neither connected. |
| Preview files for videos and folders; shown in tiles | media-tools/make_previews.py, MediaController | Built. |
| Playlist panel, go to a minute | Player.vue | Built. No media connected. |
| Save a question until there is more detail; bring saved ones back | VoiceCommands.php | Built. |

Operator rulings 2026-12-09: TVs and speakers are reached through Home Assistant only. No Voyager media is moved or copied. Kodi is replaced by the in-house media tools. Assistant behaviour and screen items are all to be ported.

Not ported yet: coding agent as the brain, standing chats with role and model and usage, compaction, screenshot on request, context priors,
mail from a real mailbox, music library and playlists, audio language choice, several libraries with a private one, volume lowering and speakers through Home Assistant, microphone arbitration.
