<?php

namespace App\Services\Legal;

use App\Support\AppLocale;

/** The versioned documents (config/legal.php) and their texts (resources/legal). */
class LegalDocuments
{
    /** @return list<string> */
    public function keys(): array
    {
        return array_keys(config('legal.documents'));
    }

    public function exists(string $document): bool
    {
        return isset(config('legal.documents')[$document]);
    }

    public function version(string $document): string
    {
        return (string) config("legal.documents.{$document}.version");
    }

    public function isDraft(string $document): bool
    {
        return config("legal.documents.{$document}.status") !== 'approved';
    }

    /** The text in the asked language; English when that language has none. */
    public function text(string $document, AppLocale $locale): string
    {
        foreach ([$locale->value, AppLocale::DEFAULT->value] as $candidate) {
            $path = resource_path("legal/{$document}.{$candidate}.md");

            if (is_file($path)) {
                return (string) file_get_contents($path);
            }
        }

        return '';
    }

    /** @return list<string> The documents that must be acknowledged to register. */
    public function requiredAtRegistration(): array
    {
        return array_values(array_filter($this->keys(), fn ($d) => config("legal.documents.{$d}.required_at_registration")));
    }
}
