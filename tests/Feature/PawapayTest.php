<?php

namespace Tests\Feature;

use App\Models\Ticket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Support\DonneesBus;
use Tests\TestCase;

/**
 * Paiements pawaPay des nouveaux pays (POST /api/v2/paiements/initier).
 * L'API pawaPay est simulée (Http::fake) : aucun appel réel.
 * À lancer sur MySQL/MariaDB.
 */
class PawapayTest extends TestCase
{
    use RefreshDatabase, DonneesBus;

    /**
     * Les agences n'ont pas encore de pays (partie multi-pays à venir) : on
     * l'ajoute juste après les migrations, avant la transaction du test,
     * pour pouvoir vendre un voyage au Burkina Faso.
     */
    protected function afterRefreshingDatabase()
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true) && ! Schema::hasColumn('agences', 'pays')) {
            Schema::table('agences', fn ($t) => $t->string('pays', 2)->nullable());
        }
    }

    /** État renvoyé par GET /v2/deposits/{id} simulé */
    private string $etatPawapay = 'ACCEPTED';

    /** Réponse de POST /v2/deposits simulé */
    private array $reponseDepot = ['status' => 'ACCEPTED'];

    /** Réponse de POST /v2/predict-provider simulé : [corps, statut HTTP] */
    private array $reponsePrediction = [
        ['country' => 'BEN', 'provider' => 'MTN_MOMO_BEN', 'phoneNumber' => '2290197000000'], 200,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('À lancer sur MySQL/MariaDB.');
        }

        config([
            'pawapay.api_token'   => 'jeton-de-test',
            'pawapay.environment' => 'sandbox',
            'pawapay.simulation'  => false,
            'pawapay.pays_actifs' => ['CG', 'BF', 'CI'],
            'pawapay.pays_payeurs_actifs' => ['BJ', 'CI', 'CM', 'GA', 'SN'],
        ]);

        Http::fake(function ($requete) {
            $url = $requete->url();
            if ($requete->method() === 'POST' && str_ends_with($url, '/v2/deposits')) {
                return Http::response(['depositId' => $requete->data()['depositId']] + $this->reponseDepot, 200);
            }
            if (str_ends_with($url, '/v2/predict-provider')) {
                return Http::response(...$this->reponsePrediction);
            }
            if (preg_match('#/v2/deposits/([^/]+)$#', $url, $m)) {
                return Http::response(['status' => 'FOUND', 'data' => [
                    'depositId' => $m[1], 'status' => $this->etatPawapay, 'providerTransactionId' => 'PT-123',
                ]], 200);
            }

            return Http::response(null, 404);
        });
    }

    private function departBurkina(): int
    {
        $depart = $this->creerDepart();
        DB::table('agences')->where('id', $depart->agence_id)->update(['pays' => 'BF']);

        return $depart->id;
    }

    private function payer(int $departId, array $surcharge = [])
    {
        return $this->postJson('/api/v2/paiements/initier', array_merge([
            'moyen_paiement'          => 'MOOV_MONEY',
            'pays'                    => 'BF',
            'devise'                  => 'XOF',
            'montant'                 => 7000,
            'telephone'               => '+226 70 12 34 56',
            'planification_voyage_id' => $departId,
            'passagers'               => $this->passagers(1),
        ], $surcharge));
    }

    public function test_la_demande_est_envoyee_a_pawapay_et_tracee_en_base(): void
    {
        $depart = $this->departBurkina();
        Sanctum::actingAs($this->client());

        $ref = $this->payer($depart)
            ->assertOk()
            ->assertJsonPath('statut', 'EN_ATTENTE')
            ->assertJsonPath('devise', 'XOF')
            ->assertJsonPath('simulation', false)
            ->json('reference_id');

        Http::assertSent(function ($requete) use ($ref) {
            if ($requete->method() !== 'POST' || ! str_ends_with($requete->url(), '/v2/deposits')) {
                return false;
            }
            $corps = $requete->data();

            return str_starts_with($requete->url(), 'https://api.sandbox.pawapay.io')
                && $requete->hasHeader('Authorization', 'Bearer jeton-de-test')
                && $corps['depositId'] === $ref
                && $corps['amount'] === '7000'
                && $corps['currency'] === 'XOF'
                && $corps['payer']['type'] === 'MMO'
                && $corps['payer']['accountDetails'] === ['phoneNumber' => '22670123456', 'provider' => 'MOOV_BFA'];
        });

        $ligne = DB::table('paiements_pawapay')->where('deposit_id', $ref)->first();
        $this->assertNotNull($ligne);
        $this->assertSame('ACCEPTED', $ligne->status);
        $this->assertSame('MOOV_BFA', $ligne->provider);
        $this->assertSame('BF', $ligne->country);
        $this->assertSame('XOF', $ligne->currency);
        $this->assertEquals(7000, $ligne->amount);
        $this->assertSame('22670123456', $ligne->payer_msisdn);
        $this->assertSame('sandbox', $ligne->environment);

        $this->assertSame('En_Attente', Ticket::where('reference_paiement', $ref)->value('statut_paiement'));
    }

    public function test_le_callback_confirme_le_paiement_apres_verification_aupres_de_pawapay(): void
    {
        $depart = $this->departBurkina();
        Sanctum::actingAs($this->client());
        $ref = $this->payer($depart)->assertOk()->json('reference_id');

        // pawaPay annonce le paiement ; le serveur revérifie par GET /v2/deposits/{id}
        $this->etatPawapay = 'COMPLETED';
        $this->postJson('/api/paiements/pawapay/callback', ['depositId' => $ref, 'status' => 'COMPLETED'])
            ->assertOk();

        $this->assertSame('Paye', Ticket::where('reference_paiement', $ref)->value('statut_paiement'));
        $ligne = DB::table('paiements_pawapay')->where('deposit_id', $ref)->first();
        $this->assertSame('COMPLETED', $ligne->status);
        $this->assertSame('PT-123', $ligne->provider_transaction_id);

        $this->getJson("/api/paiements/{$ref}/statut")->assertOk()->assertJsonPath('statut', 'PAYE');
    }

    public function test_un_callback_n_est_pas_cru_sur_parole(): void
    {
        $depart = $this->departBurkina();
        Sanctum::actingAs($this->client());
        $ref = $this->payer($depart)->assertOk()->json('reference_id');

        // Le callback prétend « COMPLETED », mais pawaPay dit encore « PROCESSING »
        $this->etatPawapay = 'PROCESSING';
        $this->postJson('/api/paiements/pawapay/callback', ['depositId' => $ref, 'status' => 'COMPLETED'])->assertOk();

        $this->assertSame('En_Attente', Ticket::where('reference_paiement', $ref)->value('statut_paiement'));
    }

    public function test_paiement_echoue_chez_pawapay(): void
    {
        $depart = $this->departBurkina();
        Sanctum::actingAs($this->client());
        $ref = $this->payer($depart)->assertOk()->json('reference_id');

        $this->etatPawapay = 'FAILED';
        $this->getJson("/api/paiements/{$ref}/statut")->assertOk()->assertJsonPath('statut', 'ECHOUE');
        $this->assertSame('FAILED', DB::table('paiements_pawapay')->where('deposit_id', $ref)->value('status'));
    }

    public function test_demande_refusee_par_pawapay_libere_les_places(): void
    {
        $this->reponseDepot = ['status' => 'REJECTED', 'failureReason' => ['failureCode' => 'INVALID_PHONE_NUMBER']];
        $depart = $this->departBurkina();
        Sanctum::actingAs($this->client());

        $this->payer($depart)->assertStatus(422)->assertJsonPath('message', "Ce numéro n'est pas un compte Moov Money valide.");

        $this->assertSame('REJECTED', DB::table('paiements_pawapay')->value('status'));
        $this->assertSame(0, Ticket::whereIn('statut_paiement', ['En_Attente', 'Paye'])->count());
    }

    public function test_refus_sans_appel_a_pawapay(): void
    {
        $depart = $this->departBurkina();
        Sanctum::actingAs($this->client());

        // Devise d'un autre pays : aucune conversion XAF ↔ XOF
        $this->payer($depart, ['devise' => 'XAF'])->assertStatus(422);
        // Moyen pas encore géré par l'application (Orange Burkina : code OTP)
        $this->payer($depart, ['moyen_paiement' => 'ORANGE_MONEY'])->assertStatus(422);
        // Numéro qui n'est pas burkinabè
        $this->payer($depart, ['telephone' => '061234567'])->assertStatus(422);
        // Montant différent du prix du voyage
        $this->payer($depart, ['montant' => 100])->assertStatus(422);

        // Pays non ouvert à pawaPay
        config(['pawapay.pays_actifs' => ['CI']]);
        $this->payer($depart)->assertStatus(422);

        // Voyage d'une agence du Congo (sans pays) : pas vendable au Burkina
        config(['pawapay.pays_actifs' => ['BF']]);
        $this->payer($this->creerDepart()->id)->assertStatus(422);

        Http::assertNotSent(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), '/v2/deposits'));
        $this->assertSame(0, DB::table('paiements_pawapay')->count());
    }

    private function payerCongo(int $departId, string $telephone)
    {
        return $this->payer($departId, [
            'moyen_paiement' => 'PAWAPAY',
            'pays'           => 'CG',
            'devise'         => 'XAF',
            'telephone'      => $telephone,
        ]);
    }

    public function test_congo_l_operateur_est_deduit_du_numero(): void
    {
        Sanctum::actingAs($this->client());

        // 06 = MTN, 05 = Airtel (voyage d'une agence sans pays : Congo)
        $refMtn = $this->payerCongo($this->creerDepart()->id, '+242 06 123 4567')->assertOk()->json('reference_id');
        $refAirtel = $this->payerCongo($this->creerDepart()->id, '051234567')->assertOk()->json('reference_id');

        $this->assertSame('MTN_MOMO_COG', DB::table('paiements_pawapay')->where('deposit_id', $refMtn)->value('provider'));
        $this->assertSame('AIRTEL_COG', DB::table('paiements_pawapay')->where('deposit_id', $refAirtel)->value('provider'));
        $this->assertSame('CG', DB::table('paiements_pawapay')->where('deposit_id', $refMtn)->value('country'));

        Http::assertSent(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), '/v2/deposits')
            && $r->data()['payer']['accountDetails'] === ['phoneNumber' => '242061234567', 'provider' => 'MTN_MOMO_COG']
            && $r->data()['currency'] === 'XAF');
    }

    private function payerDepuisBenin(int $departId, array $surcharge = [])
    {
        return $this->payer($departId, $surcharge + [
            'moyen_paiement' => 'PAWAPAY',
            'pays'           => 'CG',
            'devise'         => 'XAF',
            'pays_payeur'    => 'BJ',
            'telephone'      => '+229 01 97 00 00 00',
        ]);
    }

    public function test_un_numero_du_benin_paie_un_voyage_du_congo(): void
    {
        Sanctum::actingAs($this->client());
        $ref = $this->payerDepuisBenin($this->creerDepart()->id)->assertOk()
            ->assertJsonPath('statut', 'EN_ATTENTE')->json('reference_id');

        // Même montant, dans la devise et chez l'opérateur du payeur
        Http::assertSent(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), '/v2/deposits')
            && $r->data()['payer']['accountDetails'] === ['phoneNumber' => '2290197000000', 'provider' => 'MTN_MOMO_BEN']
            && $r->data()['currency'] === 'XOF' && $r->data()['amount'] === '7000');

        $ligne = DB::table('paiements_pawapay')->where('deposit_id', $ref)->first();
        $this->assertSame('BJ', $ligne->country);
        $this->assertSame('XOF', $ligne->currency);

        $this->etatPawapay = 'COMPLETED';
        $this->postJson('/api/paiements/pawapay/callback', ['depositId' => $ref])->assertOk();
        $this->assertSame('Paye', Ticket::where('reference_paiement', $ref)->value('statut_paiement'));
    }

    public function test_le_client_etranger_peut_corriger_l_operateur(): void
    {
        Sanctum::actingAs($this->client());
        $ref = $this->payerDepuisBenin($this->creerDepart()->id, ['operateur' => 'MOOV_BEN'])->assertOk()->json('reference_id');

        $this->assertSame('MOOV_BEN', DB::table('paiements_pawapay')->where('deposit_id', $ref)->value('provider'));
    }

    public function test_payeur_etranger_refus_sans_depot(): void
    {
        // Plus de demandes que la limite par minute : elle est testée ailleurs
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $depart = $this->creerDepart()->id;
        Sanctum::actingAs($this->client());

        // Pays payeur inconnu, ou fermé
        $this->payerDepuisBenin($depart, ['pays_payeur' => 'KE'])->assertStatus(422);
        config(['pawapay.pays_payeurs_actifs' => ['CI']]);
        $this->payerDepuisBenin($depart)->assertStatus(422);
        config(['pawapay.pays_payeurs_actifs' => ['BJ', 'CM']]);

        // Opérateur d'un autre pays
        $this->payerDepuisBenin($depart, ['operateur' => 'MTN_MOMO_CMR'])->assertStatus(422);
        // Numéro d'un autre pays que celui annoncé
        $this->payerDepuisBenin($depart, ['pays_payeur' => 'CM'])->assertStatus(422);
        // Montant sous le minimum de l'opérateur
        $this->payerDepuisBenin($depart, ['operateur' => 'MOOV_BEN', 'montant' => 1])->assertStatus(422)
            ->assertJsonPath('message', "Moov Money (Bénin) n'accepte pas les paiements de moins de 100 FCFA.");
        // Montant différent du prix du voyage
        $this->payerDepuisBenin($depart, ['montant' => 100])->assertStatus(422);
        // Voyage du Burkina : ses moyens de paiement n'acceptent pas les payeurs étrangers
        $this->payer($this->departBurkina(), ['pays_payeur' => 'BJ'])->assertStatus(422);

        // Numéro invalide, puis pawaPay en panne
        $this->reponsePrediction = [['failureReason' => ['failureCode' => 'INVALID_PHONE_NUMBER']], 400];
        $this->payerDepuisBenin($depart)->assertStatus(422);
        $this->reponsePrediction = [null, 503];
        $this->payerDepuisBenin($depart)->assertStatus(502);

        Http::assertNotSent(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), '/v2/deposits'));
        $this->assertSame(0, DB::table('paiements_pawapay')->count());
    }

    public function test_liste_des_pays_payeurs(): void
    {
        $this->getJson('/api/v2/paiements/pays-payeurs')->assertOk()
            ->assertJsonCount(5, 'pays')
            ->assertJsonPath('pays.0.code', 'BJ')
            ->assertJsonPath('pays.0.indicatif', '+229')
            ->assertJsonPath('pays.0.operateurs.0.code', 'MTN_MOMO_BEN');

        // pawaPay fermé au Congo : rien à proposer
        config(['pawapay.pays_actifs' => []]);
        $this->getJson('/api/v2/paiements/pays-payeurs')->assertOk()->assertJsonCount(0, 'pays');
    }

    public function test_congo_refus_sans_appel_a_pawapay(): void
    {
        $depart = $this->creerDepart()->id;
        Sanctum::actingAs($this->client());

        // Préfixe d'aucun opérateur
        $this->payerCongo($depart, '041234567')->assertStatus(422);
        // Devise du Burkina : aucune conversion
        $this->payer($depart, ['moyen_paiement' => 'PAWAPAY', 'pays' => 'CG', 'devise' => 'XOF', 'telephone' => '061234567'])
            ->assertStatus(422);
        // Voyage du Burkina : pas vendable au Congo
        $this->payerCongo($this->departBurkina(), '061234567')->assertStatus(422);

        Http::assertNotSent(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), '/v2/deposits'));
    }
}
