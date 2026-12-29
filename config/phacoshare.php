<?php

return [

    // La clé secrète (phs_...), créée sur https://phacoshare.com/dev. Elle reste sur ton serveur.
    'cle' => env('PHACO_CLE'),

    // Pendant une panne de PhacoShare seulement : un invité accepté il y a moins de 10 minutes entre encore.
    // 0 : tout invité attend dehors.
    'secours' => (int) env('PHACO_SECOURS', 10),

    // Ce que doit passer une personne qui n'est pas un invité, sur une route « phacoshare:... ».
    // Mets ['auth', 'verified'] si ton appli exige un email vérifié.
    'connexion' => ['auth'],

    // Les gestes de tes policies qu'un accès ouvre à un invité : « voir » ou « modifier ».
    // delete n'y est pas : seule la personne qui a partagé supprime.
    'gestes' => [
        'view' => 'voir',
        'update' => 'modifier',
    ],

    // L'adresse du gardien dans ton appli, et d'autres sites qui peuvent l'appeler (rarement utile).
    'chemin' => 'phacoshare',
    'origines' => [],

    'api' => env('PHACO_API', 'https://phacoshare.com'),

];
