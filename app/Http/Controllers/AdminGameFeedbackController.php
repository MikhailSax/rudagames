<?php

namespace App\Http\Controllers;

use App\Models\GameFeedback;
use App\Services\ClientCommunications\ClientOutbox;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class AdminGameFeedbackController
{
    public function index(): View
    {
        return view('admin.game-feedback', [
            'entries' => GameFeedback::query()->with(['game', 'team', 'participant'])
                ->orderByRaw('CASE WHEN processed_at IS NULL THEN 0 ELSE 1 END')
                ->latest('updated_at')->orderByDesc('id')->simplePaginate(25),
        ]);
    }

    public function show(int $feedback, ClientOutbox $outbox): Response
    {
        $entry = DB::transaction(function () use ($feedback): GameFeedback {
            $entry = GameFeedback::query()->with(['game', 'team', 'participant'])->lockForUpdate()->findOrFail($feedback);
            if ($entry->processed_at === null) {
                $entry->timestamps = false;
                $entry->update(['processed_at' => now()]);
            }

            return $entry;
        }, attempts: 3);

        return response()->view('admin.game-feedback', ['entry' => $entry, 'problem' => $outbox->problem($entry->participant, 'reply')])
            ->header('Cache-Control', 'private, no-store');
    }
}
