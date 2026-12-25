<?php

use App\Http\Controllers\Personal\Api\CalendarApiController;
use App\Http\Controllers\Personal\Api\ConversationsApiController;
use App\Http\Controllers\Personal\Api\CrmApiController;
use App\Http\Controllers\Personal\Api\QuestionsApiController;
use App\Http\Controllers\Personal\Api\MailApiController;
use App\Http\Controllers\Personal\Api\NotesApiController;
use App\Http\Controllers\Personal\Api\ServicesApiController;
use App\Http\Controllers\Personal\Api\TasksApiController;
use App\Http\Controllers\Personal\Api\KioskTicketApiController;
use App\Http\Controllers\Personal\Api\VoiceAssistantApiController;
use Illuminate\Support\Facades\Route;

/*
| Personal workspace API, prefix /api/v1, stateless. Each route needs a bearer API key
| that carries the named scope. The key's owner is the only data any route can touch.
*/

Route::get('/ping', fn () => ['ok' => true, 'user' => request()->user()?->id])->middleware('api.key:calendar:read');

Route::middleware('api.key:calendar:read')->group(function () {
    Route::get('/calendars', [CalendarApiController::class, 'calendars']);
    Route::get('/events', [CalendarApiController::class, 'events']);
    Route::get('/availability', [CalendarApiController::class, 'availability']);
    Route::get('/slots', [CalendarApiController::class, 'slots']);
});
Route::middleware('api.key:calendar:write')->group(function () {
    Route::post('/events', [CalendarApiController::class, 'book']);
    Route::patch('/events/{id}', [CalendarApiController::class, 'change']);
    Route::post('/events/{id}/cancel', [CalendarApiController::class, 'cancel']);
    Route::put('/availability', [CalendarApiController::class, 'setAvailability']);
    Route::post('/events/sync', [CalendarApiController::class, 'sync']);
});

Route::middleware('api.key:tasks:read')->group(function () {
    Route::get('/projects', [TasksApiController::class, 'projects']);
    Route::get('/tasks', [TasksApiController::class, 'index']);
    // W-1109: a list of work. One list with its counts, the whole list as a file, one task with its history. {id} of a task is its id, or its number with ?project_id=.
    Route::get('/projects/{id}', [TasksApiController::class, 'project'])->whereUuid('id');
    Route::get('/projects/{id}/export', [TasksApiController::class, 'export'])->whereUuid('id');
    Route::get('/tasks/{id}', [TasksApiController::class, 'show']);
    Route::get('/tasks/{id}/history', [TasksApiController::class, 'history']);
});
Route::middleware('api.key:tasks:write')->group(function () {
    Route::post('/projects', [TasksApiController::class, 'createProject']);
    Route::post('/tasks', [TasksApiController::class, 'store']);
    Route::patch('/tasks/{id}', [TasksApiController::class, 'update']);
    Route::delete('/tasks/{id}', [TasksApiController::class, 'destroy']);
    Route::post('/tasks/sync', [TasksApiController::class, 'sync']);
    // W-1109: change a list, and bring a file of work in (a check first, then the write).
    Route::patch('/projects/{id}', [TasksApiController::class, 'updateProject'])->whereUuid('id');
    Route::post('/projects/import', [TasksApiController::class, 'import']);
    Route::post('/projects/{id}/import', [TasksApiController::class, 'import'])->whereUuid('id');
});

Route::middleware('api.key:notes:read')->get('/notes', [NotesApiController::class, 'index']);
Route::middleware('api.key:notes:write')->group(function () {
    Route::post('/notes', [NotesApiController::class, 'store']);
    Route::patch('/notes/{id}', [NotesApiController::class, 'update']);
    Route::delete('/notes/{id}', [NotesApiController::class, 'destroy']);
});

Route::middleware('api.key:assistant:chat')->group(function () {
    Route::get('/now', [\App\Http\Controllers\Personal\JarvisController::class, 'now']);
    Route::match(['get', 'put'], '/voice/settings', [\App\Http\Controllers\Personal\JarvisController::class, 'voiceSettings']);
    Route::get('/conversations', [ConversationsApiController::class, 'index']);
    Route::post('/conversations', [ConversationsApiController::class, 'store']);
    Route::get('/conversations/{id}', [ConversationsApiController::class, 'show']);
    Route::patch('/conversations/{id}', [ConversationsApiController::class, 'rename']);
    Route::delete('/conversations/{id}', [ConversationsApiController::class, 'destroy']);
    Route::post('/conversations/{id}/messages', [ConversationsApiController::class, 'send'])->middleware('throttle:30,1');
    Route::post('/conversations/{id}/compact', [ConversationsApiController::class, 'compact'])->middleware('throttle:6,1');
    // W-1113: the named assistants of the person and the shared ones of a household, an organization or a community.
    $ast = \App\Http\Controllers\Personal\Api\AssistantsApiController::class;
    Route::middleware('throttle:120,1,ast-api')->group(function () use ($ast) {
        Route::get('/assistants', [$ast, 'index']);
        Route::get('/assistants/shelf', [$ast, 'shelf']);
        Route::post('/assistants', [$ast, 'store'])->middleware('throttle:30,1,ast-api-make');
        Route::put('/assistants/{id}/mark', [$ast, 'mark'])->whereUuid('id');
        Route::get('/assistants/{id}/people', [$ast, 'people'])->whereUuid('id');
        Route::get('/assistants/{id}', [$ast, 'show'])->whereUuid('id');
        Route::patch('/assistants/{id}', [$ast, 'update'])->whereUuid('id');
        Route::delete('/assistants/{id}', [$ast, 'destroy'])->whereUuid('id');
        Route::get('/assistants/{id}/conversations', [$ast, 'conversations'])->whereUuid('id');
        Route::post('/assistants/{id}/conversations', [$ast, 'start'])->whereUuid('id')->middleware('throttle:30,1,ast-api-start');
        Route::post('/assistants/{id}/conversations/{conversation}/charge', [$ast, 'charge'])->whereUuid(['id', 'conversation']);
        Route::get('/assistants/{id}/memories', [$ast, 'memories'])->whereUuid('id');
        Route::post('/assistants/{id}/memories', [$ast, 'remember'])->whereUuid('id');
        Route::patch('/assistants/{id}/memories/{memory}', [$ast, 'decide'])->whereUuid(['id', 'memory']);
        Route::delete('/assistants/{id}/memories/{memory}', [$ast, 'forget'])->whereUuid(['id', 'memory']);
        Route::get('/assistant-conversations/{id}', [$ast, 'read'])->whereUuid('id');
        Route::post('/assistant-conversations/{id}/messages', [$ast, 'send'])->whereUuid('id')->middleware('throttle:30,1,ast-api-send');
        Route::patch('/assistant-conversations/{id}', [$ast, 'rename'])->whereUuid('id');
        Route::post('/assistant-conversations/{id}/compact', [$ast, 'compact'])->whereUuid('id')->middleware('throttle:6,1,ast-api-fold');
        Route::delete('/assistant-conversations/{id}', [$ast, 'remove'])->whereUuid('id');
        Route::post('/assistant-conversations/{id}/sensitive', [$ast, 'declare'])->whereUuid('id');
        Route::post('/assistant-conversations/{id}/people', [$ast, 'involve'])->whereUuid('id');
        Route::delete('/assistant-conversations/{id}/people/{person}', [$ast, 'release'])->whereUuid(['id', 'person']);
    });
    Route::get('/questions', [QuestionsApiController::class, 'index']);
    Route::post('/questions', [QuestionsApiController::class, 'store']);
    Route::post('/questions/{id}/answer', [QuestionsApiController::class, 'answer']);
});

// Work row W-0525: the tool registry for an automation workflow. It is the list the tools page shows.
// A workflow reads it with a key of the person, and may draft a tool: the draft is inactive until the owner approves it.
Route::middleware(['api.key:assistant:chat', 'throttle:60,1,tcs-api-catalog'])->get('/assistant/tool-catalog', [\App\Http\Controllers\Personal\Api\ToolCatalogApiController::class, 'index']);
Route::middleware(['api.key:approvals:request', 'throttle:20,1,tcs-api-draft'])->post('/assistant/tool-catalog/drafts', [\App\Http\Controllers\Personal\Api\ToolCatalogApiController::class, 'draft']);

Route::middleware('api.key:services:use')->prefix('svc')->group(function () {
    // W-0677: the node's own routines for the pipelines page. No outside service is called.
    Route::get('/pipelines', [\App\Http\Controllers\Personal\Api\PipelinesApiController::class, 'index']);
    Route::get('/pipelines/routines/{id}', [\App\Http\Controllers\Personal\Api\PipelinesApiController::class, 'chart'])->whereUuid('id');
    Route::get('/workflows', [ServicesApiController::class, 'workflows']);
    Route::get('/executions', [ServicesApiController::class, 'executions']);
    Route::get('/workflows/{id}', [ServicesApiController::class, 'workflow']);
    Route::get('/devices', [ServicesApiController::class, 'devices']);
    Route::post('/devices/act', [ServicesApiController::class, 'act'])->middleware('throttle:60,1');
    Route::get('/texts', [ServicesApiController::class, 'texts']);
    Route::post('/texts', [ServicesApiController::class, 'sendText'])->middleware('throttle:10,1');
    Route::get('/phone/status', [ServicesApiController::class, 'phoneStatus']);
    Route::post('/phone/dial', [ServicesApiController::class, 'dial'])->middleware('throttle:10,1');
    Route::post('/phone/{action}', [ServicesApiController::class, 'phoneAction'])->middleware('throttle:30,1');
});

Route::middleware('api.key:receptionist:use')->prefix('receptionist')->group(function () {
    $c = \App\Http\Controllers\Personal\Api\ReceptionistApiController::class;
    Route::get('/caller', [$c, 'caller']);
    Route::get('/types', [$c, 'appointmentTypes']);
    Route::get('/slots', [$c, 'slots']);
    Route::get('/appointments', [$c, 'appointments']);
    Route::post('/appointments', [$c, 'book'])->middleware('throttle:20,1,receptionist-book');
    Route::post('/appointments/{id}/change', [$c, 'change'])->middleware('throttle:20,1,receptionist-change');
    Route::post('/appointments/{id}/cancel', [$c, 'cancel'])->middleware('throttle:20,1,receptionist-cancel');
});
Route::middleware('api.key:calendar:read')->get('/receptionist/settings', [\App\Http\Controllers\Personal\Api\ReceptionistApiController::class, 'settings']);
Route::middleware('api.key:calendar:write')->put('/receptionist/settings', [\App\Http\Controllers\Personal\Api\ReceptionistApiController::class, 'saveSettings']);

Route::middleware('api.key:crm:read')->group(function () {
    Route::get('/contacts', [CrmApiController::class, 'contacts']);
    Route::get('/contacts/identify', [CrmApiController::class, 'identify']);
    Route::get('/contacts/{id}', [CrmApiController::class, 'show']);
    Route::get('/followups', [CrmApiController::class, 'followups']);
});
Route::middleware('api.key:crm:write')->group(function () {
    Route::post('/contacts', [CrmApiController::class, 'store']);
    Route::post('/contacts/sync', [CrmApiController::class, 'sync']);
    Route::patch('/contacts/{id}', [CrmApiController::class, 'update']);
    Route::post('/contacts/{id}/notes', [CrmApiController::class, 'addNote']);
    Route::post('/contacts/{id}/followups', [CrmApiController::class, 'addFollowup']);
    Route::post('/followups/{id}/complete', [CrmApiController::class, 'completeFollowup']);
});

// Lane group-contacts (W-0682): the contact lists of a household and of an organization, the sources of the contact pages, and copies both ways.
Route::middleware('api.key:crm:read')->prefix('group-contacts')->group(function () {
    $gc = \App\Http\Controllers\Personal\Api\GroupContactsApiController::class;
    Route::get('/sources', [$gc, 'sources'])->middleware('throttle:60,1,gct-sources');
    Route::get('/', [$gc, 'search'])->middleware('throttle:120,1,gct-search');
    Route::get('/{id}', [$gc, 'show'])->whereUuid('id')->middleware('throttle:120,1,gct-show');
});
Route::middleware('api.key:crm:write')->prefix('group-contacts')->group(function () {
    $gc = \App\Http\Controllers\Personal\Api\GroupContactsApiController::class;
    Route::post('/{type}/{group}', [$gc, 'store'])->where('type', 'household|organization')->whereUuid('group')->middleware('throttle:30,1,gct-add');
    Route::patch('/{id}', [$gc, 'update'])->whereUuid('id')->middleware('throttle:30,1,gct-change');
    Route::delete('/{id}', [$gc, 'destroy'])->whereUuid('id')->middleware('throttle:30,1,gct-remove');
    Route::post('/{id}/copy', [$gc, 'copy'])->whereUuid('id')->middleware('throttle:30,1,gct-copy');
    Route::post('/{id}/offer', [$gc, 'offer'])->whereUuid('id')->middleware('throttle:30,1,gct-offer');
});

Route::middleware('api.key:mail:read')->group(function () {
    Route::get('/mail/messages', [MailApiController::class, 'messages']);
    Route::get('/mail/messages/{id}', [MailApiController::class, 'show']);
    Route::get('/mail/counts', [MailApiController::class, 'counts']);
    Route::get('/mail/drafts', [MailApiController::class, 'drafts']);
});
Route::middleware('api.key:mail:write')->group(function () {
    Route::post('/mail/sync', [MailApiController::class, 'sync']);
    Route::patch('/mail/messages/{id}', [MailApiController::class, 'flag']);
    Route::post('/mail/drafts', [MailApiController::class, 'createDraft']);
    Route::post('/mail/drafts/{id}/request-send', [MailApiController::class, 'requestSend']);
});
Route::middleware('api.key:mail:send')->group(function () {
    Route::get('/mail/approved', [MailApiController::class, 'approved']);
    Route::post('/mail/drafts/{id}/sent', [MailApiController::class, 'markSent']);
});

// The voice loop on a node posts what it heard. The reply comes from AssistantService as the key's owner.
// Lane voice-sounds (W-0731, W-0743): the reply says how to confirm it (a sound, a sentence or both), and the loop reports its wake words.
Route::middleware(['api.key:assistant:voice', \App\Http\Middleware\AttachVoiceConfirm::class.':voice'])->post('/assistant/voice', [VoiceAssistantApiController::class, 'turn']);
Route::middleware('api.key:assistant:voice')->post('/assistant/wake-words', [\App\Http\Controllers\Personal\VoiceSoundsController::class, 'reportWakeWords'])->middleware('throttle:30,1,jv-vsn-wake');
// Lane F29-W1: a guided flow by voice. The loop posts the words and the closed token of the turn before. No words are kept.
Route::middleware(['api.key:assistant:voice', 'throttle:120,1,flw-api-spoken'])->post('/assistant/flows', [\App\Http\Controllers\Flows\SpokenFlowApiController::class, 'turn']);
Route::middleware(['api.key:assistant:voice', 'throttle:120,1,flw-api-spoken'])->get('/assistant/flows', [\App\Http\Controllers\Flows\SpokenFlowApiController::class, 'index']);
// Scheduled routine runs the room has not read aloud yet. Each is handed out once.
Route::middleware('api.key:assistant:voice')->post('/assistant/routines/unspoken', [\App\Http\Controllers\Personal\RoutinesController::class, 'unspoken']);
// Lane notifier (W-0736): the notifier lines the room has not said yet. Each is handed out once.
Route::middleware(['api.key:assistant:voice', 'throttle:120,1,ntf-api-unspoken'])->post('/assistant/notifier/unspoken', [\App\Http\Controllers\Personal\NotifierController::class, 'unspoken']);
// Lane monitoring (W-0724): a Zabbix server pushes problems here. The guard is the secret the node made for that one source, not an API key.
Route::middleware('throttle:120,1,mon-api-push')->post('/monitor/{source}/push', [\App\Http\Controllers\Personal\Api\MonitorPushController::class, 'push']);

// A build session asks for a yes and polls for it. Deciding happens on the owner's screen or by voice.
Route::middleware('api.key:approvals:request')->group(function () {
    Route::post('/approvals', [\App\Http\Controllers\Personal\Api\ApprovalsApiController::class, 'store'])->middleware('throttle:30,1');
    Route::get('/approvals/{id}', [\App\Http\Controllers\Personal\Api\ApprovalsApiController::class, 'show']);
});

// The voice loop reports what it hears so the screen can show it, and saves a dictation.
Route::middleware('api.key:assistant:voice')->group(function () {
    Route::post('/assistant/presence', [VoiceAssistantApiController::class, 'presence']);
    Route::post('/assistant/dictation', [VoiceAssistantApiController::class, 'dictation']);
});

// Lane people-at-screen (W-0538): the room loop proposes who is speaking, reads the tapped answer, and hands in a voice enrolment.
Route::middleware('api.key:assistant:voice')->group(function () {
    Route::post('/assistant/speaker', [\App\Http\Controllers\Personal\Api\SpeakerApiController::class, 'propose'])->middleware('throttle:120,1,pas-api-speaker');
    Route::get('/assistant/speaker/answer', [\App\Http\Controllers\Personal\Api\SpeakerApiController::class, 'answered'])->middleware('throttle:240,1,pas-api-answer');
    Route::get('/assistant/speaker/enrol', [\App\Http\Controllers\Personal\Api\SpeakerApiController::class, 'pending'])->middleware('throttle:60,1,pas-api-pending');
    Route::post('/assistant/speaker/enrol', [\App\Http\Controllers\Personal\Api\SpeakerApiController::class, 'enrol'])->middleware('throttle:10,1,pas-api-enrol');
});

// Lane brain-voices (W-0732): a voice display reports the voices installed on it, so each brain can speak with its own voice.
Route::middleware('api.key:assistant:voice')->post('/assistant/voices', [\App\Http\Controllers\Personal\Api\BrainVoicesApiController::class, 'voices'])->middleware('throttle:30,1,bvc-api-voices');

// Pairing by a short code. A new device has no key yet: it asks for a code, then polls with its own secret until a person approves.
Route::post('/devices/pair', [\App\Http\Controllers\Personal\Api\DevicePairingApiController::class, 'start'])->middleware('throttle:10,1,ifc-device-start');
Route::post('/devices/pair/poll', [\App\Http\Controllers\Personal\Api\DevicePairingApiController::class, 'poll'])->middleware('throttle:40,1,ifc-device-poll');
// Lane pair-surfaces (W-0532): a paired device proves its level on each call. S1 reads itself and sends a page to one screen, S2 reads what its owner shares.
Route::get('/device/self', [\App\Http\Controllers\Device\DeviceSelfController::class, 'whoami'])->middleware([\App\Http\Middleware\ProveDeviceLevel::class.':S1', 'throttle:60,1,prs-device-self']);
Route::get('/device/home', [\App\Http\Controllers\Device\DeviceSelfController::class, 'home'])->middleware([\App\Http\Middleware\ProveDeviceLevel::class.':S2', 'throttle:60,1,prs-device-home']);
Route::post('/device/show', [\App\Http\Controllers\Device\DeviceSelfController::class, 'show'])->middleware([\App\Http\Middleware\ProveDeviceLevel::class.':S1', 'throttle:30,1,prs-device-show']);

// A node's own display asks for a one-time sign-in link (TV kiosk mode). The key stays on the device.
Route::middleware('api.key:kiosk:login')->post('/kiosk/ticket', [KioskTicketApiController::class, 'ticket']);

// W-0547 - a telephone provider posts an inbound text here. No key: the token names the channel and the provider's signature is the guard.
Route::post('/outside/hook/{token}', [\App\Http\Controllers\Personal\OutsideController::class, 'hook'])->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:120,1,olc-hook');

// Lane twilio-calls (W-0622) - Twilio posts texts, calls and their reports here. No key: the token names the number and the X-Twilio-Signature is the guard.
Route::post('/outside/twilio/{token}/{event}/{call?}', [\App\Http\Controllers\Personal\TwilioHookController::class, 'handle'])
    ->where(['token' => '[A-Za-z0-9]{40}', 'event' => 'sms|sms-status|voice|dial|record|recording|call-status|bridge|assistant-pin|assistant|menu|attendant-lang|attendant|attendant-transfer|attendant-stream|room-code|room-wait|room-done', 'call' => '[0-9a-fA-F-]{36}'])
    ->middleware('throttle:240,1,twl-hook');
// The phone assistant (W-0622) - the stream bridge of this box posts the sound of what a caller said and gets the spoken answer. No key: the one-call mark that the call instructions gave the stream is the guard.
Route::post('/outside/phone-stream/{call}/turn', [\App\Http\Controllers\Personal\PhoneStreamController::class, 'turn'])
    ->whereUuid('call')->middleware('throttle:120,1,pha-stream');
// W-1118 - the same bridge brings a caller into a call of this box: it asks for the call server one time, and then every short while if the caller may stay. The same one-call mark is the guard.
Route::post('/outside/phone-stream/{call}/room', [\App\Http\Controllers\Personal\PhoneStreamController::class, 'room'])
    ->whereUuid('call')->middleware('throttle:240,1,pha-room');
// Work row W-0532 - the Alexa channel: a skill of the person posts each request here. The key of the person rides in the request (account linking).
Route::post('/assistant/alexa', [\App\Http\Controllers\Personal\Api\AlexaApiController::class, 'handle'])
    ->middleware([\App\Http\Middleware\AlexaAccessToken::class, 'api.key:assistant:alexa', 'throttle:60,1,prs-alexa']);
// room-behaviour lane (W-0562, W-0563): a microphone reports a wake word and its sound level, one room takes the turn, the answer goes to that room's screens, and the room's sound returns after.
Route::middleware('api.key:assistant:voice')->prefix('rooms')->group(function () {
    $rv = \App\Http\Controllers\Personal\Api\RoomVoiceApiController::class;
    Route::post('/wake', [$rv, 'wake'])->middleware('throttle:120,1,jv-rmb-wake');
    Route::post('/wake/{report}/decide', [$rv, 'decide'])->whereUuid('report')->middleware('throttle:240,1,jv-rmb-decide');
    Route::post('/turns/{turn}/answer', [$rv, 'answer'])->whereUuid('turn')->middleware('throttle:120,1,jv-rmb-answer');
    Route::post('/turns/{turn}/end', [$rv, 'end'])->whereUuid('turn')->middleware('throttle:120,1,jv-rmb-end');
});

// Lane assistant-modes (W-0733): the room voice loop reads the mode of its display, for the primed words and dictation.
Route::middleware('api.key:assistant:voice')->get('/assistant/mode', [\App\Http\Controllers\Personal\Api\AssistantModeApiController::class, 'show'])->middleware('throttle:120,1,amd-api-mode');

// Work row W-0629: the room voice loop asks whether the key's owner has a live workout. While one runs, "done", "next" and "pause" need no wake word.
Route::middleware('api.key:assistant:voice')->get('/assistant/workout', [\App\Http\Controllers\Personal\Api\WorkoutVoiceApiController::class, 'show'])->middleware('throttle:120,1,wkt-api-live');

// Lane voice-satellite (W-0726): a small board hears the wake word and sends the request to the node as audio. The node turns it into text, answers, and turns the answer into speech.
Route::middleware('api.key:assistant:voice')->prefix('assistant/satellite')->group(function () {
    $vst = \App\Http\Controllers\Personal\Api\VoiceSatelliteApiController::class;
    Route::get('/hello', [$vst, 'hello'])->middleware('throttle:30,1,vst-hello');
    Route::post('/audio', [$vst, 'audio'])->middleware('throttle:900,1,vst-audio');
    Route::post('/turn', [$vst, 'turn'])->middleware([\App\Http\Middleware\AttachVoiceConfirm::class.':voice', 'throttle:30,1,vst-turn']);
    Route::post('/speak', [$vst, 'speak'])->middleware('throttle:60,1,vst-speak');
});
