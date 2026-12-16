<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\UserConsent;
use App\Services\Legal\ConsentService;
use App\Services\Legal\LegalDocuments;
use App\Support\ApiMessages;
use App\Support\AppLocale;
use Illuminate\Http\Request;

/** What this account has acknowledged, and acknowledging the current versions. */
class ConsentController extends Controller
{
    public function __construct(private readonly LegalDocuments $documents, private readonly ConsentService $consents) {}

    public function index(Request $request)
    {
        $user = $request->user();
        $history = $user->consents()->orderBy('accepted_at')->orderBy('id')->get();

        return response()->json([
            'current' => collect($this->documents->keys())->map(function (string $d) use ($history) {
                $version = $this->documents->version($d);
                $accepted = $history->first(fn ($c) => $c->document === $d && $c->version === $version);

                return [
                    'document' => $d,
                    'version' => $version,
                    'draft' => $this->documents->isDraft($d),
                    'accepted_at' => $accepted?->accepted_at?->toIso8601String(),
                ];
            })->values(),
            'history' => $history->map(fn ($c) => [
                'document' => $c->document,
                'version' => $c->version,
                'accepted_at' => $c->accepted_at->toIso8601String(),
            ])->values(),
            'pending' => $this->consents->pending($user),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'documents' => ['required', 'array', 'min:1'],
            'documents.*' => ['string', 'max:40'],
        ]);

        foreach ($data['documents'] as $document => $version) {
            if (! $this->documents->exists((string) $document) || $version !== $this->documents->version((string) $document)) {
                return response()->json(['message' => ApiMessages::consentStale(), 'code' => 'documents_changed'], 422);
            }
        }

        $this->consents->accept($request->user(), array_keys($data['documents']), AppLocale::fromStored(app()->getLocale()), UserConsent::SOURCE_PROMPT);

        return $this->index($request);
    }
}
