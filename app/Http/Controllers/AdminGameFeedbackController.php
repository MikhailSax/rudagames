<?php

namespace App\Http\Controllers;

use App\Models\Game;
use App\Models\GameFeedback;
use App\Services\ClientCommunications\ClientOutbox;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class AdminGameFeedbackController
{
    public function index(Request $request): View
    {
        $filters = $this->filters($request);

        return view('admin.game-feedback', [
            'filters' => $filters,
            'games' => Game::query()->whereIn('id', GameFeedback::query()->select('game_id'))
                ->orderByDesc('played_at')->get(['id', 'name', 'played_at']),
            'entries' => GameFeedback::query()->with(['game', 'team', 'participant'])
                ->where($filters)
                ->orderByRaw('CASE WHEN processed_at IS NULL THEN 0 ELSE 1 END')
                ->latest('updated_at')->orderByDesc('id')->simplePaginate(25)->appends($filters),
        ]);
    }

    public function show(Request $request, int $feedback, ClientOutbox $outbox): Response
    {
        $entry = DB::transaction(function () use ($feedback): GameFeedback {
            $entry = GameFeedback::query()->with(['game', 'team', 'participant'])->lockForUpdate()->findOrFail($feedback);
            if ($entry->processed_at === null) {
                $entry->timestamps = false;
                $entry->update(['processed_at' => now()]);
            }

            return $entry;
        }, attempts: 3);

        $author = $entry->participant;
        abort_if($author === null, 404);

        return response()->view('admin.game-feedback', [
            'entry' => $entry, 'problem' => $outbox->problem($author, 'reply'), 'filters' => $this->filters($request),
        ])
            ->header('Cache-Control', 'private, no-store');
    }

    public function update(Request $request, GameFeedback $feedback): RedirectResponse
    {
        $data = $request->validate(['needs_reply' => 'required|boolean']);
        GameFeedback::query()->whereKey($feedback->id)->toBase()->update($data);

        return redirect()->route('admin.feedback.show', ['feedback' => $feedback] + $this->filters($request));
    }

    /** @return array<string, int> */
    private function filters(Request $request): array
    {
        $filters = [];
        $game = filter_var($request->query('game_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($game !== false) {
            $filters['game_id'] = $game;
        }
        $rating = $request->query('rating');
        if (in_array($rating, ['1', '2', '3', '4', '5'], true)) {
            $filters['rating'] = (int) $rating;
        }
        $needsReply = $request->query('needs_reply');
        if (in_array($needsReply, ['0', '1'], true)) {
            $filters['needs_reply'] = (int) $needsReply;
        }

        return $filters;
    }
}
