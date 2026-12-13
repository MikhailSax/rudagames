@php
$c=$this->record;
$labels=\App\Models\OutreachItem::LABELS;
@endphp
<div class="space-y-4" @if(in_array($c->status,['scheduled','queued','running'])) wire:poll.8s @endif>
    <flux:heading size="xl">{{$c->title}} · {{$states[$c->status]}}</flux:heading>
    <p>{{$c->creator?->name}} · {{$audiences[$c->audience]}} · {{$channels[$c->channel]}} · {{$c->starts_at?->timezone($tz)->format('d.m.Y H:i')}} Улан-Удэ, UTC+8</p>
    @if($c->reason)<flux:callout>{{$c->reason}}</flux:callout>@endif
    <div class="flex flex-wrap items-end gap-2">
        @if($c->status==='scheduled')
            <flux:input label="Новое время · Улан-Удэ, UTC+8" type="datetime-local" wire:model.live="start"/>
            <flux:button wire:click="changeState('move')" wire:confirm="Перенести на {{$start}} по Улан-Удэ?">Перенести</flux:button>
        @endif
        @if(in_array($c->status,['review','scheduled']))
            <flux:button wire:click="changeState('edit')" wire:confirm="Запуск будет снят с расписания. После правок запланируйте рассылку снова.">Отменить запуск и изменить</flux:button>
        @elseif(in_array($c->status,['running','queued']))
            <flux:button wire:click="changeState('stop')" wire:confirm="Остановить все оставшиеся сообщения?">Остановить оставшиеся</flux:button>
        @elseif($c->status==='issues'&&($failed=$c->items()->where('status','failed')->count()))
            <flux:button wire:click="changeState('retry')" wire:confirm="Повторить {{$failed}} ошибок и продолжить их серии?">Повторить ошибки · {{$failed}}</flux:button>
        @endif
        <flux:button wire:click="openCampaign({{$c->id}},true)">Создать копию</flux:button>
    </div>
    @foreach($this->stats['totals'] as $key=>$total)
        <p>{{$key==='person'?'Людей':'Серий'}} {{$total->total}} · полностью принято {{$total->full_count}} · частично {{$total->partial_count}} · без принятых {{$total->none_count}}</p>
    @endforeach
    @foreach($this->stats['channels'] as $ch=>$rows)
        <flux:card>{{$ch}} · план {{$rows->sum('n')}}
            @foreach($rows as $row)<flux:badge>{{$labels[$row->status]}} · {{$row->n}}</flux:badge>@endforeach
        </flux:card>
    @endforeach
    <flux:text>Принятие мессенджером не подтверждает прочтение.</flux:text>
    @include('livewire.admin.partials.outreach-exclusions',['excluded'=>$c->summary['excluded']])
    @if($c->form['tracking'])
        <flux:text>Возможны автоматические переходы. Прямые URL не отслеживаются.</flux:text>
        @foreach($this->stats['links'] as $link)
            <p class="wrap-anywhere">{{$link->channel}} · №{{$link->position+1}} · {{$link->slot}} · {{$link->url}} · обращений {{$link->hits}} · уникальных {{$link->visitors}}</p>
        @endforeach
    @else <flux:text>Переходы · не отслеживается</flux:text>@endif
    <flux:select label="Статус сообщения" wire:model.live="reportStatus">
        <option value="">Все</option>
        @foreach(array_diff_key($labels,['processing'=>1]) as $key=>$name)<option value="{{$key}}">{{$name}}</option>@endforeach
    </flux:select>
    @foreach($this->report as $item)
        <details class="border-b border-zinc-200 py-2 wrap-anywhere">
            <summary>{{$item->label}} · {{$item->channel}} · №{{$item->position+1}} · {{$labels[$item->status]}} · {{$item->reason}} · попыток {{$item->attempts}} · {{$item->updated_at->timezone($tz)->format('d.m.Y H:i')}}</summary>
            <a class="underline" href="{{route('admin.client-chat',['contact'=>$item->participant_id])}}">Открыть диалог</a>
            <p class="whitespace-pre-wrap">{{$item->payload['text']}}</p>
            <div class="max-w-sm">@include('livewire.admin.partials.outreach-media',['block'=>$item->payload])</div>
            @foreach(\Illuminate\Support\Facades\DB::table('outreach_events')->where('item_id',$item->id)->orderBy('id')->get() as $event)
                <flux:text>{{\Carbon\Carbon::parse($event->created_at,'UTC')->timezone($tz)}} · {{$labels[$event->event]??$event->event}} {{$event->detail}}</flux:text>
            @endforeach
        </details>
    @endforeach
    {{$this->report->links()}}
</div>
