<?php

namespace App\Services\Legal;

use App\Models\User;
use App\Models\UserConsent;
use App\Support\AppLocale;
use App\Support\OpsLog;

/** Records and reads acknowledgements. History is append-only; accepting twice changes nothing. */
class ConsentService
{
    public function __construct(private readonly LegalDocuments $documents) {}

    /**
     * @param  list<string>  $documents
     */
    public function accept(User $user, array $documents, AppLocale $locale, string $source): void
    {
        foreach (array_unique($documents) as $document) {
            if (! $this->documents->exists($document)) {
                continue;
            }

            UserConsent::firstOrCreate(
                ['user_id' => $user->id, 'document' => $document, 'version' => $this->documents->version($document)],
                ['locale' => $locale->value, 'source' => $source, 'accepted_at' => now()],
            );
        }

        OpsLog::event('consent.accepted', ['user_id' => $user->id, 'documents' => implode(',', $documents), 'source' => $source]);
    }

    /** @return list<string> The documents whose current version this account has not acknowledged. */
    public function pending(User $user): array
    {
        $accepted = $user->consents()->get(['document', 'version'])->map(fn ($c) => $c->document.'@'.$c->version)->all();

        return array_values(array_filter(
            $this->documents->keys(),
            fn (string $d) => ! in_array($d.'@'.$this->documents->version($d), $accepted, true),
        ));
    }
}
