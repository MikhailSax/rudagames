<?php

namespace App\Livewire\Admin;

use App\Models\Game;
use App\Models\OutreachItem;
use App\Models\Participant;
use App\Services\ClientCommunications\AfterGameMessages;
use App\Services\ClientCommunications\ClientOutbox;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

#[Layout('layouts.app')]
class ClientChat extends Component
{
    use WithFileUploads;
    use WithPagination;

    #[Locked]
    #[Url(as: 'contact')]
    public ?int $contactId = null;

    #[Locked]
    public string $replyKey;

    public string $reply = '';

    public $photo;

    public function mount(): void
    {
        $this->replyKey = (string) Str::uuid();
    }

    public function open(int $id): void
    {
        $this->contactId = Participant::query()->findOrFail($id)->id;
        $this->reset(['reply', 'photo']);
        $this->resetErrorBag();
        $this->resetPage('history');
        $this->replyKey = (string) Str::uuid();
    }

    #[Computed]
    public function contacts()
    {
        return Participant::query()->orderByRaw('CASE WHEN last_inbound_at IS NULL THEN 1 ELSE 0 END')
            ->orderByDesc('last_inbound_at')->orderByDesc('id')->simplePaginate(25, pageName: 'contacts');
    }

    #[Computed]
    public function contact(): ?Participant
    {
        return $this->contactId === null ? null : Participant::find($this->contactId);
    }

    #[Computed]
    public function problem(): ?string
    {
        return $this->contact ? app(ClientOutbox::class)->problem($this->contact, 'reply') : null;
    }

    #[Computed]
    public function history()
    {
        $client = DB::table('client_messages')->where('participant_id', $this->contactId)
            ->selectRaw('id, kind, body, photos, outreach_item_id, status, game_id, COALESCE(sent_at, occurred_at) AS message_time');
        $registrations = DB::table('registration_deliveries')
            ->join('game_registrations', 'game_registrations.id', '=', 'registration_deliveries.registration_id')
            ->where(fn ($delivery) => $delivery->where('registration_deliveries.recipient_id', $this->contactId)
                ->orWhere(fn ($legacy) => $legacy->whereNull('registration_deliveries.recipient_id')
                    ->where('game_registrations.participant_id', $this->contactId)))
            ->selectRaw('registration_deliveries.id, type AS kind, message_text AS body, NULL AS photos, NULL AS outreach_item_id, status, game_id, COALESCE(sent_at, registration_deliveries.created_at) AS message_time');
        $history = DB::query()->fromSub($client->unionAll($registrations), 'history')
            ->orderByDesc('message_time')->orderByDesc('id')->orderBy('kind')->simplePaginate(30, pageName: 'history');
        $games = Game::query()->whereKey($history->getCollection()->pluck('game_id')->filter()->unique()->values()->all())->pluck('name', 'id');
        $history->setCollection($history->getCollection()->reverse()->values()->map(function ($row) use ($games) {
            $row->photos = json_decode((string) $row->photos, true) ?? [];
            $row->outreach = $row->outreach_item_id ? OutreachItem::find($row->outreach_item_id) : null;
            $row->game = $games[$row->game_id] ?? null;

            return $row;
        }));

        return $history;
    }

    public function send(ClientOutbox $outbox, AfterGameMessages $afterGame): void
    {
        $participant = $this->contact;
        abort_if($participant === null, 404);
        $problem = $this->problem;
        if ($problem !== null) {
            $this->addError('reply', $problem);

            return;
        }

        $this->reply = trim($this->reply);
        $this->validate([
            'reply' => ['required_without:photo', 'nullable', 'string', 'max:'.($this->photo ? 1000 : 3500)],
            'photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png', 'max:8192'],
        ]);
        $key = 'reply:'.$this->replyKey;
        $path = $this->photo?->store('client-photos', 'local');
        if ($this->photo !== null && ! is_string($path)) {
            $this->addError('photo', 'Не удалось сохранить фотографию.');

            return;
        }

        try {
            $message = $participant->clientMessages()->firstOrCreate(['event_key' => $key], [
                'kind' => 'reply', 'body' => $this->reply !== '' ? $this->reply : null,
                'photos' => $path ? [['type' => 'local', 'path' => $path]] : [],
                'staff_id' => auth('web')->id(), 'occurred_at' => now('UTC'), 'next_attempt_at' => now('UTC'),
            ]);
        } finally {
            if ($path && ! ($message->wasRecentlyCreated ?? false)) {
                Storage::disk('local')->delete($path);
            }
        }
        rescue(fn () => $outbox->deliverDue($message->id, $afterGame));
        $this->replyKey = (string) Str::uuid();
        $this->reset(['reply', 'photo']);
        $this->resetPage('history');
        unset($this->contact, $this->problem, $this->history);
    }

    public function render()
    {
        return view('livewire.admin.client-chat')->layoutData(['title' => 'Чат с клиентами']);
    }
}
