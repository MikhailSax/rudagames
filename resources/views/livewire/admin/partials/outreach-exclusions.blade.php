<details><summary>Исключено до запуска · {{count($excluded)}}</summary>
@foreach(collect($excluded)->flatMap(fn($item)=>$item['reasons'])->countBy() as $reason=>$number)
    <flux:badge>{{$reason}} · {{$number}}</flux:badge>
@endforeach
@foreach($excluded as $entry)<p>{{$entry['label']}} · {{implode(', ',$entry['reasons'])}}</p>@endforeach
</details>
