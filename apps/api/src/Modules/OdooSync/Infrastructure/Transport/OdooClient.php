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

    /** @var list<string>|null Entrées CURLOPT_RESOLVE du domaine, une fois vérifié. */
    private ?array $pinned = null;

    /** @param array<string, mixed> $params */
    public function call(string $model, string $method, array $params = [], int $timeout = 30): mixed
    {
        $pinned = $this->pinPublicHost();

        try {
            $response = Http::timeout($timeout)
                ->when($pinned !== [], fn ($http) => $http->withOptions(['curl' => [CURLOPT_RESOLVE => $pinned]]))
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

    /**
     * Un domaine client (odoo.sahatransit.com…) suit le DNS du client, pas celui d'Odoo : il ne doit
     * jamais mener à une adresse interne. Résolu une fois, contrôlé, puis imposé à cURL, pour qu'un DNS
     * modifié entre le contrôle et l'appel ne serve à rien. IPv4 seulement : un domaine sans adresse
     * IPv4 est refusé. Les *.odoo.com, dont Odoo tient le DNS, passent tels quels.
     *
     * @return list<string>
     */
    private function pinPublicHost(): array
    {
        $host = (string) parse_url($this->baseUrl, PHP_URL_HOST);
        if ($this->pinned !== null || str_ends_with($host, '.odoo.com')) {
            return $this->pinned ??= [];
        }

        $ips = gethostbynamel($host) ?: throw new OdooUnavailable("Odoo injoignable : {$host} ne se résout pas.");
        foreach ($ips as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                throw new OdooUnavailable("Adresse Odoo refusée : {$host} mène à une adresse interne.");
            }
        }

        $port = parse_url($this->baseUrl, PHP_URL_PORT) ?? 443;

        return $this->pinned = ["{$host}:{$port}:".implode(',', $ips)];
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
