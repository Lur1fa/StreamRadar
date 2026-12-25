<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\AlertController;
use App\Http\Controllers\AlertPresetController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\OidcController;
use App\Http\Controllers\Auth\SetupController;
use App\Http\Controllers\BlacklistController;
use App\Http\Controllers\BrowseController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\ChannelController;
use App\Http\Controllers\ChatController;
use App\Http\Controllers\ClipController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\FollowingController;
use App\Http\Controllers\HistoryController;
use App\Http\Controllers\NotificationDestinationController;
use App\Http\Controllers\RelayController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\SyncController;
use App\Http\Controllers\TrackingController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\VideoController;
use App\Http\Controllers\WatchController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Public (guest) routes
|--------------------------------------------------------------------------
| Login, SSO hand-off and the one-time first-admin setup. Everything else
| requires an authenticated session.
*/
Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'show'])->name('login');
    Route::post('/login', [LoginController::class, 'login'])->middleware('throttle:login')->name('login.attempt');

    Route::get('/auth/oidc/redirect', [OidcController::class, 'redirect'])->middleware('throttle:oidc')->name('oidc.redirect');
    Route::get('/auth/oidc/callback', [OidcController::class, 'callback'])->middleware('throttle:oidc')->name('oidc.callback');

    Route::get('/setup', [SetupController::class, 'show'])->name('setup.show');
    Route::post('/setup', [SetupController::class, 'store'])->middleware('throttle:setup')->name('setup.store');
});

Route::post('/logout', [LoginController::class, 'logout'])->middleware('auth')->name('logout');

/*
|--------------------------------------------------------------------------
| Every signed-in account, working on its own data
|--------------------------------------------------------------------------
| Tracking, alerts, blacklist, history and streams belong to the account.
| Records are resolved for the signed-in account only (see BelongsToOwner),
| so another account's record is a 404 here.
*/
Route::middleware('auth')->group(function () {
    // These redirects keep one-shot flash messages alive for the page they land on.
    Route::get('/', function () {
        session()->reflash();

        return redirect()->route('following.index');
    })->name('dashboard');

    // Tracking
    Route::get('/tracking', function (Request $request) {
        session()->reflash();

        return redirect()->route($request->query('tab') === 'channels' ? 'following.channels' : 'following.categories');
    })->name('tracking.index');
    Route::get('/tracking/search', [TrackingController::class, 'searchCategories'])->middleware('throttle:twitch-search')->name('tracking.search');
    Route::post('/tracking/categories', [TrackingController::class, 'storeCategory'])->middleware('throttle:follow')->name('tracking.store-category');
    Route::put('/tracking/categories/{category}', [TrackingController::class, 'updateCategory'])->middleware('throttle:follow')->name('tracking.update-category');
    Route::delete('/tracking/categories/{category}', [TrackingController::class, 'destroyCategory'])->name('tracking.destroy-category');
    Route::post('/tracking/categories/{category}/sync', [TrackingController::class, 'syncCategory'])->middleware('throttle:sync')->name('tracking.sync-category');
    Route::post('/tracking/tag-filters', [TrackingController::class, 'storeTagFilter'])->middleware('throttle:follow')->name('tracking.store-tag-filter');
    Route::put('/tracking/tag-filters/{tagFilter}', [TrackingController::class, 'updateTagFilter'])->middleware('throttle:follow')->name('tracking.update-tag-filter');
    Route::delete('/tracking/tag-filters/{tagFilter}', [TrackingController::class, 'destroyTagFilter'])->middleware('throttle:follow')->name('tracking.destroy-tag-filter');
    Route::post('/tracking/channels', [TrackingController::class, 'storeChannel'])->middleware('throttle:follow')->name('tracking.store-channel');
    Route::delete('/tracking/channels/by-login/{login}', [TrackingController::class, 'destroyChannel'])->name('tracking.destroy-channel');

    // Alerts
    Route::get('/alerts', [AlertController::class, 'index'])->name('alerts.index');
    Route::post('/alerts', [AlertController::class, 'store'])->middleware('throttle:follow')->name('alerts.store');
    Route::put('/alerts/{alert}', [AlertController::class, 'update'])->middleware('throttle:follow')->name('alerts.update');
    Route::post('/alerts/{alert}/duplicate', [AlertController::class, 'duplicate'])->name('alerts.duplicate');
    Route::delete('/alerts/{alert}', [AlertController::class, 'destroy'])->name('alerts.destroy');
    Route::post('/alerts/presets', [AlertPresetController::class, 'store'])->name('alert-presets.store');
    Route::put('/alerts/presets/{preset}', [AlertPresetController::class, 'update'])->name('alert-presets.update');
    Route::delete('/alerts/presets/{preset}', [AlertPresetController::class, 'destroy'])->name('alert-presets.destroy');
    Route::post('/alerts/presets/{preset}/apply', [AlertPresetController::class, 'apply'])->name('alert-presets.apply');

    // Blacklist
    Route::get('/blacklist', [BlacklistController::class, 'index'])->name('blacklist.index');
    Route::post('/blacklist', [BlacklistController::class, 'store'])->middleware('throttle:follow')->name('blacklist.store');
    Route::delete('/blacklist/{blacklist}', [BlacklistController::class, 'destroy'])->middleware('throttle:follow')->name('blacklist.destroy');

    // History
    Route::get('/history', [HistoryController::class, 'index'])->name('history.index');
    Route::delete('/history', [HistoryController::class, 'clear'])->name('history.clear');

    // Sync (the account's own data)
    Route::get('/sync/status', [SyncController::class, 'status'])->name('sync.status');
    Route::post('/sync', [SyncController::class, 'trigger'])->middleware('throttle:sync')->name('sync.trigger');

    // Settings: the account's own filters and appearance.
    // Installation settings in the same request are accepted from administrators only.
    Route::get('/settings', [SettingsController::class, 'index'])->name('settings.index');
    Route::put('/settings', [SettingsController::class, 'update'])->middleware('throttle:follow')->name('settings.update');

    // Where the account's alerts go
    Route::post('/settings/destinations', [NotificationDestinationController::class, 'store'])->name('destinations.store');
    Route::put('/settings/destinations/{destination}', [NotificationDestinationController::class, 'update'])->name('destinations.update');
    Route::delete('/settings/destinations/{destination}', [NotificationDestinationController::class, 'destroy'])->name('destinations.destroy');
    Route::post('/settings/destinations/{destination}/test', [NotificationDestinationController::class, 'test'])->middleware('throttle:settings-tests')->name('destinations.test');

    Route::get('/account', [AccountController::class, 'show'])->name('account.show');
    Route::put('/account/password', [AccountController::class, 'updatePassword'])->middleware('throttle:account-password')->name('account.password');

    // Browse top categories
    Route::get('/browse', [BrowseController::class, 'index'])->middleware('throttle:browse')->name('browse.index');
    Route::get('/browse/more', [BrowseController::class, 'more'])->middleware('throttle:browse')->name('browse.more');

    // Following: live channels, their videos, clips and planned streams, categories and channels
    Route::get('/following', [FollowingController::class, 'index'])->middleware('throttle:browse')->name('following.index');
    Route::get('/following/videos', [FollowingController::class, 'videos'])->middleware('throttle:browse')->name('following.videos');
    Route::get('/following/videos/more', [FollowingController::class, 'moreVideos'])->middleware('throttle:browse')->name('following.more-videos');
    Route::get('/following/clips', [FollowingController::class, 'clips'])->middleware('throttle:browse')->name('following.clips');
    Route::get('/following/clips/more', [FollowingController::class, 'moreClips'])->middleware('throttle:browse')->name('following.more-clips');
    Route::get('/following/schedule', [FollowingController::class, 'schedule'])->middleware('throttle:browse')->name('following.schedule');
    Route::get('/following/channels', [FollowingController::class, 'channels'])->middleware('throttle:browse')->name('following.channels');
    Route::get('/following/categories', [FollowingController::class, 'categories'])->name('following.categories');
    Route::get('/following/categories/all', [DashboardController::class, 'index'])->name('following.all');

    // Category page with language and tag filters
    Route::get('/category/{slug}', [CategoryController::class, 'show'])->where('slug', '[a-z0-9-]{1,100}')->middleware('throttle:browse')->name('category.show');
    Route::get('/category/{slug}/more', [CategoryController::class, 'more'])->where('slug', '[a-z0-9-]{1,100}')->middleware('throttle:browse')->name('category.more');
    Route::get('/category/{slug}/clips', [CategoryController::class, 'moreClips'])->where('slug', '[a-z0-9-]{1,100}')->middleware('throttle:browse')->name('category.more-clips');

    // Search channels, categories and live streams
    Route::get('/search', [SearchController::class, 'index'])->middleware('throttle:browse')->name('search.index');
    Route::get('/search/more', [SearchController::class, 'more'])->middleware('throttle:browse')->name('search.more');

    // Channel page (search must precede {login})
    Route::get('/channel', [ChannelController::class, 'search'])->name('channel.search');
    Route::get('/channel/{login}', [ChannelController::class, 'show'])->middleware('throttle:browse')->name('channel.show');
    Route::get('/channel/{login}/videos', [ChannelController::class, 'moreVideos'])->middleware('throttle:browse')->name('channel.videos');
    Route::get('/channel/{login}/clips', [ChannelController::class, 'moreClips'])->middleware('throttle:browse')->name('channel.clips');

    // Past broadcast page
    Route::get('/videos/{id}', [VideoController::class, 'show'])->where('id', '[0-9]{1,20}')->middleware('throttle:browse')->name('video.show');
    Route::put('/videos/{id}/position', [VideoController::class, 'savePosition'])->where('id', '[0-9]{1,20}')->middleware('throttle:watch')->name('video.save-position');
    Route::delete('/videos/{id}/position', [VideoController::class, 'forgetPosition'])->where('id', '[0-9]{1,20}')->name('video.forget-position');

    // Clip page
    Route::get('/clip/{slug}', [ClipController::class, 'show'])->where('slug', '[A-Za-z0-9_-]{1,100}')->middleware('throttle:browse')->name('clip.show');

    // Live playback: playlists for the player (chunks go through /relay/v/).
    // master.m3u8 must precede the {variant}.m3u8 route.
    Route::middleware('throttle:watch')
        ->where(['login' => '[A-Za-z0-9_]{1,25}', 'variant' => '[a-z0-9_]{1,32}'])
        ->group(function () {
            Route::get('/watch/live/{login}/master.m3u8', [WatchController::class, 'master'])->name('watch.master');
            Route::get('/watch/live/{login}/state', [WatchController::class, 'state'])->name('watch.state');
            Route::get('/watch/live/{login}/rewind', [WatchController::class, 'rewind'])->name('watch.rewind');
            Route::get('/watch/live/{login}/{variant}.m3u8', [WatchController::class, 'variant'])->name('watch.variant');
        });

    // Past broadcasts (VODs): playlists for the player; master.m3u8 precedes {variant}.m3u8.
    Route::middleware('throttle:watch')
        ->where(['id' => '[0-9]{1,20}', 'variant' => '[a-z0-9_]{1,32}'])
        ->group(function () {
            Route::get('/watch/video/{id}/master.m3u8', [WatchController::class, 'vodMaster'])->name('watch.vod.master');
            Route::get('/watch/video/{id}/extras', [WatchController::class, 'vodExtras'])->name('watch.vod.extras');
            Route::get('/watch/video/{id}/{variant}.m3u8', [WatchController::class, 'vodVariant'])->name('watch.vod.variant');
        });

    // Clips: relayed MP4 sources as JSON for the native player.
    Route::get('/watch/clip/{slug}', [WatchController::class, 'clip'])
        ->middleware('throttle:watch')
        ->where('slug', '[A-Za-z0-9_-]{1,100}')
        ->name('watch.clip');

    // Chat: bootstrap (badges, emotes, recent messages) and presence heartbeat.
    Route::middleware('throttle:chat')
        ->where(['login' => '[A-Za-z0-9_]{1,25}'])
        ->group(function () {
            Route::get('/chat/{login}/bootstrap', [ChatController::class, 'bootstrap'])->name('chat.bootstrap');
            Route::post('/chat/{login}/presence', [ChatController::class, 'presence'])->name('chat.presence');
        });
    Route::get('/chat/rooms', [ChatController::class, 'rooms'])
        ->middleware('throttle:chat')
        ->name('chat.rooms');
    Route::get('/chat/user', [ChatController::class, 'user'])
        ->middleware('throttle:chat')
        ->name('chat.user');
    Route::get('/chat/paints', [ChatController::class, 'paints'])
        ->middleware('throttle:chat')
        ->name('chat.paints');
    Route::get('/chat/personal-emotes', [ChatController::class, 'personalEmotes'])
        ->middleware('throttle:chat')
        ->name('chat.personal-emotes');
    Route::get('/chat/avatar', [ChatController::class, 'avatar'])
        ->middleware('throttle:chat')
        ->name('chat.avatar');
    Route::get('/chat/video/{id}', [ChatController::class, 'replay'])
        ->middleware('throttle:replay')
        ->where('id', '[0-9]{1,20}')
        ->name('chat.replay');
});

/*
|--------------------------------------------------------------------------
| Administrator-only: the installation itself and its accounts
|--------------------------------------------------------------------------
*/
Route::middleware(['auth', 'can:admin'])->group(function () {
    // Installation settings (saved with PUT /settings) and backup
    Route::get('/settings/admin', [SettingsController::class, 'admin'])->name('settings.admin');
    Route::get('/settings/export', [SettingsController::class, 'export'])->name('settings.export');
    Route::post('/settings/import', [SettingsController::class, 'import'])->middleware('throttle:follow')->name('settings.import');
    Route::post('/settings/test-twitch', [SettingsController::class, 'testTwitch'])->middleware('throttle:settings-tests')->name('settings.test-twitch');

    // Users
    Route::get('/users', [UserController::class, 'index'])->name('users.index');
    Route::post('/users', [UserController::class, 'store'])->name('users.store');
    Route::put('/users/sso', [UserController::class, 'updateSso'])->name('users.sso'); // must precede /users/{user}
    Route::put('/users/{user}', [UserController::class, 'update'])->name('users.update');
    Route::delete('/users/{user}', [UserController::class, 'destroy'])->name('users.destroy');
});

/*
|--------------------------------------------------------------------------
| Local-development relay (nginx serves /relay/ in production)
|--------------------------------------------------------------------------
| No auth middleware, like nginx: the signature is the guard.
*/
if (config('relay.php_fallback')) {
    Route::get('/relay/img/{sig}/{host}/{path}', [RelayController::class, 'image'])
        ->where('path', '.*')
        ->where('sig', '[A-Za-z0-9_-]{22}')
        ->where('host', implode('|', array_map('preg_quote', config('relay.image_hosts'))))
        ->name('relay.image');

    Route::get('/relay/v/{sig}/{expires}/{host}/{path}', [RelayController::class, 'video'])
        ->where('path', '.+')
        ->where('sig', '[A-Za-z0-9_-]{22}')
        ->where('expires', '[0-9]{10}')
        ->where('host', '[a-z0-9-]+(?:\.[a-z0-9-]+)*(?:'.implode('|', array_map('preg_quote', config('relay.video_host_suffixes'))).')')
        ->name('relay.video');
}

// Unknown addresses pass through the web middleware too, so the error page knows who is signed in.
Route::any('{path}', fn () => abort(404))->where('path', '.*')->fallback();
