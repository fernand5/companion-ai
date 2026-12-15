<?php

namespace App\Models;

use App\Models\Scopes\ExcludeVoided;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WorkoutSession extends Model
{
    use HasFactory;

    protected static function booted(): void
    {
        static::addGlobalScope(new ExcludeVoided);
    }

    protected $fillable = [
        'user_id',
        'logged_date',
        'duration_minutes',
        'notes',
        'client_request_id',
    ];

    protected function casts(): array
    {
        return [
            'logged_date' => 'date',
            'duration_minutes' => 'integer',
            'voided_at' => 'datetime',
            'voided_state' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function exercises(): HasMany
    {
        return $this->hasMany(WorkoutExercise::class)->orderBy('position');
    }

    public function activityLog(): HasMany
    {
        return $this->hasMany(ActivityLog::class);
    }
}
