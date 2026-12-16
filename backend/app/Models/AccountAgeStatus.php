<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** The age standing of one account. No row means "not confirmed". See App\Services\Ai\AiEligibility. */
class AccountAgeStatus extends Model
{
    public const ADULT = 'adult';

    public const MINOR = 'minor';

    public const SUPERVISED_CHILD = 'supervised_child';

    /** Set only by an operator command; the account cannot change or clear it. */
    public const RESTRICTED = [self::MINOR, self::SUPERVISED_CHILD];

    public const SOURCE_REGISTRATION = 'registration';

    public const SOURCE_SELF = 'self_attested';

    public const SOURCE_OPERATOR = 'operator';

    protected $fillable = ['user_id', 'status', 'birth_year', 'source', 'confirmed_at'];

    protected function casts(): array
    {
        return ['confirmed_at' => 'datetime', 'birth_year' => 'integer'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isRestricted(): bool
    {
        return in_array($this->status, self::RESTRICTED, true);
    }
}
