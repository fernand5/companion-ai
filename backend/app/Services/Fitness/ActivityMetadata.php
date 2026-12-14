<?php

namespace App\Services\Fitness;

use Closure;

/**
 * Bounds for the parts of an activity's metadata that are counted. A rule on the whole array on purpose: a nested
 * rule would drop every other metadata key from the validated input.
 */
final class ActivityMetadata
{
    public const MAX_STEPS = 200_000;

    public static function rule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_array($value) || ! array_key_exists('steps', $value) || $value['steps'] === null) {
                return;
            }

            $steps = $value['steps'];

            if (is_bool($steps) || filter_var($steps, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => self::MAX_STEPS]]) === false) {
                $fail('Steps must be a whole number from 0 to '.number_format(self::MAX_STEPS).'.');
            }
        };
    }
}
