@if($block['file'])
    @if($block['type']==='video')
        <video class="w-full rounded-lg" controls src="{{route('outreach.media',basename($block['file']))}}"></video>
    @else
        <img class="w-full rounded-lg" src="{{route('outreach.media',basename($block['file']))}}" alt="Изображение рассылки">
    @endif
@elseif($block['vkVideo'])
    <a class="underline" target="_blank" rel="noopener" href="https://vk.com/{{$block['vkVideo']}}">Видео VK · {{$block['vkVideo']}}</a>
@endif
<p class="whitespace-pre-wrap" x-init="window.outreachPreview($el,@js($block))">{{$block['text']}}</p>
@foreach($block['buttons'] as $buttons)
    <div class="mt-1 flex flex-wrap gap-1">
    @foreach($buttons as $button)
        <a class="flex-1 rounded bg-blue-100 p-2 text-center text-sm text-blue-900" target="_blank" rel="noopener" href="{{$button['url']}}">{{$button['text']}}</a>
    @endforeach
    </div>
@endforeach
