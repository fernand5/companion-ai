<?php

/*
|--------------------------------------------------------------------------
| Versioned legal and safety documents
|--------------------------------------------------------------------------
|
| Each document has a version and a status. Changing the wording means changing the version: every account is then asked
| to acknowledge the new one, and the old acknowledgement stays in the history.
|
| `status: draft` means the text was written for the operator to review and has NOT been legally approved. The API and
| the screens say so. Beta release stays blocked while any document is a draft (App\Console\Commands\BetaGates).
|
| The texts live in resources/legal/{document}.{locale}.md.
|
*/

return [
    'documents' => [
        'terms' => ['version' => '2026-12-16.draft1', 'status' => 'draft', 'required_at_registration' => true],
        'privacy' => ['version' => '2026-12-16.draft1', 'status' => 'draft', 'required_at_registration' => true],
        // What the AI coach is and is not, and that what is typed is sent to Google Gemini. Gates every AI call.
        'ai_notice' => ['version' => '2026-12-16.draft1', 'status' => 'draft', 'required_at_registration' => true],
    ],

    // The document whose acknowledgement every AI call requires.
    'ai_document' => 'ai_notice',
];
