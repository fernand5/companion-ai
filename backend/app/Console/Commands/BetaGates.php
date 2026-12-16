<?php

namespace App\Console\Commands;

use App\Services\Legal\LegalDocuments;
use App\Support\PasswordRecovery;
use Illuminate\Console\Command;

/**
 * Lists what must be settled before real testers are invited, and exits non-zero while any gate is closed.
 * It reads configuration only: no database, no network, nothing is changed. Run it before every beta deploy.
 */
class BetaGates extends Command
{
    protected $signature = 'beta:gates';

    protected $description = 'List the beta release gates that are still closed (reads configuration only)';

    public function handle(LegalDocuments $documents): int
    {
        $gates = [];

        foreach ($documents->keys() as $document) {
            $gates["Legal document '{$document}' is operator-approved"] = ! $documents->isDraft($document);
        }

        $gates['AI provider key is configured'] = (bool) config('ai.api_key');
        $gates['Password recovery can send real email'] = PasswordRecovery::available();
        $gates['Existing accounts cannot confirm their own age (OD-20)'] = ! config('ai.self_attestation_for_existing');
        $gates['Production APP_DEBUG is off'] = ! config('app.debug') || ! app()->isProduction();

        $open = 0;

        foreach ($gates as $name => $ok) {
            $this->line(($ok ? '  [ok]     ' : '  [CLOSED] ').$name);
            $open += $ok ? 0 : 1;
        }

        $this->newLine();
        $this->line($open === 0 ? 'All gates in this list are open. Operator decisions OD-9, OD-10 and the privacy review are still yours.' : "{$open} gate(s) closed.");

        return $open === 0 ? self::SUCCESS : self::FAILURE;
    }
}
