<?php

namespace App\Models;

use App\Services\TeamSegmentation\RefreshTeams;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

class GameRegistration extends Model
{
    public const MAX_PLAYERS = 65535;

    public const MAX_COMMENT_LENGTH = 500;

    protected $fillable = ['participant_id', 'team_id', 'team_name', 'players_count', 'captain_name', 'captain_phone', 'comment'];

    protected $casts = ['cancelled_at' => 'datetime', 'registered_at' => 'datetime', 'previous_team_names' => 'array'];

    protected static function booted(): void
    {
        static::saved(fn (self $registration) => app(RefreshTeams::class)->registrationSaved($registration));
        static::deleted(fn (self $registration) => app(RefreshTeams::class)->afterCommit([$registration->team_id]));
    }

    /** @return BelongsTo<Team, $this> */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /** @return BelongsTo<Game, $this> */
    public function game(): BelongsTo
    {
        return $this->belongsTo(Game::class);
    }

    /** @return BelongsTo<Participant, $this> */
    public function participant(): BelongsTo
    {
        return $this->belongsTo(Participant::class);
    }

    public function scopeVisibleTo(Builder $query, Participant $participant): void
    {
        $query->where(fn (Builder $registration) => $registration
            ->whereHas('team', fn (Builder $team) => $team->availableTo($participant))
            ->orWhere(fn (Builder $legacy) => $legacy->whereNull('team_id')->where('participant_id', $participant->id)));
    }

    public function canManage(Participant $participant): bool
    {
        return $this->participant_id === $participant->id || $this->team?->captain_participant_id === $participant->id;
    }

    public function matchesReportedTeamName(string $name): bool
    {
        $key = Team::nameKey($name);

        return collect([$this->team_name, ...($this->previous_team_names ?? [])])
            ->contains(fn (string $registeredName): bool => Team::nameKey($registeredName) === $key);
    }

    /** @return Collection<int, Participant> */
    public function messageRecipients(): Collection
    {
        return collect(array_filter([$this->participant, $this->team?->captainParticipant]))->unique('id')->values();
    }

    /** @return HasMany<RegistrationDelivery, $this> */
    public function deliveries(): HasMany
    {
        return $this->hasMany(RegistrationDelivery::class, 'registration_id');
    }
}
