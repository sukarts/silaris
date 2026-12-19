<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * D17 (19/12/2026) : clore un dossier dans SILARIS signifie « opérations terrain terminées » ;
 * la facture vient après, dans Odoo. Les workflows déjà installés n'exigent plus de facture
 * pour clore.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (DB::table('workflow_steps')->where('key', 'closure')->get(['id', 'workflow_definition_id', 'conditions']) as $step) {
            $conditions = json_decode((string) $step->conditions, true) ?: [];
            $requires = array_values(array_filter((array) ($conditions['requires'] ?? []), fn ($fact) => $fact !== 'invoice_issued'));
            if ($requires === ($conditions['requires'] ?? [])) {
                continue;
            }
            $conditions['requires'] = $requires;
            DB::table('workflow_steps')->where('id', $step->id)->update(['conditions' => json_encode($conditions), 'updated_at' => now()]);
            Cache::forget("workflow_steps:{$step->workflow_definition_id}");
        }
    }

    public function down(): void
    {
        // Le retour à l'exigence de facture se décide tenant par tenant : rien d'automatique.
    }
};
