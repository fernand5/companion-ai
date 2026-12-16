<?php

namespace Tests\Support;

use App\Services\Legal\LegalDocuments;

/** A valid sign-up body: an adult who has read and accepted the current notices. Override any field. */
final class Registration
{
    public static function with(array $fields = []): array
    {
        $documents = app(LegalDocuments::class);

        return $fields + [
            'adult_confirmation' => true,
            'birth_year' => now()->year - 30,
            'accepted_documents' => collect($documents->keys())->mapWithKeys(fn ($d) => [$d => $documents->version($d)])->all(),
        ];
    }
}
