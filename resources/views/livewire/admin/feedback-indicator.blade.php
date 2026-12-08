<div wire:poll.15s="refreshFeedback">
    <flux:sidebar.item icon="chat-bubble-left-right" :href="route('admin.feedback.index')" :current="$current" :badge="$unread ?: null" badge-color="amber" wire:navigate>
        Обратная связь
    </flux:sidebar.item>
</div>
