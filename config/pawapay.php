<?php

return [

    /*
    |--------------------------------------------------------------------------
    | pawaPay : paiements mobile money (API v2)
    |--------------------------------------------------------------------------
    |
    | Congo : pawaPay est un choix EN PLUS de MTN MoMo et Airtel Money en
    | direct (/momo/pay et /airtel/pay), qui restent inchangés.
    | Nouveaux pays (Burkina Faso, Côte d'Ivoire…) : pawaPay seulement.
    |
    | Rien n'est actif tant que :
    |   1. PAWAPAY_API_TOKEN n'est pas renseigné (en production) ;
    |   2. le pays n'est pas listé dans PAWAPAY_PAYS_ACTIFS (ex. « CG,BF,CI »).
    |
    | Hors production, sans clé, le paiement est simulé (mode test), comme
    | pour MTN et Airtel (voir config/paiement.php).
    |
    | URL de retour (callback) à déclarer dans le tableau de bord pawaPay,
    | pour les dépôts (deposits) :
    |   https://mobembo-line.site/api/paiements/pawapay/callback
    |
    */

    'api_token'   => env('PAWAPAY_API_TOKEN', ''),
    'environment' => env('PAWAPAY_ENV', 'sandbox'),   // sandbox | production
    'simulation'  => env('PAWAPAY_SIMULATION', false),

    'urls' => [
        'sandbox'    => 'https://api.sandbox.pawapay.io',
        'production' => 'https://api.pawapay.io',
    ],

    // Pays où pawaPay est ouvert à la vente (codes ISO à 2 lettres)
    'pays_actifs' => array_values(array_filter(array_map(
        'trim',
        explode(',', strtoupper((string) env('PAWAPAY_PAYS_ACTIFS', '')))
    ))),

    // Texte affiché au client par l'opérateur (4 à 22 caractères : lettres,
    // chiffres et espaces uniquement)
    'message_client' => 'Mobembo Line',

    /*
    |--------------------------------------------------------------------------
    | Pays et moyens de paiement
    |--------------------------------------------------------------------------
    |
    | La clé d'un moyen (ORANGE_MONEY, MOOV_MONEY…) est le « moyen_paiement »
    | envoyé par l'application ; « provider » est le code pawaPay.
    | Codes vérifiés sur https://docs.pawapay.io/v2/docs/providers (déc. 2026).
    | Les codes ouverts sur le compte se vérifient avec l'API « active-conf ».
    |
    | « actif » = false : le moyen demande une étape que l'application ne
    | gère pas encore :
    |   - ORANGE_BFA (PREAUTH) : le client doit d'abord obtenir un code
    |     d'autorisation (OTP) par USSD et le saisir dans l'application ;
    |   - WAVE_CIV (REDIRECT_AUTH) : le client doit être redirigé vers une
    |     page Wave pour valider.
    |
    | Mali : aucun opérateur Mali n'apparaît dans la liste pawaPay pour
    | l'instant. À ajouter quand pawaPay le confirme.
    |
    */

    'pays' => [

        // Congo : un seul choix « pawaPay » dans l'application ; l'opérateur
        // est déduit du numéro (06 = MTN, 05 = Airtel). MTN et Airtel en
        // direct (/momo/pay, /airtel/pay) restent disponibles à côté.
        'CG' => [
            'nom'             => 'Congo',
            'devise'          => 'XAF',
            'indicatif'       => '242',
            'chiffres_locaux' => 9,
            'moyens' => [
                'PAWAPAY' => [
                    'nom'                  => 'pawaPay',
                    'actif'                => true,
                    'providers_par_prefixe' => ['06' => 'MTN_MOMO_COG', '05' => 'AIRTEL_COG'],
                ],
            ],
        ],

        'BF' => [
            'nom'             => 'Burkina Faso',
            'devise'          => 'XOF',
            'indicatif'       => '226',
            'chiffres_locaux' => 8,
            'moyens' => [
                'MOOV_MONEY'   => ['provider' => 'MOOV_BFA',   'nom' => 'Moov Money',   'actif' => true],
                'ORANGE_MONEY' => ['provider' => 'ORANGE_BFA', 'nom' => 'Orange Money', 'actif' => false],
            ],
        ],

        'CI' => [
            'nom'             => "Côte d'Ivoire",
            'devise'          => 'XOF',
            'indicatif'       => '225',
            'chiffres_locaux' => 10,
            'moyens' => [
                'ORANGE_MONEY' => ['provider' => 'ORANGE_CIV',   'nom' => 'Orange Money', 'actif' => true],
                'MTN_MOMO'     => ['provider' => 'MTN_MOMO_CIV', 'nom' => 'MTN MoMo',     'actif' => true],
                'MOOV_MONEY'   => ['provider' => 'MOOV_CIV',     'nom' => 'Moov Money',   'actif' => true],
                'WAVE'         => ['provider' => 'WAVE_CIV',     'nom' => 'Wave',         'actif' => false],
            ],
        ],

    ],

];
