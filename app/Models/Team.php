<?php

namespace App\Models;

use App\Exceptions\TeamNameTaken;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use Normalizer;

class Team extends Model
{
    use HasFactory;

    protected $fillable = [
        'ruda_team_id',
        'phone',
        'current_name',
        'captain_name',
        'email',
        'telegram_chat_id',
        'telegram_link_token',
        'telegram_linked_at',
        'first_game_at',
        'last_game_at',
        'games_count',
        'total_revenue',
        'avg_team_size',
        'avg_interval_days',
        'lifecycle_stage',
        'activity_status',
        'ltv',
        'favorite_product_id',
    ];

    protected $casts = [
        'first_game_at' => 'datetime',
        'last_game_at' => 'datetime',
        'telegram_linked_at' => 'datetime',
        'archived_at' => 'datetime',
        'total_revenue' => 'decimal:2',
        'avg_team_size' => 'decimal:2',
        'ltv' => 'decimal:2',
    ];

    public function participations(): HasMany
    {
        return $this->hasMany(GameParticipation::class);
    }

    public function games(): BelongsToMany
    {
        return $this->belongsToMany(Game::class, 'game_participations')
            ->withPivot(['team_name_at_time', 'players_count', 'revenue'])
            ->withTimestamps();
    }

    public function nameHistory(): HasMany
    {
        return $this->hasMany(TeamNameHistory::class);
    }

    public function communications(): HasMany
    {
        return $this->hasMany(Communication::class);
    }

    public function players(): BelongsToMany
    {
        return $this->belongsToMany(Player::class, 'team_player')
            ->withTimestamps();
    }

    public function favoriteProduct(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'favorite_product_id');
    }

    /** @return BelongsTo<Participant, $this> */
    public function captainParticipant(): BelongsTo
    {
        return $this->belongsTo(Participant::class, 'captain_participant_id');
    }

    public function members(): BelongsToMany
    {
        return $this->belongsToMany(Participant::class, 'team_members')->withTimestamps();
    }

    public function accessRequests(): HasMany
    {
        return $this->hasMany(TeamAccessRequest::class);
    }

    public function scopeAvailableTo(Builder $query, Participant $participant): void
    {
        $query->active()->where(fn (Builder $team) => $team
            ->where('captain_participant_id', $participant->id)
            ->orWhereHas('members', fn (Builder $member) => $member->whereKey($participant->id)));
    }

    public function scopeMatchingName(Builder $query, string $name): void
    {
        $key = self::nameFingerprint($name);
        $legacyMatches = self::query()->whereNull('unique_name_key')->pluck('current_name', 'id')
            ->filter(fn (string $legacyName) => self::nameFingerprint($legacyName) === $key)->keys();

        $query->where(fn (Builder $team) => $team->where('unique_name_key', $key)->orWhereIn('teams.id', $legacyMatches->all()));
    }

    public function hasParticipant(Participant $participant, bool $lock = false): bool
    {
        return $this->archived_at === null && ($this->captain_participant_id === $participant->id
            || $this->members()->whereKey($participant->id)->when($lock, fn ($query) => $query->lockForUpdate())->first() !== null);
    }

    public static function cleanName(string $name): string
    {
        return Str::squish(Normalizer::normalize($name, Normalizer::FORM_C) ?: $name) ?? '';
    }

    public static function nameKey(string $name): string
    {
        return mb_strtolower(self::cleanName($name), 'UTF-8');
    }

    public static function nameFingerprint(string $name): string
    {
        return hash('sha256', self::nameKey($name));
    }

    public function save(array $options = []): bool
    {
        if (! $this->exists || ($this->isDirty('current_name')
            && self::nameKey($this->current_name) !== self::nameKey((string) $this->getRawOriginal('current_name')))) {
            $key = self::nameFingerprint($this->current_name);
            $teams = $this->newQuery()->when($this->exists, fn (Builder $query) => $query->whereKeyNot($this->id));
            // Дубликаты из старой базы сохранены. Их имена остаются занятыми после переименования первой записи.
            if ((clone $teams)->where('unique_name_key', $key)->exists()
                || $teams->whereNull('unique_name_key')->pluck('current_name')
                    ->contains(fn (string $name): bool => self::nameFingerprint($name) === $key)) {
                throw new TeamNameTaken;
            }

            $this->unique_name_key = $key;
        }

        try {
            return parent::save($options);
        } catch (UniqueConstraintViolationException $error) {
            $detail = $error->getPrevious()?->getMessage() ?? '';
            if (! str_contains($detail, 'teams_unique_name_key_unique') && ! str_contains($detail, 'teams.unique_name_key')) {
                throw $error;
            }

            throw new TeamNameTaken($error);
        }
    }

    public function saveImportedName(string $name, string $source): void
    {
        $this->current_name = $name;
        try {
            $this->save();

            return;
        } catch (TeamNameTaken) {
            if ($this->exists) {
                $this->forceFill([
                    'current_name' => $this->getRawOriginal('current_name'),
                    'unique_name_key' => $this->getRawOriginal('unique_name_key'),
                ]);

                return;
            }
        }

        // Для новой внешней команды уточняем имя, сохраняя исходное название в заявке или отчёте.
        for ($number = 1; ; $number++) {
            $suffix = ' ('.$source.($number > 1 ? ' '.$number : '').')';
            $this->current_name = rtrim(mb_substr($name, 0, 255 - mb_strlen($suffix))).$suffix;
            try {
                $this->save();

                return;
            } catch (TeamNameTaken) {
                // Уточнённое имя также может быть занято.
            }
        }
    }

    public function scopeActive(Builder $query): void
    {
        $query->whereNull('teams.archived_at');
    }

    public function deletionRequests(): HasMany
    {
        return $this->hasMany(TeamDeletionRequest::class);
    }

    public function latestDeletionRequest(): HasOne
    {
        return $this->hasOne(TeamDeletionRequest::class)->latestOfMany();
    }

    // Нормализация телефона: храним только цифры (напр. 79021699021).
    // Телефона может не быть у команд-новичков из итогов Руды.
    public function setPhoneAttribute(?string $value): void
    {
        $digits = preg_replace('/\D/', '', (string) $value);
        $this->attributes['phone'] = $digits !== '' ? $digits : null;
    }

    /**
     * Персональная ссылка команды на Telegram-бота. При первом обращении генерирует
     * токен — по нему вебхук бота свяжет chat_id с этой командой (Модуль 6: Telegram).
     */
    public function telegramLinkToken(): string
    {
        if (! $this->telegram_link_token) {
            $this->telegram_link_token = bin2hex(random_bytes(16));
            $this->save();
        }

        return $this->telegram_link_token;
    }

    public function telegramInviteUrl(): ?string
    {
        $botUsername = config('services.telegram.bot_username');

        if (! $botUsername) {
            return null;
        }

        return "https://t.me/{$botUsername}?start=".$this->telegramLinkToken();
    }

    public function isTelegramLinked(): bool
    {
        return ! empty($this->telegram_chat_id);
    }
}
