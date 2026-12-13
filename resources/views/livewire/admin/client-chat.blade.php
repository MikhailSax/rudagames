<div class="space-y-5" wire:poll.10s>
    <flux:heading size="xl">Чат с клиентами</flux:heading>
    <div class="grid min-w-0 gap-4 lg:grid-cols-[minmax(14rem,1fr)_minmax(0,3fr)]">
        <aside aria-label="Контакты" class="rounded-xl border border-zinc-300 dark:border-zinc-700">
            @forelse ($this->contacts as $person)
                <button type="button" wire:key="contact-{{ $person->id }}" wire:click="open({{ $person->id }})" @if ($contactId === $person->id) aria-current="true" @endif
                    @class(['block w-full border-b border-zinc-200 p-3 text-left last:border-0 dark:border-zinc-700', 'bg-violet-100 dark:bg-violet-950' => $contactId === $person->id, 'hover:bg-zinc-100 dark:hover:bg-zinc-700' => $contactId !== $person->id])>
                    <span class="block break-words font-semibold">{{ $person->name ?? 'Контакт №'.$person->id }}</span>
                    <span class="text-xs text-zinc-600 dark:text-zinc-300">{{ $person->provider->label() }}{{ $person->last_inbound_at ? ' · '.$person->last_inbound_at->copy()->setTimezone(config('games.timezone'))->format('d.m H:i') : '' }}</span>
                </button>
            @empty
                <p class="p-3 text-sm text-zinc-500">Пока нет контактов.</p>
            @endforelse
            @if ($this->contacts->hasPages())
                <div class="p-3">{{ $this->contacts->links() }}</div>
            @endif
        </aside>

        <section class="min-w-0 space-y-4 rounded-xl border border-zinc-300 p-4 dark:border-zinc-700" aria-label="Диалог">
            @if ($contact = $this->contact)
                <div>
                    <flux:heading size="lg">{{ $contact->name ?? 'Контакт №'.$contact->id }} · {{ $contact->provider->label() }}</flux:heading>
                    @if ($this->problem)
                        <flux:text>{{ $this->problem }}</flux:text>
                    @endif
                </div>
                @if ($this->history->hasPages())
                    <div>{{ $this->history->links() }}</div>
                @endif
                <ol class="flex flex-col gap-3">
                    @forelse ($this->history as $item)
                        @php($incoming = $item->kind === 'incoming')
                        <li wire:key="message-{{ $item->kind }}-{{ $item->id }}"
                            @class(['max-w-[90%] rounded-lg px-4 py-3 text-sm', 'self-start bg-zinc-100 dark:bg-zinc-700' => $incoming, 'self-end bg-violet-100 dark:bg-violet-950' => ! $incoming])>
                            <p class="text-xs text-zinc-600 dark:text-zinc-300">
                                {{ \Illuminate\Support\Carbon::parse($item->message_time, 'UTC')->setTimezone(config('games.timezone'))->format('d.m.Y H:i') }}
                                · {{ ['incoming' => 'Входящее', 'reply' => 'Ответ сотрудника', 'campaign' => 'Рассылка', 'game_notice' => 'Сообщение участникам игры', 'subscriber_game_notice' => 'Сообщение участникам игры', 'confirmation' => 'Подтверждение записи', 'reminder' => 'Напоминание', 'after_game' => 'После игры', 'team_access' => 'Доступ к команде', 'welcome' => 'Создание кабинета'][$item->kind] }}
                                @unless ($incoming)
                                    · {{ \App\Models\ClientMessage::STATUS_LABELS[$item->status] ?? $item->status }}
                                @endunless
                            </p>
                            @if ($item->game)
                                <a class="font-semibold underline" href="{{ route('admin.games.show', $item->game_id) }}" wire:navigate>{{ $item->game }}</a>
                            @endif
                            @if($item->outreach)
                                {{ $item->outreach->channel }}
                                @include('livewire.admin.partials.outreach-media',['block'=>$item->outreach->payload])
                            @endif
                            @if ($item->body)
                                <p class="mt-1 whitespace-pre-wrap wrap-break-word">{{ $item->body }}</p>
                            @endif
                            @foreach ($item->photos as $index => $image)
                                <a href="{{ route('admin.client-photo', [$item->id, $index]) }}" target="_blank" rel="noreferrer" class="mt-2 block">
                                    <img src="{{ route('admin.client-photo', [$item->id, $index]) }}" alt="Фото в сообщении" loading="lazy" referrerpolicy="no-referrer" class="max-h-64 max-w-full rounded-lg object-contain">
                                </a>
                            @endforeach
                        </li>
                    @empty
                        <li class="text-sm text-zinc-500">Пока нет сообщений.</li>
                    @endforelse
                </ol>
                @unless ($this->problem)
                    <form wire:submit="send" class="space-y-3">
                        <flux:textarea wire:model="reply" label="Ответ в {{ $contact->provider->label() }}" rows="3" />
                        <div>
                            <label for="chat-photo" class="text-sm font-medium">Прикрепить фото</label>
                            <input id="chat-photo" wire:key="photo-{{ $replyKey }}" type="file" wire:model="photo" accept="image/jpeg,image/png" class="block max-w-full text-sm">
                            @error('photo') <p role="alert" class="text-sm text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="photo, send">Отправить</flux:button>
                    </form>
                @endunless
            @else
                <flux:text>Выберите контакт.</flux:text>
            @endif
        </section>
    </div>
</div>
