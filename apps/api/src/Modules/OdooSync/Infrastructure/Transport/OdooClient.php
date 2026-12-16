<?php

declare(strict_types=1);

namespace Silaris\Modules\OdooSync\Infrastructure\Transport;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Client de l'API externe JSON-2 d'Odoo (19 et suivants) : POST /json/2/<modèle>/<méthode>,
 * clé API en bearer, paramètres nommés (`ids` pour les méthodes d'enregistrement).
 * L'ancienne API /jsonrpc disparaît d'Odoo en ligne à la 21.1.
 */
final class OdooClient
{
    /** Seules les lectures sont retentées : une création rejouée après un délai dépassé ferait un doublon. */
    private const READS = ['search', 'search_read', 'search_count', 'read', 'fields_get', 'context_get'];

    public function __construct(
        private readonly string $baseUrl,
        private readonly string $database,
        private readonly string $apiKey,
    ) {}

    /** @param array<string, mixed> $params */
    public function call(string $model, string $method, array $params = []): mixed
    {
        try {
            $response = Http::timeout(30)
                ->retry(in_array($method, self::READS, true) ? 3 : 1, 1000, fn (?Throwable $e): bool => $e instanceof ConnectionException
                    || ($e instanceof RequestException && $e->response->serverError()), throw: false)
                // N'importe qui peut ouvrir une base *.odoo.com et y poser une redirection vers une
                // adresse interne : on ne suit jamais de redirection.
                ->withoutRedirecting()
                ->withToken($this->apiKey, 'bearer')
                ->withHeaders(['X-Odoo-Database' => $this->database])
                ->withUserAgent('SILARIS')
                // Contexte français : messages d'erreur Odoo lisibles tels quels dans SILARIS.
                ->post("{$this->baseUrl}/json/2/{$model}/{$method}", ['context' => ['lang' => 'fr_FR']] + $params);
        } catch (ConnectionException $e) {
            throw new OdooUnavailable('Odoo injoignable : '.$e->getMessage());
        }

        if ($response->successful()) {
            return $response->json();
        }

        $message = $response->json('message') ?? "Odoo HTTP {$response->status()}";
        // Clé refusée ou expirée, serveur en panne : la liaison est coupée. Le reste (droits,
        // enregistrement absent, validation) est une erreur métier qu'il est vain de retenter.
        if ($response->status() === 401 || $response->serverError()) {
            throw new OdooUnavailable($message);
        }

        throw new OdooRequestFailed($message);
    }

    /** @param array<string, mixed> $vals */
    public function create(string $model, array $vals): int
    {
        $ids = $this->call($model, 'create', ['vals_list' => [$vals]]);

        return (int) $ids[0];
    }

    /** @param array<string, mixed> $vals */
    public function write(string $model, int $id, array $vals): void
    {
        $this->call($model, 'write', ['ids' => [$id], 'vals' => $vals]);
    }

    public function healthcheck(): bool
    {
        try {
            // Valide la clé : renvoie le contexte de l'utilisateur qui la porte.
            $this->call('res.users', 'context_get');

            return true;
        } catch (OdooUnavailable|OdooRequestFailed) {
            return false;
        }
    }
}
