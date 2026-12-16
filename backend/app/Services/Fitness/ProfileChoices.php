<?php

namespace App\Services\Fitness;

use App\Models\FitnessProfile;

/**
 * The fixed vocabulary of two profile choices collected by onboarding. They are codes, never free text, so what reaches
 * the coach is a validated list and nothing a person typed can ride along into a prompt.
 */
final class ProfileChoices
{
    /** Where it hurts or what to be careful about. `none` and `prefer_not_to_say` stand alone. */
    public const LIMITATIONS = [
        'none', 'prefer_not_to_say',
        'back', 'neck', 'shoulder', 'elbow_wrist', 'hip', 'knee', 'ankle_foot',
        'heart_or_blood_pressure', 'pregnancy_or_postpartum', 'other',
    ];

    /** The answers that mean "nothing to list" (still an answer: onboarding needs one). */
    public const NO_LIMITATIONS = ['none', 'prefer_not_to_say'];

    public const ACTIVITIES = ['strength', 'walking', 'running', 'cycling', 'swimming', 'sport', 'mobility', 'hiit'];

    /**
     * The extra profile fields the coach is told about. Nothing is added when the person listed none or declined, and
     * `prefer_not_to_say` is never forwarded as if it were information.
     *
     * @return array<string, list<string>>
     */
    public static function forPrompt(FitnessProfile $profile): array
    {
        $out = [];

        $limitations = array_values(array_diff((array) $profile->limitations, self::NO_LIMITATIONS));
        $activities = array_values(array_intersect((array) $profile->preferred_activities, self::ACTIVITIES));

        if ($limitations !== []) {
            $out['limitations'] = array_values(array_intersect($limitations, self::LIMITATIONS));
        }

        if ($activities !== []) {
            $out['preferred_activities'] = $activities;
        }

        return $out;
    }
}
