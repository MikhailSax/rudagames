<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OutreachItem extends Model
{
    public const LABELS = ['waiting' => 'Ожидает предыдущего', 'stopped' => 'Остановлено', ...ClientMessage::STATUS_LABELS];

    protected $guarded = [];

    protected $casts = ['payload' => 'array'];
}
