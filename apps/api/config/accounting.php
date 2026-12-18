<?php

declare(strict_types=1);

return [
    /*
    | Domaines personnalisés admis pour une base Odoo, en plus des *.odoo.com.
    | Le serveur appelle ces adresses : n'y mettre que le domaine d'un client connu.
    */
    'odoo_extra_hosts' => array_values(array_filter(array_map('trim', explode(',', (string) env('ODOO_EXTRA_HOSTS', 'odoo.sahatransit.com'))))),
];
