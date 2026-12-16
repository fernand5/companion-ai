<?php

namespace App\Services\Ai;

/** Why an account may or may not reach the AI provider. The values are stable codes sent to the client. */
enum AiAccess: string
{
    case Allowed = 'allowed';
    case AgeUnconfirmed = 'age_unconfirmed';
    case Restricted = 'restricted';
    case ProfileUnder18 = 'profile_under_18';
    case NoticeNotAccepted = 'notice_not_accepted';

    public function allowed(): bool
    {
        return $this === self::Allowed;
    }
}
