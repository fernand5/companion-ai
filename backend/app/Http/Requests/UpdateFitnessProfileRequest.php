<?php

namespace App\Http\Requests;

use App\Services\Ai\CoachStyle;
use App\Services\Ai\ResponseDetail;
use App\Services\Fitness\ProfileChoices;
use App\Support\ApiMessages;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateFitnessProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'height_cm' => ['nullable', 'numeric', 'min:50', 'max:260'],
            'weight_kg' => ['nullable', 'numeric', 'min:20', 'max:400'],
            'age' => ['nullable', 'integer', 'min:10', 'max:120'],
            'sex' => ['nullable', 'string', 'in:male,female,other'],
            'fitness_level' => ['nullable', 'string', 'in:beginner,intermediate,advanced'],
            'primary_goal' => ['nullable', 'string', 'max:255'],
            'secondary_goal' => ['nullable', 'string', 'max:255'],
            'equipment' => ['nullable', 'array'],
            'equipment.*' => ['string', 'max:100'],
            'preferred_training_days' => ['nullable', 'array'],
            'preferred_training_days.*' => ['integer', 'min:0', 'max:6'],
            'preferred_training_duration_minutes' => ['nullable', 'integer', 'min:5', 'max:240'],
            // Chosen from fixed lists (ProfileChoices): never free text. `null` means "not answered yet"; the answers
            // "none" and "prefer not to say" are answers and stand alone.
            'limitations' => ['nullable', 'array', 'max:12', function ($attribute, $value, $fail) {
                if (is_array($value) && count($value) > 1 && array_intersect($value, ProfileChoices::NO_LIMITATIONS) !== []) {
                    $fail(ApiMessages::limitationsExclusive());
                }
            }],
            'limitations.*' => ['string', Rule::in(ProfileChoices::LIMITATIONS)],
            'preferred_activities' => ['nullable', 'array', 'max:8'],
            'preferred_activities.*' => ['string', Rule::in(ProfileChoices::ACTIVITIES)],
            // Optional (a partial update leaves them alone) but never null or free text.
            'coach_style' => ['sometimes', 'required', 'string', Rule::in(CoachStyle::values())],
            'response_detail' => ['sometimes', 'required', 'string', Rule::in(ResponseDetail::values())],
        ];
    }
}
