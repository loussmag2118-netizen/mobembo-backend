<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ReservationImpossibleException;
use App\Http\Controllers\Controller;
use App\Models\Agence;
use App\Models\PlanificationVoyage;
use App\Models\Ticket;
use App\Services\PaiementService;
use App\Services\PawapayService;
use App\Services\ReservationService;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Billets de bus des nouveaux pays, payés via pawaPay (API v2).
 *
 * POST /api/v2/paiements/initier : même déroulé et même réponse que
 * /momo/pay (réservation temporaire, demande de paiement, confirmation par
 * pawaPay). Le suivi se fait par GET /api/paiements/{reference}/statut.
 *
 * Le Congo n'est pas concerné : il reste sur MTN / Airtel en direct.
 */
class PaiementPawapayController extends Controller
{
    public function __construct(
        private ReservationService $reservations,
        private PaiementService $paiements,
        private PawapayService $pawapay,
    ) {
    }

    // GET /api/v2/paiements/pays-payeurs
    public function paysPayeurs(): JsonResponse
    {
        return response()->json(['success' => true, 'pays' => $this->pawapay->listePaysPayeurs()]);
    }

    // POST /api/v2/paiements/initier
    public function initier(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'moyen_paiement'          => 'required|string|max:30',
            'pays'                    => 'required|string|size:2',
            // Client étranger : pays de son numéro, et opérateur s'il le choisit lui-même
            'pays_payeur'             => 'nullable|string|size:2',
            'operateur'               => 'nullable|string|max:30',
            'devise'                  => 'required|string|size:3',
            'montant'                 => 'required|integer|min:1',
            'telephone'               => 'required|string|max:20',
            'planification_voyage_id' => 'required|integer|exists:planification_voyages,id',
            'passagers'               => 'required|array|min:1|max:10',
            'passagers.*.nom'         => 'required|string|max:150',
            'passagers.*.prenom'      => 'nullable|string|max:150',
            'passagers.*.telephone'   => 'nullable|string|max:30',
            'passagers.*.categorie'   => 'nullable|in:Adulte,Enfant',
            'passagers.*.age'         => 'nullable|integer|min:0|max:17',
            'passagers.*.siege'       => 'nullable|integer|min:1|max:200',
            'passagers.*.bebe'        => 'nullable|array',
            'passagers.*.bebe.nom'    => 'required_with:passagers.*.bebe|string|max:150',
            'passagers.*.bebe.prenom' => 'nullable|string|max:150',
            'passagers.*.bebe.age'    => 'required_with:passagers.*.bebe|integer|min:0|max:3',
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422);
        }

        $codePays = strtoupper($request->pays);
        $pays = $this->pawapay->pays($codePays);
        $moyen = $this->pawapay->moyen($codePays, $request->moyen_paiement);
        if (! $pays || ! $moyen) {
            return response()->json(['message' => "Ce moyen de paiement n'est pas encore disponible dans ce pays."], 422);
        }

        // Aucune conversion XAF ↔ XOF : la devise doit être celle du pays de vente
        if (strtoupper($request->devise) !== $pays['devise']) {
            return response()->json(['message' => "La devise doit être {$pays['devise']} pour un paiement {$pays['nom']}."], 422);
        }

        $codePayeur = strtoupper((string) ($request->pays_payeur ?: $codePays));
        $etranger = $codePayeur !== $codePays;

        $numero = $etranger ? null : $this->pawapay->numero($request->telephone, $pays);
        if (! $etranger && ! $numero) {
            return response()->json([
                'message' => "Numéro invalide pour {$pays['nom']} : {$pays['chiffres_locaux']} chiffres, avec ou sans +{$pays['indicatif']}.",
            ], 422);
        }

        // Opérateur pawaPay : fixe, ou déduit du numéro (Congo : 06 MTN, 05 Airtel)
        $moyen['provider'] = $etranger ? null : $this->pawapay->provider($moyen, $numero, $pays);
        if (! $etranger && ! $moyen['provider']) {
            return response()->json(['message' => "Ce numéro ne correspond à aucun opérateur {$moyen['nom']} au {$pays['nom']}."], 422);
        }

        // Le voyage doit être vendu dans ce pays (agences sans pays : Congo)
        $voyage = PlanificationVoyage::findOrFail($request->planification_voyage_id);
        $paysVoyage = strtoupper((string) (Agence::find($voyage->agence_id)?->pays ?: 'CG'));
        if ($paysVoyage !== $codePays) {
            return response()->json(['message' => "Ce voyage n'est pas vendu au {$pays['nom']}."], 422);
        }

        // Numéro étranger : dépôt dans le pays et la devise du payeur, même montant
        // (1 XAF = 1 XOF). Le voyage, lui, reste vendu dans $codePays.
        if ($etranger) {
            $resultat = $this->payeurEtranger($request, $codePayeur, $moyen);
            if ($resultat instanceof JsonResponse) {
                return $resultat;
            }
            [$pays, $moyen, $numero] = $resultat;
        }

        // ---- Idempotence : la même demande renvoyée ne crée pas un second paiement
        $cle = $request->header('Idempotency-Key') ?: $request->input('cle_idempotence');
        $cleCache = $cle ? 'paiement:idem:' . ($request->user()?->id ?? 'invite') . ':' . sha1($cle) : null;
        $duree = now()->addMinutes((int) config('paiement.idempotence_minutes', 30));
        if ($cleCache && ! Cache::add($cleCache, 'EN_COURS', $duree)) {
            $existante = Cache::get($cleCache);

            return $existante && $existante !== 'EN_COURS'
                ? response()->json(['message' => 'Paiement déjà enregistré.', 'reference_id' => $existante, 'statut' => PaiementService::EN_ATTENTE, 'status' => 'PENDING', 'success' => true])
                : response()->json(['message' => 'Un paiement est déjà en cours pour cette demande.'], 409);
        }

        try {
            $reponse = $this->traiter($request, $voyage, $pays, $moyen, $numero);
        } catch (\Throwable $e) {
            if ($cleCache) {
                Cache::forget($cleCache);
            }
            throw $e;
        }

        if ($cleCache) {
            $reference = $reponse->getData(true)['reference_id'] ?? null;
            $reference ? Cache::put($cleCache, $reference, $duree) : Cache::forget($cleCache);
        }

        return $reponse;
    }

    /** @return JsonResponse|array{0: array, 1: array, 2: string} refus, ou [pays du payeur, moyen, numéro] */
    private function payeurEtranger(Request $request, string $codePayeur, array $moyen): JsonResponse|array
    {
        $refus = fn (string $message, int $http = 422) => response()->json(['message' => $message], $http);

        $payeur = ($moyen['payeurs_etrangers'] ?? false) ? $this->pawapay->paysPayeur($codePayeur) : null;
        if (! $payeur) {
            return $refus("Le paiement depuis ce pays n'est pas encore disponible.");
        }

        try {
            $identite = $this->pawapay->identifierNumero($request->telephone, $payeur);
        } catch (\Throwable $e) {
            Log::error('Vérification de numéro pawaPay : ' . $e->getMessage());

            return $refus('Le service de paiement ne répond pas. Réessayez.', 502);
        }
        if (! $identite) {
            return $refus("Numéro invalide pour {$payeur['nom']} (+{$payeur['indicatif']}).");
        }

        // Le choix du client l'emporte : un numéro porté peut avoir changé d'opérateur
        $provider = strtoupper((string) ($request->operateur ?: $identite['provider']));
        $operateur = $payeur['operateurs'][$provider] ?? null;
        if (! $operateur) {
            $noms = implode(', ', array_column($payeur['operateurs'], 'nom'));

            return $refus("Cet opérateur n'est pas accepté pour {$payeur['nom']}. Utilisez un numéro {$noms}.");
        }
        if ((int) $request->montant < $operateur['min']) {
            return $refus("{$operateur['nom']} ({$payeur['nom']}) n'accepte pas les paiements de moins de {$operateur['min']} FCFA.");
        }

        return [$payeur, ['nom' => $operateur['nom'], 'provider' => $provider], $identite['numero']];
    }

    private function traiter(Request $request, PlanificationVoyage $voyage, array $pays, array $moyen, string $numero): JsonResponse
    {
        $passagers = $request->input('passagers', []);
        $montant   = (int) $request->montant;
        $operateur = PaiementService::PAWAPAY;

        try {
            // Le serveur recalcule le montant : celui du téléphone n'est pas cru
            $this->reservations->verifierMontant($voyage, $passagers, $montant);

            // ---------------- MODE TEST (jamais en production sans PAIEMENT_MODE_TEST)
            if ($this->paiements->modeTest($operateur)) {
                $reference = 'PAWAPAY-SIM-' . strtoupper(Str::random(10));
                $tickets = $this->reservations->reserver(
                    $voyage->id, $passagers, $operateur, $reference, $numero,
                    payeImmediatement: true, utilisateurId: $request->user()?->id,
                );
                $this->tracer($voyage, $tickets->first()?->id, $reference, $moyen, $pays, $montant, $numero, 'COMPLETED', null, true);
                Audit::log('paiement.test', $tickets->first(), ['reference' => $reference, 'montant' => $montant, 'devise' => $pays['devise']]);

                return response()->json([
                    'success'      => true,
                    'message'      => 'Paiement de TEST validé (aucun débit réel).',
                    'reference_id' => $reference,
                    'status'       => 'PAID',
                    'statut'       => PaiementService::PAYE,
                    'simulation'   => true,
                    'devise'       => $pays['devise'],
                    'tickets'      => $this->reservations->presenterTickets($tickets),
                ]);
            }

            // ---------------- MODE RÉEL : places bloquées AVANT la demande de paiement
            $reference = (string) Str::uuid();   // depositId pawaPay (UUID v4)
            $tickets = $this->reservations->reserver(
                $voyage->id, $passagers, $operateur, $reference, $numero,
                payeImmediatement: false, utilisateurId: $request->user()?->id,
            );
        } catch (ReservationImpossibleException $e) {
            return response()->json(['message' => $e->getMessage()], $e->statutHttp());
        }

        try {
            $reponse = $this->pawapay->demanderDepot(
                $reference, $montant, $pays['devise'], $numero, $moyen['provider'],
                $tickets->first()?->reference_ticket,
                [['planification_voyage_id' => (string) $voyage->id]],
            );
        } catch (\Throwable $e) {
            Log::error('Demande de paiement pawaPay : ' . $e->getMessage());
            $this->reservations->liberer($reference);

            return response()->json(['message' => "Le service {$moyen['nom']} ne répond pas. Réessayez."], 502);
        }

        $brut = $reponse->json() ?? [];
        $accepte = $reponse->successful() && in_array($brut['status'] ?? null, ['ACCEPTED', 'DUPLICATE_IGNORED'], true);

        $this->tracer($voyage, $tickets->first()?->id, $reference, $moyen, $pays, $montant, $numero,
            $accepte ? 'ACCEPTED' : 'REJECTED', $brut, false, data_get($brut, 'failureReason.failureCode'));

        if (! $accepte) {
            $this->reservations->liberer($reference);
            Audit::log('paiement.refuse_initiation', $tickets->first(), [
                'reference' => $reference, 'http' => $reponse->status(), 'code' => data_get($brut, 'failureReason.failureCode'),
            ]);

            return response()->json([
                'message' => $this->messageRefus(data_get($brut, 'failureReason.failureCode'), $moyen['nom']),
            ], $reponse->status() >= 500 ? 502 : 422);
        }

        Audit::log('paiement.initie', $tickets->first(), [
            'reference' => $reference, 'operateur' => $moyen['provider'], 'montant' => $montant, 'devise' => $pays['devise'],
        ]);

        return response()->json([
            'success'      => true,
            'message'      => "Demande {$moyen['nom']} envoyée. Validez le paiement sur votre téléphone.",
            'reference_id' => $reference,
            'status'       => 'PENDING',
            'statut'       => PaiementService::EN_ATTENTE,
            'simulation'   => false,
            'devise'       => $pays['devise'],
            'expire_le'    => $tickets->first()?->expire_le?->toIso8601String(),
            'tickets'      => $this->reservations->presenterTickets($tickets),
        ]);
    }

    // POST /api/paiements/pawapay/callback — appelé par pawaPay (URL déclarée dans son tableau de bord)
    public function callback(Request $request): JsonResponse
    {
        // Le contenu n'est pas cru sur parole : on interroge l'API pawaPay (actualiser)
        $reference = (string) ($request->input('depositId') ?? $request->input('data.depositId') ?? '');

        if ($reference !== '' && Ticket::where('reference_paiement', $reference)->where('mode_paiement', PaiementService::PAWAPAY)->exists()) {
            $this->paiements->actualiser($reference);
        } else {
            Log::warning('Callback pawaPay sans référence connue', ['depositId' => $reference]);
        }

        return response()->json(['recu' => true]);
    }

    // ------------------------------------------------------------------

    private function messageRefus(?string $code, string $nomMoyen): string
    {
        return match ($code) {
            'INVALID_PHONE_NUMBER'             => "Ce numéro n'est pas un compte {$nomMoyen} valide.",
            'AMOUNT_OUT_OF_BOUNDS'             => "Ce montant n'est pas accepté par {$nomMoyen}.",
            'PROVIDER_TEMPORARILY_UNAVAILABLE' => "{$nomMoyen} est momentanément indisponible. Réessayez plus tard.",
            default                            => "Le paiement {$nomMoyen} n'a pas pu être lancé. Vérifiez le numéro et réessayez.",
        };
    }

    private function tracer(PlanificationVoyage $voyage, ?int $ticketId, string $reference, array $moyen, array $pays,
                            int $montant, string $numero, string $statut, ?array $reponse, bool $simulation,
                            ?string $codeEchec = null): void
    {
        DB::table('paiements_pawapay')->insert([
            'agence_id'        => $voyage->agence_id,
            'ticket_id'        => $ticketId,
            'deposit_id'       => $reference,
            'provider'         => $moyen['provider'],
            'country'          => $pays['code'],
            'amount'           => $montant,
            'currency'         => $pays['devise'],
            'payer_msisdn'     => $numero,
            'status'           => $statut,
            'failure_code'     => $codeEchec,
            'pawapay_response' => $reponse ? json_encode($reponse) : null,
            'environment'      => $this->pawapay->environnement(),
            'simulation'       => $simulation,
            'created_at'       => now(),
            'updated_at'       => now(),
        ]);
    }
}
