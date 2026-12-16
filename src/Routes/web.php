<?php
use Illuminate\Support\Facades\Route;
use HlsVideos\Http\Controllers\DirectUploadController;
use HlsVideos\Http\Controllers\HlsVideoController;
use HlsVideos\Http\Controllers\HlsFolderController;
use HlsVideos\Http\Controllers\HlsFolderVideoController;
use HlsVideos\Http\Controllers\VideoExportController;
use HlsVideos\Http\Controllers\CdnSwitchController;

$middleware = config('hls-videos.uploader_access_middleware') ? explode(',', config('hls-videos.uploader_access_middleware')) : [];

Route::name('hls.videos.')
    ->prefix('hls/videos')
    ->middleware(['web'])
    ->group(function () {
        Route::any('upload', [HlsVideoController::class, 'uploadVideo'])->name('upload');
    });

/*
| Direct-to-R2 signing routes.
|
| These hand out write access to the bucket, so unlike the legacy `upload`
| route above they sit INSIDE the configured access middleware. They also
| carry their own rate limit: the framework default of 60/minute is lower
| than the number of parts in a single large upload and would stall it.
*/

/*
| MP4 download of a library video (Mp4ExportService). These hand out the
| video unencrypted, so they sit behind their own middleware
| (exports.middleware), which the app must set to its dashboard auth.
*/
Route::middleware(config('hls-videos.exports.middleware', ['web']))
    ->name('hls.videos.exports.')
    ->prefix('hls/videos')
    ->group(function () {
        Route::get('{videoId}/exports', [VideoExportController::class, 'index'])->name('index');
        Route::post('{videoId}/exports', [VideoExportController::class, 'store'])->name('store');
        Route::get('exports/{exportId}/download', [VideoExportController::class, 'download'])
            ->whereNumber('exportId')
            ->name('download');
    });

/*
| Called by the player each time it switches CDN (Cloudflare <-> backup server).
| No `web` group: the page in the app's WebView has no session or CSRF token.
*/
Route::post('hls/videos/cdn-switch', [CdnSwitchController::class, 'store'])
    ->middleware(config('hls-videos.cdn_fallback.report.middleware', ['throttle:30,1']))
    ->name('hls.videos.cdn-switch');

/*
| Player debug logging (hls-videos:debug-player). Signed token in the body, no
| session: the page in the app's WebView has none.
*/
Route::post('hls/videos/player-log', [\HlsVideos\Http\Controllers\PlayerLogController::class, 'store'])
    ->middleware(config('hls-videos.player_debug.middleware', ['throttle:120,1']))
    ->name('hls.videos.player-log');

Route::get('/hls-videos/{video}/{quality}/download.zip', function ($video, $quality) {
    return HlsVideos\Services\VideoService::StreamVideoZip($video, $quality);
})->name('hls-videos.download-zip')->middleware('signed');

Route::name('hls.videos.direct.')
    ->prefix('hls/videos/direct')
    ->middleware(array_merge(
        ['web'],
        $middleware,
        ['throttle:'.config('hls-videos.direct_upload.throttle', '600,1')]
    ))
    ->group(function () {
        Route::post('init', [DirectUploadController::class, 'init'])->name('init');
        Route::post('{videoId}/sign-part', [DirectUploadController::class, 'signPart'])->name('sign-part');
        Route::get('{videoId}/parts', [DirectUploadController::class, 'parts'])->name('parts');
        Route::post('{videoId}/complete', [DirectUploadController::class, 'complete'])->name('complete');
        Route::post('{videoId}/abort', [DirectUploadController::class, 'abort'])->name('abort');
    });

Route::middleware($middleware)->group(function () {

    Route::name('hls.videos.')
        ->prefix('hls/videos')
        ->group(function () {

            Route::get('list', [HlsVideoController::class, 'list'])->name('list');
            Route::post('upload-from-server/{videoId}', [HlsVideoController::class, 'uploadFromServer'])->name('upload-from-server');
            Route::post('assign-video-to-module', [HlsVideoController::class, 'assignVideoToModule'])->name('assign-video-to-module');
            Route::get('video-options/{videoId?}', [HlsVideoController::class, 'getOptions'])->name('options');
            Route::get('video-progress/{videoId}', [HlsVideoController::class, 'getProgress'])->name('progress');
            Route::delete('video-delete/{videoId}', [HlsVideoController::class, 'deleteVideo'])->name('delete');
        });

    Route::name('hls.folders.')
        ->prefix('hls/folders')
        ->group(function () {

            Route::get('/list', [HlsFolderController::class, 'list'])->name('list');
            Route::get('/list-folders', [HlsFolderController::class, 'listFolders'])->name('list-folders');
            Route::get('/search', [HlsFolderController::class, 'search'])->name('search');
            Route::post('/create', [HlsFolderController::class, 'create'])->name('create');
            Route::post('/rename', [HlsFolderController::class, 'rename'])->name('rename');
            Route::delete('/delete', [HlsFolderController::class, 'delete'])->name('delete');
            Route::post('/move', [HlsFolderController::class, 'move'])->name('move');

            Route::name('videos.')->prefix('videos')->group(function () {

                Route::post('/move', [HlsFolderVideoController::class, 'move'])->name('move');
                Route::post('/copy', [HlsFolderVideoController::class, 'copy'])->name('copy');
                Route::post('/rename', [HlsFolderVideoController::class, 'rename'])->name('move');
                Route::delete('/delete', [HlsFolderVideoController::class, 'delete'])->name('delete');
            });
        });
});