<?php

use App\Http\Controllers\Rooms\LiveCaptionController;
use App\Http\Controllers\Rooms\MeetingTranscriptController;
use App\Http\Controllers\Rooms\TranscriptServiceController;
use Illuminate\Support\Facades\Route;

/*
 * Work row W-0967: transcription and translation of meetings. Loaded inside the 'web' group by
 * routes/web.php, with the other lane route files of this folder.
 *
 * Reading is public for a public body (its transcript is part of its public record) and is
 * throttled per address. MeetingTranscripts refuses a private room to anyone who is not a member.
 * Every act is signed in. Route names start with 'transcripts.'.
 */

Route::get('/rooms/transcript/panel', [MeetingTranscriptController::class, 'panel'])->middleware('throttle:120,1,transcript-panel')->name('transcripts.panel');
Route::get('/rooms/transcript/captions', [MeetingTranscriptController::class, 'captions'])->middleware('throttle:240,1,transcript-captions')->name('transcripts.captions');
Route::get('/transcripts/{transcript}', [MeetingTranscriptController::class, 'show'])->whereUuid('transcript')->middleware('throttle:60,1,transcript-page')->name('transcripts.show');
Route::get('/transcripts/{transcript}/lines', [MeetingTranscriptController::class, 'lines'])->whereUuid('transcript')->middleware('throttle:120,1,transcript-lines')->name('transcripts.lines');
Route::get('/transcripts/{transcript}/download', [MeetingTranscriptController::class, 'download'])->whereUuid('transcript')->middleware('throttle:20,1,transcript-download')->name('transcripts.download');

// Work row W-0935: live captions. Reading follows the transcript rule: public for a public body, members only for a private room.
// A page with captions on reads every two seconds.
Route::get('/rooms/captions', [LiveCaptionController::class, 'show'])->middleware('throttle:240,1,live-captions')->name('transcripts.live-captions');

Route::middleware('auth')->group(function () {
    Route::post('/rooms/captions/on', [LiveCaptionController::class, 'on'])->middleware('throttle:30,1,live-captions-turn')->name('transcripts.live-captions.on');
    Route::post('/rooms/captions/off', [LiveCaptionController::class, 'off'])->middleware('throttle:30,1,live-captions-turn')->name('transcripts.live-captions.off');
    Route::post('/rooms/transcript/on', [MeetingTranscriptController::class, 'on'])->middleware('throttle:30,1,transcript-turn')->name('transcripts.on');
    Route::post('/rooms/transcript/off', [MeetingTranscriptController::class, 'off'])->middleware('throttle:30,1,transcript-turn')->name('transcripts.off');
    // One piece for each few seconds of speech of one person: the limit leaves room for the shortest piece length.
    Route::post('/rooms/transcript/audio', [MeetingTranscriptController::class, 'audio'])->middleware('throttle:40,1,transcript-audio')->name('transcripts.audio');
    Route::post('/rooms/transcript/language', [MeetingTranscriptController::class, 'language'])->middleware('throttle:30,1,transcript-language')->name('transcripts.language');
    Route::post('/transcripts/{transcript}/lines/{line}/correct', [MeetingTranscriptController::class, 'correct'])->whereUuid(['transcript', 'line'])->middleware('throttle:60,1,transcript-correct')->name('transcripts.correct');
    Route::post('/transcripts/{transcript}/docket', [MeetingTranscriptController::class, 'docket'])->whereUuid('transcript')->middleware('throttle:20,1,transcript-docket')->name('transcripts.docket');
    Route::post('/transcripts/{transcript}/summary', [MeetingTranscriptController::class, 'summary'])->whereUuid('transcript')->middleware('throttle:10,1,transcript-summary')->name('transcripts.summary');
    Route::delete('/transcripts/{transcript}', [MeetingTranscriptController::class, 'destroy'])->whereUuid('transcript')->middleware('throttle:20,1,transcript-delete')->name('transcripts.destroy');

    // Work row W-1020: the transcription service and the translation service each level chose.
    Route::get('/transcript-services', [TranscriptServiceController::class, 'show'])->middleware('throttle:60,1,transcript-services')->name('transcripts.services');
    Route::get('/transcript-services/offers', [TranscriptServiceController::class, 'offers'])->middleware('throttle:60,1,transcript-services')->name('transcripts.services.offers');
    Route::post('/transcript-services/person', [TranscriptServiceController::class, 'person'])->middleware('throttle:30,1,transcript-services-save')->name('transcripts.services.person');
    Route::post('/transcript-services/household/{household}', [TranscriptServiceController::class, 'household'])->whereUuid('household')->middleware('throttle:30,1,transcript-services-save')->name('transcripts.services.household');
    Route::post('/transcript-services/offer', [TranscriptServiceController::class, 'offer'])->middleware('throttle:30,1,transcript-services-save')->name('transcripts.services.offer');
});
