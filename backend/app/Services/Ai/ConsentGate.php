<?php

namespace App\Services\Ai;

use App\Models\User;
use App\Services\Legal\LegalDocuments;

/** Whether an account has acknowledged the AI notice in its current version. */
class ConsentGate
{
    public function __construct(private readonly LegalDocuments $documents) {}

    public function aiNoticeAccepted(User $user): bool
    {
        $document = (string) config('legal.ai_document');

        return $user->consents()
            ->where('document', $document)
            ->where('version', $this->documents->version($document))
            ->exists();
    }
}
