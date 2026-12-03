<?php
// Réglages des corrections automatiques des fiches avocat-montreal.ca.
// À copier sous le nom « reglages.php » à côté de verification-fiches.php (hors de public_html), puis compléter.
return [
    // Jeton GitHub en LECTURE SEULE sur le dépôt lumenjuris-site (« Contents : Read-only »).
    // Si avocat-montreal.ca est sur le même compte o2switch que lumenjuris.com, reprenez simplement
    // le jeton déjà présent dans /home/<compte>/publication-lumenjuris/reglages.php.
    'jeton_github' => 'COLLER_LE_JETON_ICI',

    // Laisser vide sauf si le script ne trouve pas WordPress tout seul
    // (exemple : '/home/dxin1098/avocat-montreal.ca').
    'wordpress' => '',

    // true = le serveur raconte dans journal.txt ce qu'il ferait, sans rien modifier.
    // Mettre false une fois rassuré.
    'essai' => false,
];
