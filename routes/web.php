<?php

use App\Http\Controllers\AdminGameFeedbackController;
use App\Http\Controllers\ClientPhotoController;
use App\Http\Controllers\GameRegistrationController;
use App\Http\Controllers\LocalParticipantPreviewController;
use App\Http\Controllers\ParticipantAuthController;
use App\Http\Controllers\ParticipantNotificationController;
use App\Http\Controllers\PlayedGameController;
use App\Http\Controllers\PlayerAccountController;
use App\Http\Controllers\PublicGameController;
use App\Http\Controllers\TeamAccessController;
use App\Livewire\Admin\AnalyticsDashboard;
use App\Livewire\Admin\ClientChat;
use App\Livewire\Admin\MessageScenarios;
use App\Livewire\Admin\ProductsCrud;
use App\Livewire\Admin\TeamSegmentation;
use App\Livewire\Admin\TeamsCrud;
use App\Livewire\Admin\VenuesCrud;
use Illuminate\Support\Facades\Route;

Route::get('/', [PublicGameController::class, 'index'])->name('home');
Route::get('/games/{game}', [PublicGameController::class, 'show'])->whereNumber('game')->name('games.show');
Route::post('/games/{game}/registrations', [GameRegistrationController::class, 'store'])
    ->whereNumber('game')->middleware('throttle:15,1')->name('games.registrations.store');
Route::get('/games/{game}/registration/channel', [GameRegistrationController::class, 'connectionStatus'])
    ->whereNumber('game')->middleware('throttle:registration-channel')->name('games.registrations.channel');
Route::patch('/games/{game}/registration', [GameRegistrationController::class, 'update'])
    ->whereNumber('game')->middleware('throttle:15,1')->name('games.registrations.update');
Route::post('/games/{game}/contact', [PlayerAccountController::class, 'contact'])
    ->whereNumber('game')->middleware('throttle:15,1')->name('games.contact');

Route::get('/play/login', [ParticipantAuthController::class, 'show'])->name('play.login');
Route::get('/play/account', [PublicGameController::class, 'account'])->name('play.account');
Route::get('/play/played/{participation}', [PlayedGameController::class, 'show'])
    ->whereNumber('participation')->name('play.feedback.show');
Route::post('/play/played/{participation}/feedback', [PlayedGameController::class, 'store'])
    ->whereNumber('participation')->middleware('throttle:15,1')->name('play.feedback.store');
if (app()->isLocal()) {
    Route::get('/play/preview', LocalParticipantPreviewController::class)
        ->middleware(['signed', 'throttle:10,1'])->name('play.preview');
}
Route::post('/play/profile', [PlayerAccountController::class, 'profile'])->middleware('throttle:15,1')->name('play.profile');
Route::post('/play/teams', [PlayerAccountController::class, 'createTeam'])->middleware('throttle:15,1')->name('play.teams.store');
Route::patch('/play/teams/{team}', [PlayerAccountController::class, 'renameTeam'])
    ->whereNumber('team')->middleware('throttle:15,1')->name('play.teams.rename');
Route::post('/play/teams/{team}/deletion-request', [PlayerAccountController::class, 'requestTeamDeletion'])
    ->whereNumber('team')->middleware('throttle:15,1')->name('play.teams.request-deletion');
Route::middleware('throttle:15,1')->group(function () {
    Route::post('/play/team-access', [TeamAccessController::class, 'store'])->name('play.team-access.store');
    Route::post('/play/team-access/{access}/review', [TeamAccessController::class, 'review'])
        ->whereNumber('access')->name('play.team-access.review');
    Route::delete('/play/teams/{team}/members', [TeamAccessController::class, 'remove'])
        ->whereNumber('team')->name('play.teams.members.remove');
});
Route::post('/play/notifications', [ParticipantNotificationController::class, 'update'])
    ->middleware('throttle:10,1')->name('play.notifications');
Route::post('/play/notifications/onboarding', [ParticipantNotificationController::class, 'onboarding'])
    ->middleware('throttle:10,1')->name('play.notifications.onboarding');
Route::match(['get', 'post'], '/play/notifications/vk', [ParticipantNotificationController::class, 'vkWidget'])
    ->middleware('throttle:30,1')->name('play.notifications.vk');
Route::post('/play/vk/webhook', [ParticipantNotificationController::class, 'vkCallback'])->name('play.vk.webhook');
Route::post('/play/logout', [ParticipantAuthController::class, 'logout'])->block(35, 18)->name('play.logout');
Route::get('/play/auth/{provider}/redirect', [ParticipantAuthController::class, 'redirect'])
    ->whereIn('provider', ['telegram', 'vk'])->middleware('throttle:12,1')->block(35, 18)->name('play.auth.redirect');
Route::get('/play/auth/{provider}/callback', [ParticipantAuthController::class, 'callback'])
    ->whereIn('provider', ['telegram', 'vk'])->middleware('throttle:20,1')->block(35, 18)->name('play.auth.callback');

use App\Http\Controllers\TelegramWebhookController;

Route::post('/telegram/webhook', TelegramWebhookController::class)->name('telegram.webhook');

use App\Http\Controllers\RudaWebhookController;

Route::post('/ruda/webhook/{secret}/{event}', RudaWebhookController::class)
    ->whereIn('event', ['eventCreated', 'teamRegistered', 'statisticsSubmitted'])
    ->name('ruda.webhook');

Route::get('/admin/teams', TeamsCrud::class)
    ->middleware('auth:web')
    ->name('admin.teams');

Route::get('/admin/teams/segmentation', TeamSegmentation::class)
    ->middleware('auth:web')
    ->name('admin.team-segmentation');

Route::get('/admin/analytics', AnalyticsDashboard::class)
    ->middleware('auth:web')
    ->name('admin.analytics');

use App\Livewire\Admin\BulkOutreach;
use App\Services\Outreach\Composer;
use App\Services\Outreach\Media;
use App\Services\Outreach\Tracking;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

Route::get('/admin/outreach', BulkOutreach::class)
    ->middleware('auth:web')
    ->name('admin.outreach');

Route::middleware('auth:web')->group(function () {
    Route::get('/admin/feedback', [AdminGameFeedbackController::class, 'index'])->name('admin.feedback.index');
    Route::get('/admin/feedback/{feedback}', [AdminGameFeedbackController::class, 'show'])
        ->whereNumber('feedback')->name('admin.feedback.show');
    Route::patch('/admin/feedback/{feedback}', [AdminGameFeedbackController::class, 'update'])
        ->whereNumber('feedback')->name('admin.feedback.update');
    Route::get('/admin/clients/chat', ClientChat::class)->name('admin.client-chat');
    Route::get('/admin/clients/scenarios', MessageScenarios::class)->name('admin.message-scenarios');
    Route::get('/admin/clients/photos/{message}/{index}', ClientPhotoController::class)->whereNumber(['message', 'index'])
        ->name('admin.client-photo');
    Route::redirect('/admin/drafts', '/admin/outreach?tab=draft');
    Route::get('/admin/outreach/media/{file}', function (string $file) {
        $path = Media::path($file);
        abort_unless(Storage::disk('local')->exists($path), 404);

        return response()->file(Storage::disk('local')->path($path), ['X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store']);
    })->where('file', '[a-f0-9-]{36}\.(jpg|png|mp4)')->name('outreach.media');
});

Route::get('/admin/products', ProductsCrud::class)
    ->middleware('auth:web')
    ->name('admin.products');

use App\Livewire\Admin\GamesCrud;

Route::get('/admin/games', GamesCrud::class)
    ->middleware('auth:web')
    ->name('admin.games');

Route::get('/admin/venues', VenuesCrud::class)
    ->middleware('auth:web')
    ->name('admin.venues');

use App\Livewire\Admin\GameShow;

Route::get('/admin/games/{game}', GameShow::class)
    ->middleware('auth:web')
    ->name('admin.games.show');

use App\Livewire\Admin\PlayersCrud;

Route::get('/admin/players', PlayersCrud::class)
    ->middleware('auth:web')
    ->name('admin.players');

use App\Livewire\Admin\DataImport;

Route::get('/admin/import', DataImport::class)
    ->middleware('auth:web')
    ->name('admin.import');

use App\Livewire\Admin\WeeklyReports;

Route::get('/admin/reports', WeeklyReports::class)
    ->middleware('auth:web')
    ->name('admin.reports');

use App\Livewire\Admin\ExpensesCrud;

Route::get('/admin/expenses', ExpensesCrud::class)
    ->middleware('auth:web')
    ->name('admin.expenses');

use App\Livewire\Admin\FinanceAnalytics;

Route::get('/admin/finance', FinanceAnalytics::class)
    ->middleware('auth:web')
    ->name('admin.finance');

use App\Livewire\Admin\IncomesCrud;

Route::get('/admin/incomes', IncomesCrud::class)
    ->middleware('auth:web')
    ->name('admin.incomes');

require __DIR__.'/settings.php';

Route::get('/r/{token}', function (string $token) {
    $query = DB::table('outreach_links')->where('token', $token);
    $link = $query->first();
    $destination = $link->url ?? Tracking::testDestination($token);
    abort_unless($destination, 404);
    $url = Composer::url($destination);
    if ($link && request()->isMethod('GET') && ! preg_match('/bot|crawler|spider|preview|vkshare|facebookexternalhit/i', request()->userAgent() ?? '') && ! request()->headers->has('Purpose')) {
        $query->increment('hits');
    }

    return redirect()->away($url)->withHeaders(['Referrer-Policy' => 'no-referrer', 'Cache-Control' => 'no-store']);
})->where('token', '[a-f0-9]{48}')->name('outreach.link');
