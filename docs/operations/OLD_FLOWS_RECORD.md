# The flows of the earlier assistant, and what does each job now

Last changed: 2026-12-23. Work row W-0677.

The earlier assistant of the owner ran its flows in an outside workflow program (n8n).
That program held 71 flows. This record lists each flow by its name and its purpose, and names
what does that job in Statecraft now. The box needs no outside workflow program for any of them.

How this record was made:

- The names and the step kinds of the flows were read from the archive of the earlier box. Only
  flow definitions were read. No key, no address, no number and no message was copied.
- The equivalents were checked against the code of this repository on the date above.
- No flow file was imported. Each job was built again inside the app (operator word of 2026-12-23).

The column "State then" says whether the flow was switched on in the outside program.
The column "Kind" says what the equivalent is: a routine template (page `/workspace/routines`),
an assistant tool (page `/settings/tools`), a built-in feature, or none.

Each routine template starts in three ways: by its button on the routines page, at a time of day
that the person sets, and by its words for the voice. A template that needs an account is added
switched off, with a note that says what to connect. It can be switched on after the account is
connected under Connected services.

## 1. Pods (the dashboard reads)

| Old flow | What it did | State then | Equivalent now | Kind |
|---|---|---|---|---|
| Pod: calendar (six weeks, every calendar) | Read every calendar for six weeks. | on | `calendar_weeks`, "Six weeks ahead". Words: six weeks ahead. | routine template |
| Pod: communications (flagged, due, unread, spam counts) | Counted mail by state in two mail accounts. | on | `mail_overview`, "Mail overview". Words: mail overview. Needs a mail account. | routine template |
| Pod: projects (plans, buckets, tasks, to-do) | Read the plans and the open tasks. | on | `projects_overview`, "Projects and tasks". Words: projects and tasks. | routine template |
| Pods: today dashboard data | Read now and next, the schedule, projects, mail, servers, messages, bookings and the brief. | on | `today_board`, "Today at a glance". Words: today at a glance. | routine template |
| Pod capability probe, counts only | A test of the pod reads. | off | Not needed. The four templates above are tested by `RoutinePackTest`. | none needed |

## 2. Tools (devices and media)

| Old flow | What it did | State then | Equivalent now | Kind |
|---|---|---|---|---|
| Tool: devices | Switched a home device on or off through Home Assistant. | on | `device_switch`, "Switch a device". Words: switch my device. Tool `pac_device`. Needs a device. | routine template and tool |
| Tool: tv | Power, volume, input, playback and remote keys of one television. | on | `television`, "Television remote". Words: television remote. Needs a device. | routine template |
| Tool: Kodi play | Searched the library and played a title on a television. | on | `film_time`, "Play a film". Words: film time. Tool `play`. Needs the media folder. | routine template and tool |
| Tool: play (room and device aware) | Played music on the speaker of a room. | on | `play_in_room`, "Play in a room". Words: play my music. Tools `mus_find`, `mus_play`. Needs the media folder. | routine template and tools |
| Tool: transport | Stop, pause, resume, next, previous and volume on the device that plays. | on | `sound_remote`, "Sound remote". Words: sound remote. Tools `play`, `pause`, `next`, `volume`. | routine template and tools |

## 3. The assistant core

| Old flow | What it did | State then | Equivalent now | Kind |
|---|---|---|---|---|
| Jarvis intake (executive entry point) | Took the words of the person and sent them to a journal, a note, a waiting list, a status read or a question for a model. | on | The assistant of the box (`AssistantService`). Tools `journal`, `server_status`, `nvc_problems`. Waiting questions are on `/workspace/questions`. | built-in feature |
| Jarvis decide (scoring step) | Chose the tool for a sentence. | on | The assistant chooses the tool itself. `AssistantAccess` checks each call. | built-in feature |
| Jarvis executive decision (second chance) | A second choice of the tool, with a guard against hidden instructions. | on | The same. Text that was read is data (`SecurityHiddenInstructionsTest`). | built-in feature |
| Jarvis morning briefing | Every day at 07:00, and on request: the open machine problems and the brief. | on | `morning_brief`, "Morning brief" (words: good morning) and `machine_check`, "Morning machine check" (words: machine check). Tool `briefing`. | routine templates and tool |
| Jarvis ping (build test) | Answered that the program was up. | on | Not needed. The box has its own health page and the tool `server_status`. | none needed |
| Jarvis: contacts (list, who, add number, calling endpoints) | Found a contact and the lines to reach it. | on | Tool `contacts`. Page `/workspace/contacts`. | tool |
| Jarvis: Twilio message history (read only) | Read the texts of a number for the texts page. | on | Page `/workspace/texts`. Voice: read my texts. | built-in feature |
| Create the Routines calendar, one use | Made one calendar. | off | Not needed. Routines keep their own times. | none needed |

## 4. Channels in (how words reached the assistant)

| Old flow | What it did | State then | Equivalent now | Kind |
|---|---|---|---|---|
| Channel: Alexa in | An Alexa skill sent the words to the assistant. It also found music and used the transport. | on | The Alexa channel of the box (`POST /api/v1/assistant/alexa`, setup recipe `alexa`). The words reach the same tools as a room microphone. Template `alexa_brief`, "Short briefing for Alexa" (words: short briefing) is made to be asked through the skill. Needs the Alexa skill. | built-in feature and routine template |
| Channel: Twilio voice call answer, and voice call turns | A call from an allowed number talked to the assistant. | off | Call rule "The assistant answers my own call" on the Phone numbers page (`TwilioVoice`). The caller keys in the display PIN first. | built-in feature |
| Channel: Twilio SMS in | A text from an allowed number was answered by the assistant. | off | A text arrives in the thread list on `/workspace/texts`. The assistant does not answer a text by itself. See "What is left". | partly |
| Channel: Telegram in | A Telegram message from an allowed chat was answered by the assistant. | off | None for messages in. Out: template `telegram_my_day` and tool `chn_send`. See "What is left". | partly |
| Channel: WhatsApp in | A WhatsApp message from an allowed number was answered by the assistant. | off | None for messages in. Out: template `whatsapp_my_day` and tool `chn_send`. See "What is left". | partly |
| Channel: Email in, save only | Read a mailbox and saved each mail to a file. | off | Connected mailboxes and the mail address on the box. Tool `inbox_summary`. | built-in feature |

## 5. Channels out

| Old flow | What it did | State then | Equivalent now | Kind |
|---|---|---|---|---|
| Outbound gateway: SMS | Sent an approved text. An unapproved one was kept as a draft. | off | Tool `texts`. Templates `text_person`, "Text a person" (words: send my text) and `text_my_day`, "My day by text" (words: text me my day). Each send asks first. Needs a text service. | tool and routine templates |
| Outbound gateway: call | Placed an approved call. | off | Tool `phone`. Template `call_person`, "Call a person" (words: place my call). Each call asks first. Needs a softphone service. | tool and routine template |
| Outbound gateway: Telegram | Sent an approved Telegram message. | off | Tool `chn_send`, "Send on a messaging channel". Template `telegram_my_day`, "My day on Telegram" (words: send my day to telegram). Each send asks first. Needs the Telegram bot. | tool and routine template |
| Outbound gateway: WhatsApp | Sent an approved WhatsApp message. | off | Tool `chn_send`. Template `whatsapp_my_day`, "My day on WhatsApp" (words: send my day to whatsapp). Each send asks first. Needs the WhatsApp Business number. | tool and routine template |
| Outbound gateway: email | Sent an approved mail. | off | Tool `draft_mail`. Voice: send an email to a contact, saying the words. | tool |

## 6. Telephony

| Old flow | What it did | State then | Equivalent now | Kind |
|---|---|---|---|---|
| Telephony: inbound texts per number | Checked the sender, wrote the text to an inbox file, sent a notice to the owner's telephone, updated the contact, sent an automatic reply, and let the owner text a person through the line. | on (and a test build) | A text joins the thread of the sender on `/workspace/texts` (`TwilioChannel`, `OutsideThreads`), with the contact card. A reply goes out from the same page. Not built: the automatic reply and the relay by text. See "What is left". | partly |
| Telephony: inbound voice per number | A greeting for each line, a menu, questions to the caller (who, about what), screening, voicemail. | on (and a test build) | Call rules on the Phone numbers page (`TelephoneRoutes`): ring my devices, forward, phone system, voicemail, the assistant for the owner's own call, and the new rule "A spoken menu" (key 1 rings the devices, key 2 leaves a message). The voicemail greeting is set for each number. Not built: the questions to the caller. See "What is left". | built-in feature, partly |
| Telephony: live consult | Held the caller, asked the owner on any screen, then connected the call, took a message or called back. | on (and a test build) | The rule "Ring my devices" rings every device of the owner in rounds, then takes a voicemail. Not built: the hold with a question to the owner. See "What is left". | partly |
| Telephony: softphone dial-out | Placed a call from the box to the telephone network. | on (and a test build) | Tool `phone`, template `call_person`, and the call button of a conversation on `/workspace/texts`. | tool and routine template |
| Twilio test line: SMS, voice menu | A test number: a text was echoed, a call heard a menu with two keys. | on | The call rule "A spoken menu" (`TwilioVoice::menuKey`, test `TwilioCallsTest::test_the_spoken_menu_rings_the_devices_on_key_one_and_takes_a_message_otherwise`). | built-in feature |
| Voice agent v5, and its test build | A telephone receptionist: knew the caller, offered free times, booked, moved and cancelled appointments, took messages. | on | The receptionist of the box (`ReceptionistApiController`, key scope `receptionist:use`, page `/workspace/receptionist`). | built-in feature |
| Voice comparison test call; Voice tool check | Tests of voices and of the program itself. | off | Not needed. | none needed |

## 7. Provider gateways and their tests

| Old flow | What it did | State then | Equivalent now | Kind |
|---|---|---|---|---|
| Cloudflare DNS gateway: read zones, patch one record | Changed one DNS record through a fixed, narrow call. | off | The connected service Cloudflare and the addresses and domains part of the box (commands `mesh:dns-token`, `node:tunnel-token-in`). | built-in feature |
| Azure ARM gateway: one resource group, no delete | Narrow calls to a cloud account. | off | None. The tool `admin` ("Provider admin") is in the tool catalog as planned and is not built. See "What is left". | none |
| TEMP test: Azure (seven flows: read-only check, cost breakdown, daily run rate, disk and VM detail, disks and snapshots, network cards and restore points, role assignments) | Read-only tests of a cloud account. | off | Not needed. One-time tests. | none needed |
| TEMP test: Google read-only check; Google Drive and YouTube Analytics; Google calendar and contacts capability test | Read-only tests of a Google account. | off | Not needed. The connected service Google has its own check on the setup page. | none needed |
| TEMP test: Microsoft read-only check; Booking capability test; Calendar read test, times only | Read-only tests of a Microsoft account. | off (the calendar test: on) | Not needed. The connected service Microsoft has its own check on the setup page. | none needed |
| Remove my test events and contacts | Removed the rows a test made. | off | Not needed. | none needed |
| TEMP test: Twilio and Cloudflare read-only; Twilio read-only list; Twilio messaging services read-only; Twilio message and alert diagnostics | Read-only tests of the text and call account. | off | Not needed. The Phone numbers page reads the numbers of the account. | none needed |
| Twilio number search (five flows) | Looked for numbers to buy. | off | Not needed. A number is bought at the provider and added on the Phone numbers page. | none needed |
| Twilio buy a number (two flows); set webhooks for a number; add a number to a messaging service | One-time setup of numbers. | off | The Phone numbers page adds a number and shows the hook addresses to set at the provider. | built-in feature |
| Twilio outbound call to the owner; outbound test text to the owner; outbound text and call to the owner | One-time tests of a call and a text. | off | Templates `call_person` and `text_person`. | routine templates |

## Count

71 flows: 5 pods, 5 tools, 8 of the assistant core, 7 channels in, 1 outbound gateway (5 arms),
13 of telephony (4 flows, their 4 test builds, the test line, the voice agent, its test build and
2 voice tests), and 32 gateways, tests and one-time flows.

## The templates of this row

Wave P (2026-12-23): `calendar_weeks`, `mail_overview`, `projects_overview`, `today_board`,
`machine_check`, `device_switch`, `television`, `film_time`, `play_in_room`, `sound_remote`.

Wave Q (2026-12-23): `text_my_day`, `telegram_my_day`, `whatsapp_my_day`, `text_person`,
`call_person`, `alexa_brief`. Also the tool `chn_send` and the call rule "A spoken menu".

Tests: `tests/Feature/RoutinePackTest.php` and `tests/Feature/TwilioCallsTest.php`.

## What is left

These parts of the old flows have no equivalent yet. Each one is named here so that it is not lost.

1. A message in on Telegram, on WhatsApp or by text that the assistant answers by itself. The old
   flows for this were built and never switched on. A sender number of a text can be faked, so the
   telephone call path of the box asks for a PIN. The owner decides whether a message path is wanted.
2. The automatic reply to a text from a person, and the relay "text a person through my line by text".
3. Questions to a caller before the call rings (who is calling, about what), and the hold of a
   caller while the owner is asked on a screen.
4. Narrow calls to a cloud account (the tool `admin`).
