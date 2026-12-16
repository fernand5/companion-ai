<?php

/*
 * The words of the API's own error and confirmation messages, keyed by a stable code or a known exception class.
 *
 * Only the TEXT of a response is translated. HTTP statuses, headers, JSON keys and machine-readable codes never come
 * from here. A message is chosen by a code or an exception class, never by what the user typed and never by the
 * wording of another message. Nothing in the application reads one of these back to decide anything.
 *
 * English is the source: its wording is exactly what the API has always returned.
 */
return [
    // Framework-rendered errors, chosen by exception class / HTTP status in App\Support\ApiErrorLocalizer.
    'http' => [
        'unauthenticated' => 'Unauthenticated.',
        'forbidden' => 'Forbidden',
        'not_found' => 'Not Found',
        'method_not_allowed' => 'Method Not Allowed',
        'too_many_attempts' => 'Too Many Attempts.',
        'server_error' => 'Server Error',
    ],

    'auth' => [
        'logged_out' => 'Logged out.',
    ],

    'ai_access' => [
        'age_unconfirmed' => 'The AI coach is off for this account until its owner is confirmed as 18 or older.',
        'restricted' => 'The AI coach is not available for this account.',
        'profile_under_18' => 'The AI coach is off because the age on this profile is under 18.',
        'notice_not_accepted' => 'Read and accept the AI coach notice to use the AI coach.',
    ],

    'consent' => [
        'documents_required' => 'Read and accept the current terms, privacy notice and AI coach notice to continue.',
        'age_confirmation_unavailable' => 'This account cannot confirm its own age. Please contact the person who runs this service.',
        'stale' => 'These documents changed while you were reading. Reload the page and read the new version.',
    ],

    'account' => [
        'deletion_unavailable' => 'Account deletion is not available yet. Please contact the person who runs this service.',
        'deletion_restricted' => 'This account cannot be deleted from here. Please contact the person who runs this service.',
        'wrong_password' => 'That password is not correct.',
        'deleted' => 'Your account and its data have been deleted.',
    ],

    'profile' => [
        'limitations_exclusive' => 'Choose either "none" or "prefer not to say", or list specific areas, not both.',
        'onboarding_incomplete' => 'A few required answers are missing: your level, your main goal and the limitations question.',
    ],

    'recovery' => [
        'sent' => 'If an account exists for that email, a reset link is on its way. It works once and expires in :minutes minutes.',
        'unavailable' => 'Password recovery is not available yet. Please contact the person who runs this service.',
        'invalid_token' => 'This reset link is invalid or has expired. Request a new one.',
        'reset_done' => 'Your password has been changed. Sign in with the new password.',
    ],

    'coach' => [
        'busy' => 'Your coach is still working on your previous message — please wait for the reply first.',
    ],

    // AiProviderException: one entry per stable reason code (not_configured, rate_limited, unavailable).
    'provider' => [
        'not_configured' => 'The AI coach is not configured yet. Set AI_API_KEY in the backend .env file.',
        'rate_limited' => 'Your coach is at its request limit for now — please wait a moment and try again.',
        'unavailable' => 'The AI coach is temporarily unavailable — please try again in a moment.',
    ],

    'exercise_demo' => [
        'unavailable' => 'No demonstration is available for this exercise.',
        'failed' => 'The exercise demonstration is unavailable right now.',
    ],

    'progression' => [
        'unavailable' => 'Progression suggestions are temporarily unavailable. Please try again later.',
        'restricted' => 'Load suggestions are not available for this account.',
    ],

    'weekly_plan' => [
        'already_covered' => 'This week already reflects your recurring schedule.',
        // Recognised failures of a weekly-plan request, and the safe line used for any other.
        'incomplete_decision' => 'The weekly plan could not be updated because the decision was incomplete. Please try again.',
        'nothing_changed' => 'Nothing was changed in your plan.',
        'failed' => 'The weekly plan could not be updated. Please review the changes and try again.',
    ],

    // Messages the request classes and the fitness services raise as validation errors.
    'validation' => [
        'only_proposal' => 'Only the proposal can be submitted.',
        'set_needs_value' => 'Each set needs reps, weight or duration.',
        'plan_has_performance' => 'This day already has recorded workout performance, so its plan can no longer be replaced.',
        'plan_started' => 'This day\'s workout has already been started or finished, so its plan can no longer be replaced.',
        'exercise_not_pending' => 'This exercise is no longer pending, so its target can no longer be changed.',
        'record_one_set' => 'Record at least one completed set, or skip the exercise instead.',
        'date_in_future' => 'logged_date cannot be in the future: this records something that already happened. Upcoming sessions belong in the schedule or the plan.',
        'date_outside_range' => 'Date :date is outside the days that can be planned (:start to :end).',
        'date_outside_week' => 'Date :date is outside the current week (:start to :end).',
        'invalid_steps' => 'Steps must be a whole number from 0 to 200,000.',
        'restore_recorded_again' => 'The plan for :date has been recorded again since this workout was removed, so it was not restored.',
        'restore_skipped_since' => 'An exercise on :date was skipped after this workout was removed. Reset it first, then restore.',
        'plan_has_set_aside_values' => 'This day has sets you entered and then unticked. Log them or discard them before the plan is replaced.',
        'voiding_unavailable' => 'Removing and restoring records is not available right now.',
        'entry_already_removed' => 'That entry was already saved and has since been removed.',
    ],
];
