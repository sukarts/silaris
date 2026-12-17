<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Débouché comptable
    |--------------------------------------------------------------------------
    |
    | Comptabilité vers laquelle reporter les factures validées. « null » : aucune
    | — SILARIS se suffit à lui-même. « odoo » : report via le module OdooSync.
    | D'autres connecteurs (Sage, export FEC) s'ajoutent en implémentant le port
    | AccountingLedger et en s'enregistrant ici.
    |
    */
    'driver' => env('ACCOUNTING_DRIVER', 'null'),

    /*
    | Domaines personnalisés admis pour une base Odoo, en plus des *.odoo.com.
    | Le serveur appelle ces adresses : n'y mettre que le domaine d'un client connu.
    */
    'odoo_extra_hosts' => array_values(array_filter(array_map('trim', explode(',', (string) env('ODOO_EXTRA_HOSTS', 'odoo.sahatransit.com'))))),
];
