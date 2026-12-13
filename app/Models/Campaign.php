<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class Campaign extends Model
{
    public const STATES = ['draft' => 'Черновик', 'scheduled' => 'Запланирована', 'review' => 'Требует проверки', 'queued' => 'В очереди', 'running' => 'Отправляется', 'done' => 'Завершена', 'issues' => 'Завершена с замечаниями', 'stopped' => 'Остановлена'];

    public const AUDIENCES = ['teams' => 'Команды', 'players' => 'Игроки', 'all' => 'Все подписчики'];

    public const CHANNELS = ['' => 'Telegram и ВКонтакте', 'telegram' => 'Только Telegram', 'vk' => 'Только ВКонтакте'];

    protected $guarded = [];

    protected $casts = ['form' => 'array', 'summary' => 'array', 'starts_at' => 'datetime', 'finished_at' => 'datetime'];

    public function items()
    {
        return $this->hasMany(OutreachItem::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'author');
    }

    public function logEvent(string $event, ?int $item = null, ?string $detail = null): void
    {
        DB::table('outreach_events')->insert(['campaign_id' => $this->id, 'staff_id' => auth('web')->id(), 'item_id' => $item, 'event' => $event, 'detail' => $detail, 'created_at' => now('UTC')]);
    }
}
