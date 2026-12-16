<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Legal\LegalDocuments;
use App\Support\AppLocale;

/** The notices, readable before anyone signs up. Public on purpose. */
class LegalController extends Controller
{
    public function __construct(private readonly LegalDocuments $documents) {}

    public function index()
    {
        return response()->json(collect($this->documents->keys())->map(fn (string $d) => [
            'document' => $d,
            'version' => $this->documents->version($d),
            'draft' => $this->documents->isDraft($d),
            'required_at_registration' => in_array($d, $this->documents->requiredAtRegistration(), true),
        ])->values());
    }

    public function show(string $document)
    {
        abort_unless($this->documents->exists($document), 404);

        $locale = AppLocale::fromStored(app()->getLocale());

        return response()->json([
            'document' => $document,
            'version' => $this->documents->version($document),
            'draft' => $this->documents->isDraft($document),
            'locale' => $locale->value,
            'text' => $this->documents->text($document, $locale),
        ]);
    }
}
