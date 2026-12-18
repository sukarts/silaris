<?php

declare(strict_types=1);

namespace Silaris\Modules\OdooSync\Interface\Http\Controller;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Silaris\Modules\OdooSync\Application\Job\PullPartnerFromOdoo;
use Silaris\Modules\OdooSync\Application\Job\PullPurchaseOrderFromOdoo;
use Silaris\Modules\OdooSync\Application\Service\PartnersFromOdoo;
use Silaris\Modules\OdooSync\Application\Service\PurchasesToOdoo;

/**
 * POST /v1/webhooks/odoo/{token} — automatisations « webhook » d'Odoo sur res.partner et purchase.order.
 * Odoo ne sait pas poser d'en-tête : le secret est dans l'adresse, comparé par empreinte. Le tenant
 * vient du jeton, jamais du corps ; du corps on ne retient que l'identifiant, la fiche est relue.
 */
class OdooWebhookController
{
    public function __invoke(Request $request, string $token): JsonResponse
    {
        $tenantId = DB::table('odoo_connections')->where('webhook_token_hash', hash('sha256', $token))->value('tenant_id');
        if ($tenantId === null) {
            return response()->json(['message' => 'Jeton inconnu.'], 404);
        }

        $odooId = filter_var($request->json('_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $model = $request->json('_model');
        if ($odooId !== false && $model === 'res.partner' && PartnersFromOdoo::enabled($tenantId)) {
            PullPartnerFromOdoo::dispatch($tenantId, $odooId);
        } elseif ($odooId !== false && $model === 'purchase.order' && PurchasesToOdoo::enabled($tenantId)) {
            PullPurchaseOrderFromOdoo::dispatch($tenantId, $odooId);
        } else {
            return response()->json(['status' => 'ignored'], 202);
        }

        return response()->json(['status' => 'queued'], 202);
    }
}
