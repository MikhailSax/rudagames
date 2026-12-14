<div class="space-y-5" x-data="{dirty:false}" x-on:input="dirty=true" x-on:click.capture="if([1,2,3].includes($wire.step) && $event.target.closest('button[wire\\:click]'))dirty=true"  x-on:outreach-clean.window="dirty=false"
    x-on:beforeunload.window="if(dirty && [1,2,3].includes($wire.step)) { $event.preventDefault(); $event.returnValue='' }"
    x-on:livewire:navigate.document="if(dirty && [1,2,3].includes($wire.step) && !confirm('Выйти без сохранения? Для сохранения черновика нажмите Отмена.')) $event.preventDefault()">
    @php
        $states=\App\Models\Campaign::STATES;
        $audiences=\App\Models\Campaign::AUDIENCES;
        $channels=\App\Models\Campaign::CHANNELS;
        $tz=config('games.timezone');
    @endphp
    <div class="flex flex-wrap items-center justify-between gap-3">
        <flux:heading size="xl">Рассылки</flux:heading>
        @if($step===0)
            <flux:button as="a" :href="route('admin.games')" wire:navigate>Сообщить участникам конкретной игры</flux:button>
            <flux:button variant="primary" wire:click="createCampaign">+ Создать рассылку</flux:button>
        @else
            <flux:button x-on:click="if(!dirty || $wire.step===4 || confirm('Выйти без сохранения? Для сохранения нажмите Отмена.')) {dirty=false; $wire.listing()}">Все рассылки</flux:button>
        @endif
    </div>
    @if($notice)<flux:callout color="blue">{{$notice}}</flux:callout>@endif
    @foreach($errors->all() as $error)<p role="alert" class="text-red-600">{{$error}}</p>@endforeach
    @if($step===0)
        <div class="flex flex-wrap gap-2">
            @foreach([''=>'Все рассылки','draft'=>'Черновики','scheduled'=>'Запланированные','sent'=>'Отправленные'] as $key=>$label)
                <flux:button :variant="$tab===$key?'primary':'filled'" wire:click="$set('tab','{{$key}}')">{{$label}}</flux:button>
            @endforeach
        </div>
        <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-5">
            <flux:input label="Поиск по названию" wire:model.live.debounce.300ms="filters.title"/>
            <flux:select label="Статус" wire:model.live="filters.status">
                <option value="">Все</option>
                @foreach($states as $s=>$label)<option value="{{$s}}">{{$label}}</option>@endforeach
            </flux:select>
            <flux:select label="Канал" wire:model.live="filters.channel">
                <option value="">Все</option><option value="telegram">Telegram</option><option value="vk">ВКонтакте</option>
            </flux:select>
            <flux:input label="С даты" type="date" wire:model.live="filters.from"/>
            <flux:input label="По дату" type="date" wire:model.live="filters.to"/>
        </div>
        <div class="divide-y divide-zinc-200 dark:divide-zinc-700">
        @forelse($this->campaigns as $c)
            <div class="flex flex-wrap items-center justify-between gap-3 py-4" wire:key="campaign-{{$c->id}}">
                <div class="min-w-0 wrap-anywhere">
                    <button class="font-semibold hover:underline" wire:click="openCampaign({{$c->id}})">{{$c->title}}</button>
                    <flux:text>{{$c->creator?->name}} · {{$audiences[$c->audience]}} · {{$channels[$c->channel]}}</flux:text>
                    <flux:text>{{$c->starts_at?'Запуск':'Изменено'}} {{($c->starts_at??$c->updated_at)->timezone($tz)->format('d.m.Y H:i')}} · Улан-Удэ</flux:text>
                </div>
                <div><flux:badge>{{$states[$c->status]}}</flux:badge>
                    @if($c->summary)<flux:text>Обработано {{$c->processed}} из {{$c->summary['messages']}} сообщений · ошибок {{$c->failures}}</flux:text>@endif
                </div>
                <flux:button wire:click="openCampaign({{$c->id}})">{{$c->status==='draft'?'Продолжить':'Открыть'}}</flux:button>
            </div>
        @empty
            <flux:card>Здесь пока нет рассылок. Создайте первую рассылку или измените фильтры.</flux:card>
        @endforelse
        </div>
        {{$this->campaigns->links()}}
    @elseif($step===4)
        @include('livewire.admin.partials.outreach-report')
    @else
        <div class="flex flex-wrap gap-2">
            @foreach([1=>'Получатели',2=>'Конструктор сообщения',3=>'Проверка и отправка'] as $i=>$name)
                <flux:button :variant="$step===$i?'primary':'filled'" wire:click="go({{$i}})">{{$i}}. {{$name}}</flux:button>
            @endforeach
        </div>
        <flux:input label="Внутреннее название" wire:model.live.debounce.400ms="title" placeholder="Рассылка от {{now($tz)->format('d.m.Y H:i')}}"/>
        @if($step===1)
            <div class="grid gap-3 sm:grid-cols-2" x-on:change.capture="if(($wire.everyone || Object.keys($wire.selected).length || Object.keys($wire.players).length) && ($event.target.name==='audience'||$wire.audience!=='teams') && !confirm('Сменить условия и сбросить выбор?')) { $event.stopImmediatePropagation(); $event.target.value=$wire[$event.target.name] }">
                <flux:select name="audience" label="Аудитория" wire:model.live="audience">
                    @foreach($audiences as $k=>$label)<option value="{{$k}}">{{$label}}</option>@endforeach
                </flux:select>
                <flux:select name="channel" label="Канал" wire:model.live="channel">
                    @foreach($channels as $k=>$label)<option value="{{$k}}">{{$label}}</option>@endforeach
                </flux:select>
            </div>
            @if($audience==='teams')
                @if($selected)<flux:text>Изменение условий сегмента и набора игр сбросит отметки.</flux:text>@endif
                @include('livewire.admin.partials.outreach-teams')
            @else
                <flux:input label="Поиск по имени или телефону" wire:model.live.debounce.300ms="search"/>
                <div class="flex flex-wrap gap-2">
                    <flux:button wire:click="selectPlayers(true)">Выбрать весь сегмент</flux:button>
                    <flux:button wire:click="selectPlayers(false)">Снять выбор</flux:button>
                </div>
                @foreach($this->accounts as $id=>[$p,$valid,$issues])
                    <div class="flex flex-wrap items-center gap-3 border-b border-zinc-200 py-2" wire:key="person-{{$id}}">
                        <input type="checkbox" aria-label="Выбрать игрока {{$id}}" wire:click="togglePerson({{$id}})" @checked($everyone?!isset($exceptions[$id]):isset($players[$id]))>
                        <div class="flex-1">{{$p?->name}} · {{$p?->phone}} · {{$p?->provider->label()}}
                            <flux:text>{{$p?->marketingLabel()}} · {{$p?->hasAvailableMessengerChat()?'Чат доступен':'Нет чата'}} · {{implode(', ',$issues)}}</flux:text>
                        </div>
                        @if($valid->count()>1)
                            <select class="max-w-full dark:bg-zinc-900" wire:model.live="choices.{{$id}}">
                                <option value="">Автоматически</option>
                                @foreach($valid as $a)<option value="{{$a->id}}">{{$a->provider->label()}} · {{$a->name}} #{{$a->id}}</option>@endforeach
                            </select>
                        @endif
                    </div>
                @endforeach
                {{$this->people->links()}}
                <flux:text>Отмечено {{ $this->rowCount }}</flux:text>
            @endif
        @else
            @if($step===3)
                @php($plan=$this->plan)
                <flux:card class="space-y-3">
                    <flux:heading>{{$audiences[$audience]}} · {{$channels[$channel]}}</flux:heading>
                    @if(isset($plan['series']))
                        @if ($savedRecipientCount !== null && $savedRecipientCount !== $plan['people'])
                            <p class="font-medium">После сохранения черновика число получателей изменилось с {{ $savedRecipientCount }} до {{ $plan['people'] }}.</p>
                        @endif
                        <p>Отмечено {{$plan['count']}} · людей {{$plan['people']}} · серий {{array_sum($plan['series'])}} (Telegram {{$plan['series']['telegram']}}, VK {{$plan['series']['vk']}}) · сообщений {{$plan['messages']}}</p>
                        @include('livewire.admin.partials.outreach-exclusions',['excluded'=>$plan['excluded']])
                    @endif
                    @foreach(array_slice($plan['errors'],0,50) as $error)<p class="text-red-600">{{$error}}</p>@endforeach
                    <flux:input type="datetime-local" label="Начало · Улан-Удэ, UTC+8" description="Оставьте пустым для запуска сейчас" wire:model.live="start"/>
                </flux:card>
            @endif
            @include('livewire.admin.partials.outreach-builder')
        @endif
        <div class="flex flex-wrap items-center gap-2 border-t border-zinc-200 pt-4">
            @if($step>1)<flux:button wire:click="go({{$step-1}})">Назад</flux:button>@endif
            <flux:button wire:click="saveDraft">Сохранить черновик</flux:button>
            @if($recordId)<flux:button wire:click="changeState('delete')" wire:confirm="Удалить черновик?">Удалить</flux:button>@endif
            @if($step<3)
                <flux:button variant="primary" wire:click="go({{$step+1}})">Далее</flux:button>
            @elseif(!$confirmation)
                <flux:button variant="primary" wire:click="review" :disabled="count($plan['errors'])>0">{{$start?'Запланировать':'Отправить сейчас'}}</flux:button>
            @else
                <flux:button variant="danger" wire:click="confirmCampaign">Подтвердить · {{$confirmation['people']}} чел. · {{$confirmation['messages']}} сообщ. · {{$start?str_replace('T',' ',$start).' Улан-Удэ, UTC+8':'сейчас'}}</flux:button>
            @endif
        </div>
    @endif
</div>
