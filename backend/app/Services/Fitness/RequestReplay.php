<?php

namespace App\Services\Fitness;

use App\Models\Scopes\ExcludeVoided;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;

/**
 * Saves a record once for a given client request id. A retry (a double click, a network retry, a response that
 * never arrived) gets the record already stored. Records are never matched by their content: two identical
 * workouts can both be real. The database's unique (user, request id) key settles two requests arriving together.
 */
final class RequestReplay
{
    /**
     * @template T of Model
     *
     * @param  class-string<T>  $model
     * @param  Closure(): T  $create
     * @return T
     */
    public static function once(User $user, string $model, ?string $requestId, Closure $create): Model
    {
        if ($requestId === null) {
            return $create();
        }

        $stored = fn (): ?Model => $model::withoutGlobalScope(ExcludeVoided::class)
            ->where('user_id', $user->id)
            ->where('client_request_id', $requestId)
            ->first();

        $existing = $stored();

        if ($existing === null) {
            try {
                return $create();
            } catch (UniqueConstraintViolationException $e) {
                $existing = $stored() ?? throw $e;
            }
        }

        // A late retry of something the user has since removed must not bring it back.
        if ($existing->voided_at !== null) {
            throw ValidationException::withMessages([
                'client_request_id' => 'That entry was already saved and has since been removed.',
            ]);
        }

        return $existing;
    }
}
