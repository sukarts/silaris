<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Silaris\Modules\OdooSync\Application\Job\PushPurchaseRequestToOdoo;
use Silaris\Modules\OdooSync\Application\Service\PurchaseOrdersFromOdoo;
use Silaris\Modules\OdooSync\Infrastructure\Transport\OdooUnavailable;
use Silaris\Modules\Shared\Infrastructure\Tenancy\TenantContext;

/*
| Étape 29, lot 4 bis PR 3 — les demandes d'achat soumises deviennent des bons de commande Odoo (D4, D14) ;
| leur état redescend (webhook, odoo:sync) et l'agent est prévenu.
*/

uses(RefreshDatabase::class);

function purchasesConnection(string $tenantId, bool $enabled = true): void
{
    DB::table('odoo_connections')->insert([
        'id' => (string) Str::uuid7(), 'tenant_id' => $tenantId,
        'base_url' => 'https://saha.odoo.com', 'database' => 'saha', 'username' => 'silaris-sync',
        'api_key' => Crypt::encryptString('k'), 'odoo_version' => '19', 'is_active' => true,
        'entity_config' => json_encode(['purchases_to_odoo' => $enabled]),
        'created_at' => now(), 'updated_at' => now(),
    ]);
}

/** Le dossier a déjà son compte analytique Odoo (lot 3 ou reprise). */
function linkShipmentToOdoo(string $tenantId, string $shipmentId, int $odooId): void
{
    DB::table('odoo_entity_maps')->insert([
        'tenant_id' => $tenantId, 'entity_type' => 'shipment', 'silaris_id' => $shipmentId,
        'odoo_model' => 'account.analytic.account', 'odoo_id' => $odooId, 'created_at' => now(), 'updated_at' => now(),
    ]);
}

/** Demande déjà soumise, posée en base ; avec ou sans son bon de commande Odoo. */
function seedSubmittedRequest(array $ids, array $d, ?int $odooId, string $status = 'submitted'): string
{
    $id = (string) Str::uuid7();
    DB::table('purchase_requests')->insert([
        'id' => $id, 'tenant_id' => $ids['tenant'], 'company_id' => $ids['company'], 'shipment_id' => $d['shipment'], 'supplier_id' => $d['supplier'], 'quote_line_id' => $d['acconage'],
        'label' => 'Acconage', 'amount' => 100_000, 'currency_code' => 'XOF', 'status' => $status,
        'odoo_id' => $odooId, 'odoo_name' => $odooId !== null ? 'P000'.$odooId : null, 'created_by' => $ids['user_transit_agent'],
        'submitted_at' => now()->subMinutes(10), 'created_at' => now(), 'updated_at' => now(),
    ]);

    return $id;
}

/** Corps des appels reçus par l'Odoo simulé pour « modèle/méthode ». */
function odooBodies(string $path): array
{
    return collect(Http::recorded())
        ->filter(fn (array $pair) => str_ends_with($pair[0]->url(), "/json/2/{$path}"))
        ->map(fn (array $pair) => $pair[0]->data())
        ->values()->all();
}

it('soumettre crée le bon de commande Odoo avec ses pièces, puis son état et son numéro redescendent et l agent est prévenu', function (): void {
    Storage::fake(config('filesystems.documents_disk', 'local'));
    Http::preventStrayRequests();
    $ids = seedCore();
    $d = seedDossierWithQuotedLines($ids);
    purchasesConnection($ids['tenant']);
    linkShipmentToOdoo($ids['tenant'], $d['shipment'], 501);
    $token = tokenFor($ids['user_transit_agent']);
    $reference = (string) DB::table('shipments')->where('id', $d['shipment'])->value('reference');

    $order = ['id' => 9001, 'name' => 'P00042', 'state' => 'draft', 'saha_motif_refus' => false];
    Http::fake([
        // L'article de la nature (code SILARIS de la ligne cotée) prime sur l'article de repli.
        'saha.odoo.com/json/2/product.product/search_read' => Http::response([['id' => 77, 'default_code' => 'DEBOURS'], ['id' => 78, 'default_code' => 'ACC']]),
        'saha.odoo.com/json/2/purchase.order/create' => Http::response([9001]),
        'saha.odoo.com/json/2/purchase.order/read' => function () use (&$order) {
            return Http::response([$order]);
        },
        'saha.odoo.com/json/2/ir.attachment/search_count' => Http::response(0),
        'saha.odoo.com/json/2/ir.attachment/create' => Http::response([5]),
    ]);

    $request = $this->withToken($token)->postJson("/api/v1/shipments/{$d['shipment']}/purchase-requests", [
        'supplier_id' => $d['supplier'], 'quote_line_id' => $d['acconage'], 'label' => 'Acconage conteneur', 'amount' => 300_000, 'note' => 'Urgent',
    ])->assertCreated()->json();
    // Une vraie pièce (UploadedFile::fake()->create() ne stocke aucun octet) : Odoo doit recevoir son contenu.
    $documentId = $this->withToken($token)->post('/api/v1/documents', [
        'shipment_id' => $d['shipment'], 'type' => 'purchase_proof', 'title' => 'Pro forma',
        'file' => UploadedFile::fake()->createWithContent('proforma.pdf', "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\n%%EOF"),
    ])->assertCreated()->json('document.id');
    $this->withToken($token)->postJson("/api/v1/purchase-requests/{$request['id']}/proofs", ['document_id' => $documentId])->assertOk();
    $this->withToken($token)->postJson("/api/v1/purchase-requests/{$request['id']}/submit")->assertOk()->assertJsonPath('status', 'submitted');

    // Odoo reçoit une demande de prix : fournisseur, origine, une ligne « Débours dossier » sur l'analytique du dossier, la pièce jointe.
    $created = odooBodies('purchase.order/create');
    expect($created)->toHaveCount(1);
    $vals = $created[0]['vals_list'][0];
    expect($vals)->toMatchArray(['partner_id' => 310, 'origin' => $reference, 'note' => 'Urgent'])
        ->and($vals['order_line'][0][2])->toMatchArray(['product_id' => 78, 'product_qty' => 1, 'price_unit' => 300000, 'analytic_distribution' => ['501' => 100]])
        ->and($vals['order_line'][0][2]['name'])->toContain($reference)->toContain('Acconage conteneur')
        ->and(odooBodies('product.product/search_read')[0]['domain'][0])->toBe(['default_code', 'in', ['ACC', 'DEBOURS']]);
    $attachment = odooBodies('ir.attachment/create')[0]['vals_list'][0];
    expect($attachment)->toMatchArray(['res_model' => 'purchase.order', 'res_id' => 9001, 'name' => 'proforma.pdf', 'mimetype' => 'application/pdf'])
        ->and(base64_decode((string) $attachment['datas'], true))->toStartWith('%PDF-1.4');

    $row = DB::table('purchase_requests')->where('id', $request['id'])->first();
    expect((int) $row->odoo_id)->toBe(9001)->and($row->odoo_name)->toBe('P00042');
    expect((int) DB::table('odoo_entity_maps')->where('entity_type', 'purchase_request')->where('silaris_id', $request['id'])->value('odoo_id'))->toBe(9001);
    expect(DB::table('odoo_sync_logs')->where('entity_type', 'purchase_request')->where('direction', 'push')->where('status', 'success')->count())->toBe(1);

    // L'état redescend : à approuver, puis confirmé. Rien de neuf → rien d'écrit.
    app(TenantContext::class)->set($ids['tenant']);
    $pull = app(PurchaseOrdersFromOdoo::class);
    $order['state'] = 'to approve';
    expect($pull->pending())->toBe(1);
    expect(DB::table('purchase_requests')->where('id', $request['id'])->value('status'))->toBe('in_approval');
    expect($pull->pending())->toBe(0);
    expect(DB::table('notifications')->count())->toBe(0);

    $order['state'] = 'purchase';
    expect($pull->pending())->toBe(1);
    $row = DB::table('purchase_requests')->where('id', $request['id'])->first();
    expect($row->status)->toBe('approved')->and($row->decided_at)->not->toBeNull()->and($row->refusal_reason)->toBeNull();

    // L'agent qui a demandé reçoit l'e-mail, rattaché à son compte.
    $notification = DB::table('notifications')->where('event_type', 'purchase_approved')->first();
    expect($notification)->not->toBeNull()
        ->and($notification->user_id)->toBe($ids['user_transit_agent'])
        ->and($notification->shipment_id)->toBe($d['shipment'])
        ->and($notification->title)->toContain($reference)
        ->and($notification->body)->toContain('P00042')->toContain('Acconage conteneur')->toContain('Manutention SA');
    $email = DB::table('users')->where('id', $ids['user_transit_agent'])->value('email');
    expect(DB::table('notification_deliveries')->where('notification_id', $notification->id)->where('channel', 'email')->where('recipient', $email)->value('status'))->toBe('sent');
    // Validée : plus rien à relire.
    expect($pull->pending())->toBe(0);
});

it('une pièce illisible sur le disque n est pas poussée vide : aucun ir.attachment, journal failed, la reprise la joint', function (): void {
    $disk = config('filesystems.documents_disk', 'local');
    Storage::fake($disk);
    Http::preventStrayRequests();
    $ids = seedCore();
    $d = seedDossierWithQuotedLines($ids);
    purchasesConnection($ids['tenant']);
    linkShipmentToOdoo($ids['tenant'], $d['shipment'], 501);
    $token = tokenFor($ids['user_transit_agent']);
    Http::fake([
        'saha.odoo.com/json/2/product.product/search_read' => Http::response([['id' => 77, 'default_code' => 'DEBOURS']]),
        'saha.odoo.com/json/2/purchase.order/create' => Http::response([9004]),
        'saha.odoo.com/json/2/purchase.order/read' => Http::response([['id' => 9004, 'name' => 'P00044', 'state' => 'draft', 'saha_motif_refus' => false]]),
        'saha.odoo.com/json/2/ir.attachment/search_count' => Http::response(0),
        'saha.odoo.com/json/2/ir.attachment/create' => Http::response([6]),
    ]);

    $request = $this->withToken($token)->postJson("/api/v1/shipments/{$d['shipment']}/purchase-requests", [
        'supplier_id' => $d['supplier'], 'quote_line_id' => $d['acconage'], 'label' => 'Acconage', 'amount' => 100_000,
    ])->assertCreated()->json();
    $documentId = $this->withToken($token)->post('/api/v1/documents', [
        'shipment_id' => $d['shipment'], 'type' => 'purchase_proof', 'title' => 'Pro forma',
        'file' => UploadedFile::fake()->createWithContent('proforma.pdf', "%PDF-1.4\n%%EOF"),
    ])->assertCreated()->json('document.id');
    $this->withToken($token)->postJson("/api/v1/purchase-requests/{$request['id']}/proofs", ['document_id' => $documentId])->assertOk();
    // Le worker lit un disque vide (volume non monté, S3 injoignable) : Storage::get() renvoie null sans lever (throw => false).
    $key = (string) DB::table('document_versions')->where('document_id', $documentId)->value('s3_key');
    Storage::disk($disk)->delete($key);
    DB::table('purchase_requests')->where('id', $request['id'])->update(['status' => 'submitted', 'submitted_at' => now()]);

    expect(fn () => PushPurchaseRequestToOdoo::dispatchSync($ids['tenant'], $request['id']))->toThrow(OdooUnavailable::class, 'proforma.pdf');
    // Le bon est créé et mémorisé avant les pièces (une reprise ne le double pas) ; aucune pièce vide ne part, l'échec est visible.
    expect(odooBodies('purchase.order/create'))->toHaveCount(1)->and(odooBodies('ir.attachment/create'))->toBeEmpty();
    expect((int) DB::table('purchase_requests')->where('id', $request['id'])->value('odoo_id'))->toBe(9004);
    $log = DB::table('odoo_sync_logs')->where('entity_type', 'purchase_request')->where('direction', 'push')->first();
    expect($log->status)->toBe('failed')->and($log->error)->toContain('proforma.pdf');

    // Disque revenu : la reprise joint la pièce avec son contenu, sans second bon de commande.
    Storage::disk($disk)->put($key, "%PDF-1.4\n%%EOF");
    PushPurchaseRequestToOdoo::dispatchSync($ids['tenant'], $request['id']);
    expect(odooBodies('purchase.order/create'))->toHaveCount(1);
    $attachment = odooBodies('ir.attachment/create')[0]['vals_list'][0];
    expect($attachment)->toMatchArray(['res_id' => 9004, 'name' => 'proforma.pdf'])->and(base64_decode((string) $attachment['datas'], true))->toStartWith('%PDF-1.4');
    expect(DB::table('odoo_sync_logs')->where('entity_type', 'purchase_request')->where('direction', 'push')->where('status', 'success')->count())->toBe(1);
});

it('le webhook relit un bon de commande annulé : refus et motif visibles par l agent ; coupé, il ignore les achats', function (): void {
    Http::preventStrayRequests();
    $ids = seedCore();
    $d = seedDossierWithQuotedLines($ids);
    purchasesConnection($ids['tenant']);
    $requestId = seedSubmittedRequest($ids, $d, 9002, 'in_approval');
    Http::fake([
        'saha.odoo.com/json/2/purchase.order/read' => Http::response([
            ['id' => 9002, 'name' => 'P00043', 'state' => 'cancel', 'saha_motif_refus' => '<p>Devis fournisseur hors budget</p>'],
        ]),
    ]);
    $url = $this->withToken(tokenFor($ids['user_admin']))->postJson('/api/v1/odoo/webhook-token')->assertCreated()->json('webhook_url');
    $path = parse_url($url, PHP_URL_PATH);
    freshAuth();

    $this->postJson($path, ['_model' => 'purchase.order', '_id' => 9002])->assertAccepted()->assertJson(['status' => 'queued']);
    $row = DB::table('purchase_requests')->where('id', $requestId)->first();
    expect($row->status)->toBe('refused')->and($row->refusal_reason)->toBe('Devis fournisseur hors budget')->and($row->decided_at)->not->toBeNull();
    $notification = DB::table('notifications')->where('event_type', 'purchase_refused')->first();
    expect($notification)->not->toBeNull()->and($notification->body)->toContain('Devis fournisseur hors budget')->and($notification->user_id)->toBe($ids['user_transit_agent']);
    expect(DB::table('odoo_sync_logs')->where('entity_type', 'purchase_request')->where('direction', 'pull')->where('status', 'success')->count())->toBe(1);

    // Un bon de commande inconnu de SILARIS : rien à faire, Odoo n'est pas interrogé. Interrupteur coupé : ignoré.
    $this->postJson($path, ['_model' => 'purchase.order', '_id' => 9999])->assertAccepted()->assertJson(['status' => 'queued']);
    expect(odooBodies('purchase.order/read'))->toHaveCount(1);
    DB::table('odoo_connections')->update(['entity_config' => json_encode(['purchases_to_odoo' => false])]);
    $this->postJson($path, ['_model' => 'purchase.order', '_id' => 9002])->assertAccepted()->assertJson(['status' => 'ignored']);
});

it('odoo:sync relance un envoi perdu et relit les états ; l interrupteur se pilote depuis les paramètres', function (): void {
    Http::preventStrayRequests();
    $ids = seedCore();
    $d = seedDossierWithQuotedLines($ids);
    purchasesConnection($ids['tenant']);
    linkShipmentToOdoo($ids['tenant'], $d['shipment'], 501);
    $lost = seedSubmittedRequest($ids, $d, null);
    $pending = seedSubmittedRequest($ids, $d, 9010);
    Http::fake([
        'saha.odoo.com/json/2/res.users/context_get' => Http::response(['uid' => 12, 'lang' => 'fr_FR']),
        // Pas d'article pour cette nature : repli sur DEBOURS.
        'saha.odoo.com/json/2/product.product/search_read' => Http::response([['id' => 77, 'default_code' => 'DEBOURS']]),
        'saha.odoo.com/json/2/purchase.order/create' => Http::response([9003]),
        'saha.odoo.com/json/2/purchase.order/read' => function ($request) {
            $ids = $request->data()['ids'];

            return Http::response(array_map(fn (int $id) => ['id' => $id, 'name' => 'P00'.$id, 'state' => $id === 9010 ? 'to approve' : 'draft', 'saha_motif_refus' => false], $ids));
        },
        'saha.odoo.com/json/2/ir.attachment/search_count' => Http::response(0),
    ]);

    $this->artisan('odoo:sync')->assertSuccessful()->expectsOutputToContain("demandes d'achat : 1 état(s) mis à jour, 1 envoi(s) relancé(s)");
    $row = DB::table('purchase_requests')->where('id', $lost)->first();
    expect((int) $row->odoo_id)->toBe(9003)->and($row->odoo_name)->toBe('P009003')->and($row->status)->toBe('submitted');
    expect(odooBodies('purchase.order/create')[0]['vals_list'][0]['order_line'][0][2]['product_id'])->toBe(77);
    expect(DB::table('purchase_requests')->where('id', $pending)->value('status'))->toBe('in_approval');
    expect(odooBodies('ir.attachment/create'))->toBeEmpty();

    // Interrupteur : administrateur seulement, visible dans le statut.
    $token = tokenFor($ids['user_admin']);
    $this->withToken($token)->putJson('/api/v1/odoo/purchases', ['enabled' => false])->assertOk()->assertJson(['purchases_to_odoo' => false]);
    $this->withToken($token)->getJson('/api/v1/odoo/status')->assertOk()->assertJson(['purchases_to_odoo' => false]);
    freshAuth();
    $this->withToken(tokenFor($ids['user_transit_agent']))->putJson('/api/v1/odoo/purchases', ['enabled' => true])->assertForbidden();
});

it('refuse de soumettre tant que le dossier n a pas son compte analytique Odoo, et n envoie rien', function (): void {
    Storage::fake(config('filesystems.documents_disk', 'local'));
    Http::fake();
    $ids = seedCore();
    $d = seedDossierWithQuotedLines($ids);
    purchasesConnection($ids['tenant']);
    $token = tokenFor($ids['user_transit_agent']);

    $request = $this->withToken($token)->postJson("/api/v1/shipments/{$d['shipment']}/purchase-requests", [
        'supplier_id' => $d['supplier'], 'quote_line_id' => $d['acconage'], 'label' => 'Acconage', 'amount' => 100_000,
    ])->assertCreated()->json();
    $this->withToken($token)->postJson("/api/v1/purchase-requests/{$request['id']}/proofs", ['document_id' => uploadProof($ids, $d['shipment'], $token)])->assertOk();
    $this->withToken($token)->postJson("/api/v1/purchase-requests/{$request['id']}/submit")
        ->assertUnprocessable()->assertJsonPath('error_code', 'purchase_requests.shipment_without_odoo');
    expect(DB::table('purchase_requests')->where('id', $request['id'])->value('status'))->toBe('draft');
    Http::assertNothingSent();
});
