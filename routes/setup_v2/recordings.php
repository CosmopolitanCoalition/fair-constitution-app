<?php

use App\Http\Controllers\Rooms\MeetingRecordingController;
use Illuminate\Support\Facades\Route;

/*
 * Work row W-1119, lane 3: the recording of a call or a meeting. Loaded inside the 'web' group by routes/web.php, with
 * the other lane route files of this folder.
 *
 * Watching follows MeetingRecordings::mayWatch: a published recording is public, one of a private room is for its
 * members. Every act is signed in. Route names start with 'recordings.'.
 */

Route::get('/recordings', [MeetingRecordingController::class, 'index'])->middleware('throttle:60,1,recordings-list')->name('recordings.index');
Route::get('/recordings/rows', [MeetingRecordingController::class, 'rows'])->middleware('throttle:60,1,recordings-list')->name('recordings.rows');
Route::get('/recordings/{recording}', [MeetingRecordingController::class, 'show'])->whereUuid('recording')->middleware('throttle:60,1,recordings-page')->name('recordings.show');
// A player asks for many ranges of one file.
Route::get('/recordings/{recording}/file/{n}', [MeetingRecordingController::class, 'file'])->whereUuid('recording')->whereNumber('n')->middleware('throttle:600,1,recordings-file')->name('recordings.file');
Route::get('/recordings/{recording}/captions/{n}', [MeetingRecordingController::class, 'captions'])->whereUuid('recording')->whereNumber('n')->middleware('throttle:60,1,recordings-captions')->name('recordings.captions');

Route::middleware('auth')->group(function () {
    Route::post('/rooms/recording', [MeetingRecordingController::class, 'start'])->middleware('throttle:20,1,recording-turn')->name('recordings.start');
    Route::post('/rooms/recording/{recording}/part', [MeetingRecordingController::class, 'part'])->whereUuid('recording')->middleware('throttle:20,1,recording-turn')->name('recordings.part');
    // One piece each two seconds, and more after a lost connection.
    Route::post('/rooms/recording/{recording}/piece/{n}', [MeetingRecordingController::class, 'piece'])->whereUuid('recording')->whereNumber('n')->middleware('throttle:240,1,recording-piece')->name('recordings.piece');
    Route::post('/rooms/recording/{recording}/stop', [MeetingRecordingController::class, 'stop'])->whereUuid('recording')->middleware('throttle:30,1,recording-stop')->name('recordings.stop');
    Route::post('/recordings/{recording}/publish', [MeetingRecordingController::class, 'publish'])->whereUuid('recording')->middleware('throttle:20,1,recordings-act')->name('recordings.publish');
    Route::post('/recordings/{recording}/project', [MeetingRecordingController::class, 'project'])->whereUuid('recording')->middleware('throttle:20,1,recordings-act')->name('recordings.project');
    Route::delete('/recordings/{recording}', [MeetingRecordingController::class, 'destroy'])->whereUuid('recording')->middleware('throttle:20,1,recordings-act')->name('recordings.destroy');
});
