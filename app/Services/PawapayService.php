<?php

namespace App\Services;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Appels à l'API v2 de pawaPay (dépôts) : https://docs.pawapay.io/v2
 *
 * Seul le résultat lu sur l'API pawaPay fait foi : un message de retour
 * (callback) déclenche une vérification, il n'est jamais cru sur parole.
 */
class PawapayService
{
    public function clesPresentes(): bool
    {
        return filled(config('pawapay.api_token'));
    }

    public function environnement(): string
    {
        return config('pawapay.environment') === 'production' ? 'production' : 'sandbox';
    }

    /** Configuration d'un pays ouvert à pawaPay, ou null. */
    public function pays(string $code): ?array
    {
        $code = strtoupper($code);
        if (! in_array($code, config('pawapay.pays_actifs', []), true)) {
            return null;
        }

        $pays = config("pawapay.pays.{$code}");

        return $pays ? ['code' => $code] + $pays : null;
    }

    /** Moyen de paiement actif d'un pays ouvert, ou null. */
    public function moyen(string $pays, string $moyen): ?array
    {
        $config = $this->pays($pays)['moyens'][strtoupper($moyen)] ?? null;

        return ($config['actif'] ?? false) ? $config : null;
    }

    /**
     * Numéro au format pawaPay : chiffres seuls, indicatif inclus, sans « + »
     * (ex. 22670123456). Null si le numéro ne correspond pas au pays.
     */
    public function numero(string $telephone, array $pays): ?string
    {
        $chiffres = preg_replace('/\D/', '', $telephone);
        $indicatif = $pays['indicatif'];
        $local = str_starts_with($chiffres, $indicatif) && strlen($chiffres) === strlen($indicatif) + $pays['chiffres_locaux']
            ? substr($chiffres, strlen($indicatif))
            : $chiffres;

        if (! preg_match('/^\d{' . (int) $pays['chiffres_locaux'] . '}$/', $local)) {
            return null;
        }

        return $indicatif . $local;
    }

    /**
     * Code pawaPay (provider) à utiliser pour ce numéro : fixe pour le moyen,
     * ou déduit du début du numéro local (Congo : 06 = MTN, 05 = Airtel).
     * Null si le numéro ne correspond à aucun opérateur du moyen.
     */
    public function provider(array $moyen, string $numero, array $pays): ?string
    {
        if (isset($moyen['provider'])) {
            return $moyen['provider'];
        }

        $local = substr($numero, strlen($pays['indicatif']));
        foreach ($moyen['providers_par_prefixe'] ?? [] as $prefixe => $provider) {
            if (str_starts_with($local, (string) $prefixe)) {
                return $provider;
            }
        }

        return null;
    }

    /** Pays étranger dont les numéros peuvent payer un voyage du Congo, ou null. */
    public function paysPayeur(string $code): ?array
    {
        $code = strtoupper($code);
        if (! in_array($code, config('pawapay.pays_payeurs_actifs', []), true)) {
            return null;
        }

        $pays = config("pawapay.pays_payeurs.{$code}");

        return $pays ? ['code' => $code] + $pays : null;
    }

    /** Pays étrangers proposés au client ; vide si pawaPay n'est pas ouvert au Congo. */
    public function listePaysPayeurs(): array
    {
        if (! $this->clesPresentes() || ! $this->moyen('CG', 'PAWAPAY')) {
            return [];
        }

        return collect(config('pawapay.pays_payeurs', []))->keys()
            ->map(fn ($code) => $this->paysPayeur($code))
            ->filter()
            ->map(fn ($p) => [
                'code'       => $p['code'],
                'nom'        => $p['nom'],
                'indicatif'  => '+' . $p['indicatif'],
                'operateurs' => collect($p['operateurs'])
                    ->map(fn ($o, $code) => ['code' => $code, 'nom' => $o['nom'], 'montant_min' => $o['min']])
                    ->values()->all(),
            ])
            ->values()->all();
    }

    /**
     * POST /v2/predict-provider : vérifie le numéro, le met au format pawaPay
     * et en déduit l'opérateur. Null si le numéro n'est pas valable dans ce pays.
     *
     * @return array{numero: string, provider: string}|null
     */
    public function identifierNumero(string $telephone, array $paysPayeur): ?array
    {
        $chiffres = preg_replace('/\D/', '', $telephone);
        if (! str_starts_with($chiffres, $paysPayeur['indicatif'])) {
            $chiffres = $paysPayeur['indicatif'] . $chiffres;
        }

        $r = $this->client()->post('/v2/predict-provider', ['phoneNumber' => $chiffres]);
        if ($r->serverError() || in_array($r->status(), [401, 403, 429], true)) {
            $r->throw();   // panne ou accès refusé : ce n'est pas la faute du numéro
        }

        $brut = $r->json() ?? [];
        if (! $r->successful() || empty($brut['phoneNumber']) || ($brut['country'] ?? null) !== $paysPayeur['iso3']) {
            return null;
        }

        return ['numero' => (string) $brut['phoneNumber'], 'provider' => (string) ($brut['provider'] ?? '')];
    }

    private function client()
    {
        return Http::timeout(30)
            ->baseUrl(config('pawapay.urls.' . $this->environnement()))
            ->withToken((string) config('pawapay.api_token'))
            ->acceptJson();
    }

    /** POST /v2/deposits : demande de paiement au client. */
    public function demanderDepot(string $depositId, int $montant, string $devise, string $numero,
                                  string $provider, ?string $referenceClient = null, array $metadata = []): Response
    {
        return $this->client()->post('/v2/deposits', array_filter([
            'depositId'         => $depositId,
            'payer'             => [
                'type'           => 'MMO',
                'accountDetails' => ['phoneNumber' => $numero, 'provider' => $provider],
            ],
            'amount'            => (string) $montant,
            'currency'          => $devise,
            'customerMessage'   => config('pawapay.message_client', 'Mobembo Line'),
            'clientReferenceId' => $referenceClient,
            'metadata'          => $metadata ?: null,
        ], fn ($v) => $v !== null));
    }

    /**
     * GET /v2/deposits/{depositId} : état du paiement chez pawaPay, et mise
     * à jour du journal paiements_pawapay.
     *
     * @return array{statut: string, brut: ?array, transaction: ?string}
     */
    public function statutDepot(string $depositId): array
    {
        $r = $this->client()->get('/v2/deposits/' . $depositId);
        $brut = $r->json() ?? [];

        if (! $r->successful() || ($brut['status'] ?? null) !== 'FOUND') {
            // Introuvable ou erreur passagère : on n'en conclut rien
            return ['statut' => PaiementService::EN_ATTENTE, 'brut' => $brut, 'transaction' => null];
        }

        $depot = $brut['data'] ?? [];
        $etat = strtoupper((string) ($depot['status'] ?? ''));
        $statut = match ($etat) {
            'COMPLETED' => PaiementService::PAYE,
            'FAILED'    => PaiementService::ECHOUE,
            default     => PaiementService::EN_ATTENTE,   // ACCEPTED, PROCESSING, IN_RECONCILIATION
        };

        DB::table('paiements_pawapay')->where('deposit_id', $depositId)->update([
            'status'                  => $etat ?: 'ACCEPTED',
            'failure_code'            => data_get($depot, 'failureReason.failureCode'),
            'provider_transaction_id' => $depot['providerTransactionId'] ?? null,
            'pawapay_response'        => json_encode($depot),
            'updated_at'              => now(),
        ]);

        return ['statut' => $statut, 'brut' => $depot, 'transaction' => $depot['providerTransactionId'] ?? null];
    }
}
