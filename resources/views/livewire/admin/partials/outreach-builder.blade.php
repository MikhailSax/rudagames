<div x-data="{preview:false, messenger:'{{$channel?:'telegram'}}'}" class="space-y-4">
@if($step===2)
    <flux:text>{{$audiences[$audience]}} · отмечено {{$this->rowCount}} · {{$channels[$channel]}} · <button class="underline" wire:click="go(1)">Изменить получателей</button></flux:text>
    <flux:select wire:model.live="gameId" label="Рекламируемая игра">
        <option value="">Без привязки</option>
        @foreach($this->games as $g)<option value="{{$g->id}}">{{$g->name}} · {{$g->localStart()->format('d.m.Y H:i')}}</option>@endforeach
    </flux:select>
    <div class="flex flex-wrap gap-2">
        @foreach(['common'=>'Общая версия','telegram'=>'Telegram','vk'=>'ВКонтакте'] as $key=>$name)
        <flux:button :variant="$version===$key?'primary':'filled'" wire:click="$set('version','{{$key}}')">{{$name}}{{ $key!=='common'&&isset($versions[$key])?' · своя версия':'' }}</flux:button>
        @endforeach
        <button class="underline lg:hidden" x-on:click="preview=!preview" x-text="preview?'Редактор':'Предпросмотр'"></button>
    </div>
    @if($channel!=='telegram')<flux:checkbox wire:model.live="plainVk" label="Принимаю обычный текст VK без стилей, ссылки показывать в скобках"/>@endif
    @foreach(\App\Services\Outreach\Composer::channels(['channel'=>$channel]) as $active)
        @php([$textMax,$captionMax,$rowsMax,$colsMax,$buttonMax]=\App\Services\Outreach\Composer::LIMITS[$active])
        <flux:text>{{$active}} · текст до {{$textMax}}, подпись до {{$captionMax}}, кнопки до {{$rowsMax}} рядов по {{$colsMax}}, подпись до {{$buttonMax}} знаков {{$active==='vk'?'· всего до 10 кнопок':''}}</flux:text>
    @endforeach
    <flux:checkbox wire:model.live="tracking"  label="Учитывать переходы по кнопкам и встроенным ссылкам"/>
@endif
<div class="grid items-start gap-5 {{$step===2?'lg:grid-cols-[minmax(0,1fr)_20rem]':''}}">
@if($step===2)
<div class="min-w-0 space-y-4" :class="preview?'hidden lg:block':''">
    @if(!isset($versions[$version]))
        <flux:button wire:click="separate">Изменить отдельно для {{$version}}</flux:button>
    @else
        @if($version!=='common')<flux:button wire:click="inheritVersion" wire:confirm="Удалить отдельные правки?">Вернуть общую версию</flux:button>@endif
        @foreach($versions[$version] as $i=>$b)
        @php($field="versions.$version.$i")
        <flux:card wire:key="block-{{$i}}-{{$b['id']}}" class="space-y-3">
            <div class="flex flex-wrap items-center gap-2">
                <strong class="mr-auto">{{$i+1}} · {{['text'=>'Текст','photo'=>'Картинка','video'=>'Видео'][$b['type']]}}</strong>
                @foreach(['up'=>'↑','down'=>'↓','copy'=>'Копия','remove'=>'Удалить'] as $action=>$label)
                    <flux:button size="sm" wire:click="changeBlock({{$i}},'{{$action}}')">{{$label}}</flux:button>
                @endforeach
            </div>
            @if($b['type']!=='text')
                <div x-data="{progress:0}" x-on:livewire-upload-progress="progress=$event.detail.progress" x-on:livewire-upload-finish="progress=0">
                    <flux:input type="file" wire:model="uploads.{{$i}}" :accept="$b['type']==='video'?'video/mp4':'image/png,image/jpeg'" :label="($b['type']==='video'?'MP4 H.264 · до 5 мин, 1920 px':'JPEG, PNG · до 12 Мп').' · до '.\App\Services\Outreach\Media::limit().' КБ'"/>
                    <progress x-show="progress" max="100" :value="progress"></progress>
                    <span wire:loading wire:target="uploads.{{$i}},mediaAction">Подготовка…</span>
                </div>
                @if(isset($b['file']))
                    @if($b['type']==='video')
                        <video class="max-h-72 w-full" controls src="{{route('outreach.media',$b['file'])}}"></video>
                        @foreach(['start'=>'Начало','end'=>'Конец'] as $edge=>$name)
                            <label>{{$name}} · {{$b[$edge]}} с
                                <input class="w-full" type="range" min="0" max="{{$b['duration']}}" step="0.01" wire:model.change="{{$field}}.{{$edge}}">
                            </label>
                        @endforeach
                        <flux:button wire:click="mediaAction({{$i}},'clip')">Обрезать</flux:button>
                        <flux:button wire:click="mediaAction({{$i}},'reset')">Весь ролик</flux:button>
                    @else
                        <img class="max-h-60 rounded" src="{{route('outreach.media',$b['file'])}}" alt="Афиша">
                    @endif
                    <flux:button wire:click="mediaAction({{$i}},'remove')">Убрать файл</flux:button>
                @endif
                @if($b['type']==='video'&&$channel!=='telegram')
                    <flux:input label="Видео сообщества VK" description="Загрузите в VK отдельно. Пример идентификатора video-123_456. Обрезка выше применяется к Telegram." wire:model.live.debounce.400ms="{{$field}}.vkVideo"/>
                @endif
            @endif
            <div wire:ignore wire:key="editor-{{$b['id']}}-{{$i}}" x-data x-init="window.outreachEditor($el,$wire,'{{$field}}.doc',@js($b['doc']))">
                <div class="flex flex-wrap gap-1" data-tools></div>
                <div data-visual class="mt-2 rounded-lg border border-zinc-300 p-3"></div>
                <textarea hidden data-markdown aria-label="Исходный Markdown" class="mt-2 min-h-36 w-full rounded-lg border p-3 font-mono"></textarea>
                <div data-markdown-status aria-live="polite" class="mt-2 text-sm text-green-700 dark:text-green-400 empty:hidden"></div>
                <div data-markdown-warnings class="mt-2 space-y-1 text-sm text-amber-800 dark:text-amber-300 empty:hidden"></div>
                <small class="block">**жирный** · *курсив* · ~~зачёркнутый~~ · &lt;u&gt;подчёркнутый&lt;/u&gt; · [текст](https://quizuu.ru/)</small>
                <small class="block">Если оформление не вставилось, скопируйте исходник с символами Markdown. В ChatGPT можно попросить выдать анонс в блоке кода и нажать «Копировать код».</small>
            </div>
            <div class="flex flex-wrap gap-1">
                @foreach(['player','team','captain','games_count','last_game','game','date','time','venue','price','registration_link'] as $var)
                    @php($disabled=in_array($var,['team','captain','games_count','last_game'])?$audience!=='teams':($var!=='player'&&!$gameId))
                    <button class="rounded bg-zinc-100 px-2 py-1 text-xs disabled:opacity-40 dark:bg-zinc-700" @disabled($disabled) title="{{$disabled?'Выберите командную аудиторию или игру':'Вставить'}}" x-on:click="$el.parentElement.previousElementSibling.insertText('{{ '{'.$var.'}' }}')">{{'{'.$var.'}'}}</button>
                @endforeach
            </div>
            @foreach($b['buttons'] as $k=>$btn)
                <div class="grid gap-2 sm:grid-cols-2" wire:key="{{$b['id']}}-button-{{$k}}">
                    <flux:input label="Подпись" wire:model.live.debounce.350ms="{{$field}}.buttons.{{$k}}.label"/>
                    <flux:input label="Ряд" type="number" min="1" max="8" wire:model.live="{{$field}}.buttons.{{$k}}.row"/>
                    <label class="col-span-full text-sm">URL или страница
                        <input class="w-full rounded border p-2" list="destinations" wire:model.live.debounce.400ms="{{$field}}.buttons.{{$k}}.url">
                    </label>
                    <div class="col-span-full flex gap-2">
                    @foreach(['up'=>'↑','down'=>'↓','remove'=>'Удалить'] as $op=>$label)<flux:button size="sm" wire:click="changeBlock({{$i}},'{{$op}}',{{$k}})">{{$label}}</flux:button>@endforeach
                    </div>
                </div>
            @endforeach
            <flux:button size="sm" wire:click="changeBlock({{$i}},'add')">+ Добавить кнопку</flux:button>
            @if($b['buttons'])<flux:text>Укажите новый номер ряда, чтобы перенести кнопку или создать ряд.</flux:text>@endif
        </flux:card>
        @endforeach
        <datalist id="destinations">
            <option value="schedule">Расписание</option><option value="{registration_link}">Рекламируемая игра</option>
            @foreach($this->games as $g)<option value="game:{{$g->id}}">{{$g->name}} · {{$g->localStart()->format('d.m.Y')}}</option>@endforeach
        </datalist>
        <div class="flex flex-wrap gap-2">
            @foreach(['text'=>'Текст','photo'=>'Картинка','video'=>'Видео'] as $type=>$name)
                <flux:button wire:click="addBlock('{{$type}}')">+ {{$name}}</flux:button>
            @endforeach
            @if($undoBlock)<flux:button wire:click="changeBlock(0,'undo')">Отменить удаление</flux:button>@endif
        </div>
    @endif
</div>
@endif
<div class="min-w-0 space-y-3 lg:sticky lg:top-4" :class="!preview && $wire.step===2?'hidden lg:block':''">
    <flux:select label="Пример получателя" wire:model.live="example">
        @foreach($this->samples as $key=>$sample)<option value="{{$key}}">{{$sample[0]}}</option>@endforeach
    </flux:select>
    <flux:text>Приблизительный вид сообщений</flux:text>
    @if(!$channel&&$step===2)
        <flux:button size="sm" x-on:click="messenger='telegram'">Telegram</flux:button>
        <flux:button size="sm" x-on:click="messenger='vk'">ВКонтакте</flux:button>
    @endif
    <div class="grid gap-4 {{$step===3?'md:grid-cols-2':''}}">
    @foreach($this->previews as $ch=>$blocks)
        <div x-show="$wire.step===3||messenger==='{{$ch}}'" class="min-w-0 space-y-2 rounded-3xl border-4 border-zinc-700 bg-sky-100 p-3 text-zinc-900">
            <strong>{{$ch==='vk'?'ВКонтакте':'Telegram'}} · {{is_array($blocks)?count($blocks):'Ошибка'}}</strong>
            @if($this->markdownWarnings[$ch])
                @foreach($this->markdownWarnings[$ch] as $warning)<p class="text-sm text-amber-900 wrap-anywhere">{{$warning}}</p>@endforeach
                <flux:button size="sm" wire:click="editPreview('{{$ch}}')" x-on:click="preview=false">Исправить в редакторе</flux:button>
            @endif
            @if(is_string($blocks))<p class="text-red-700">{{$blocks}}</p>
            @else
                @foreach($blocks as $block)
                    <div class="rounded-xl bg-white p-3 wrap-anywhere" wire:key="preview-{{$ch}}-{{$loop->index}}-{{md5(json_encode($block))}}">
                        @include('livewire.admin.partials.outreach-media')
                        @if($block['tracking'])
                            <p class="mt-2 text-xs text-zinc-700">При отправке эти ссылки и кнопки будут отслеживаться. В предпросмотре они открывают конечный адрес без учёта клика.</p>
                        @endif
                    </div>
                @endforeach
            @endif
        </div>
    @endforeach
    </div>
</div>
</div>
@if($this->testChats)
    <flux:select label="Тестовый чат сотрудника" wire:model.live="testChannel">
        <option value="">Все подключённые тестовые чаты</option>
        @foreach($this->testChats as $ch=>$p)<option value="{{$ch}}">{{$ch}} · {{$p->name}} #{{$p->id}}</option>@endforeach
    </flux:select>
    <flux:button wire:click="testMessage" wire:confirm="Отправить тест в указанные чаты сотрудника?">Отправить себе для проверки</flux:button>
@else
    <flux:text>Для теста напишите боту или сообществу со своего аккаунта и попросите администратора привязать подтверждённый чат к сотруднику в OUTREACH_TEST_CHATS.</flux:text>
@endif
</div>
