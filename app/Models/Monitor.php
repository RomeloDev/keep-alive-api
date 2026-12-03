<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'name',
    'url',
    'interval_minutes',
    'timeout_seconds',
    'is_active',
])]
class Monitor extends Model
{
    protected function casts(): array
    {
        return [
            'interval_minutes' => 'integer',
            'timeout_seconds' => 'integer',
            'is_active' => 'boolean',
            'last_checked_at' => 'datetime',
            'next_check_at' => 'datetime',
            'schedule_version' => 'integer',
            'check_attempt_expires_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function healthChecks(): HasMany
    {
        return $this->hasMany(HealthCheck::class);
    }

    public function incidents(): HasMany
    {
        return $this->hasMany(Incident::class);
    }

    public function scopeDueForCheck(
        Builder $query,
        CarbonInterface $asOf,
    ): Builder {
        return $query
            ->where('is_active', true)
            ->whereNotNull('next_check_at')
            ->where('next_check_at', '<=', $asOf);
    }

    public function scopeWithoutLiveCheckClaim(Builder $query, CarbonInterface $asOf): Builder
    {
        return $query->where(function (Builder $query) use ($asOf): void {
            $query->whereNull('check_attempt_expires_at')
                ->orWhere('check_attempt_expires_at', '<=', $asOf);
        });
    }
}
