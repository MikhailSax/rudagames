<?php

namespace App\Livewire\Admin;

use App\Models\GameFeedback;
use Flux\Flux;
use Livewire\Attributes\Locked;
use Livewire\Component;

class FeedbackIndicator extends Component
{
    #[Locked]
    public bool $current = false;

    #[Locked]
    public int $unread = 0;

    #[Locked]
    public int $lastSeen = 0;

    public function mount(): void
    {
        $this->lastSeen = (int) GameFeedback::query()->max('id');
        $this->unread = GameFeedback::query()->whereNull('processed_at')->count();
    }

    public function refreshFeedback(): void
    {
        abort_unless(auth('web')->check(), 403);
        $query = GameFeedback::query()->whereNull('processed_at');
        $latest = (int) GameFeedback::query()->max('id');
        $unread = $query->count();
        $hasNew = $this->lastSeen < $latest && $query->where('id', '>', $this->lastSeen)->exists();
        if ($hasNew || $unread > $this->unread) {
            Flux::toast('Откройте раздел «Обратная связь».', heading: 'Новые отзывы об играх');
        }
        $this->lastSeen = $latest;
        $this->unread = $unread;
    }

    public function render()
    {
        return view('livewire.admin.feedback-indicator');
    }
}
