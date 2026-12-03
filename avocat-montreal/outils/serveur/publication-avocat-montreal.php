<?php
/**
 * Publication des fiches de l'annuaire avocat-montreal.ca par le serveur (même technique que Lumen Juris).
 *
 * La routine cloud ne touche jamais au site : elle écrit chaque jour un « ordre » (liste de fiches)
 * dans avocat-montreal/ordres/ sur GitHub. Ce script, lancé par une tâche programmée du cPanel,
 * récupère les ordres et crée les fiches Directorist directement dans WordPress, sans passer par
 * Internet (donc sans la protection anti-robots de l'hébergeur).
 *
 * Il ne fait QUE créer des fiches (type at_biz_dir). Il ne modifie ni ne supprime jamais une fiche,
 * une page, un réglage ou un utilisateur existant. Avant de créer une fiche, il vérifie dans la base
 * qu'aucune fiche n'a déjà le même téléphone, le même nom ou la même adresse ; sinon il la saute.
 *
 * Installation : voir INSTALLATION.md (dossier hors de public_html + reglages.php + tâche cron).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

$DIR = __DIR__;
$REGLAGES = array_merge([
    'jeton_github'   => '',
    'depot'          => 'geoseohat/lumenjuris-site',
    'branche'        => 'claude/avocat-montreal',
    'dossier_ordres' => 'avocat-montreal/ordres',
    'site'           => 'avocat-montreal.ca',
    'wordpress'      => '',   // dossier contenant wp-load.php (vide = recherche automatique)
    'utilisateur_wp' => '',   // identifiant WordPress auteur des fiches (vide = premier administrateur)
    'essais_max'     => 3,
    'fiches_max'     => 25,   // garde-fou : fiches au plus par ordre
], is_file("$DIR/reglages.php") ? (array) require "$DIR/reglages.php" : []);

function journal($message)
{
    echo '[' . date('Y-m-d H:i:s') . '] ' . $message . "\n";
}

$verrou = fopen("$DIR/.verrou", 'c');
if (!$verrou || !flock($verrou, LOCK_EX | LOCK_NB)) {
    exit;
}

function github($chemin, $brut = false)
{
    global $REGLAGES;
    if (!empty($REGLAGES['depot_local'])) {  // essais : copie locale du dépôt au lieu de GitHub
        $p = $REGLAGES['depot_local'] . '/' . $chemin;
        if (is_dir($p)) {
            return array_map(function ($n) use ($chemin) {
                return ['type' => 'file', 'name' => $n, 'path' => "$chemin/$n"];
            }, array_values(array_diff(scandir($p), ['.', '..'])));
        }
        return is_file($p) ? ($brut ? file_get_contents($p) : json_decode(file_get_contents($p), true)) : null;
    }
    $url = 'https://api.github.com/repos/' . $REGLAGES['depot'] . '/contents/'
        . implode('/', array_map('rawurlencode', explode('/', $chemin)))
        . '?ref=' . rawurlencode($REGLAGES['branche']);
    $entetes = [
        'User-Agent: avocat-montreal-publication',
        'Accept: ' . ($brut ? 'application/vnd.github.raw' : 'application/vnd.github+json'),
        'X-GitHub-Api-Version: 2022-11-28',
    ];
    if ($REGLAGES['jeton_github'] !== '') {
        $entetes[] = 'Authorization: Bearer ' . $REGLAGES['jeton_github'];
    }
    $c = curl_init($url);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $entetes,
        CURLOPT_TIMEOUT => 120, CURLOPT_FOLLOWLOCATION => true]);
    $corps = curl_exec($c);
    $code = curl_getinfo($c, CURLINFO_HTTP_CODE);
    $erreur = curl_error($c);
    curl_close($c);
    if ($code === 404) {
        return null;
    }
    if ($corps === false || $code !== 200) {
        throw new RuntimeException("GitHub $chemin : HTTP $code $erreur " . substr((string) $corps, 0, 200));
    }
    return $brut ? $corps : json_decode($corps, true);
}

// --- État local : ordres déjà traités et résultat de chaque fiche
$FICHIER_ETAT = "$DIR/etat-serveur.json";
$etat = is_file($FICHIER_ETAT) ? json_decode(file_get_contents($FICHIER_ETAT), true) : null;
if (!is_array($etat)) {
    $etat = ['ordres' => []];
}

function enregistrer_etat()
{
    global $etat, $FICHIER_ETAT;
    $etat['maj'] = date('c');
    file_put_contents($FICHIER_ETAT, json_encode($etat, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    // Copie publique lue par la routine (aucun secret : numéros, adresses de fiches publiques, compteurs).
    if (function_exists('wp_upload_dir')) {
        $dossier = wp_upload_dir()['basedir'] . '/avocat-montreal-publication';
        if (!is_dir($dossier)) {
            mkdir($dossier, 0755, true);
            file_put_contents("$dossier/index.html", '');
        }
        file_put_contents("$dossier/resultats.json",
            json_encode($etat, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}

// --- Ordres à traiter
try {
    $liste = github($REGLAGES['dossier_ordres']);
} catch (Exception $e) {
    journal('ERREUR lecture GitHub : ' . $e->getMessage());
    file_put_contents("$DIR/dernier-passage.txt", date('Y-m-d H:i:s') . ' ERREUR GitHub : ' . $e->getMessage() . "\n");
    exit(1);
}
$a_faire = [];
foreach ((array) $liste as $f) {
    if (($f['type'] ?? '') !== 'file' || substr($f['name'], -5) !== '.json') {
        continue;
    }
    $id_ordre = substr($f['name'], 0, -5);
    $e = $etat['ordres'][$id_ordre] ?? [];
    if (($e['statut'] ?? '') === 'fait' || ($e['essais'] ?? 0) >= $REGLAGES['essais_max']) {
        continue;
    }
    $a_faire[$id_ordre] = $f['path'];
}
ksort($a_faire);
file_put_contents("$DIR/dernier-passage.txt", date('Y-m-d H:i:s') . ' OK : GitHub lisible, '
    . count($a_faire) . " ordre(s) à traiter\n");
$releve_du_jour = ($etat['taxonomies']['date'] ?? '') !== date('Y-m-d');
if (!$a_faire && !$releve_du_jour) {
    exit;  // rien de nouveau : WordPress n'est même pas chargé
}

// --- Chargement de WordPress
$dossier_wp = $REGLAGES['wordpress'];
if ($dossier_wp === '') {
    $maison = dirname($DIR);
    foreach (["$maison/" . preg_replace('/^www\./', '', $REGLAGES['site']), "$maison/www." . preg_replace('/^www\./', '', $REGLAGES['site']),
              "$maison/public_html", "$maison/www"] as $d) {
        if (is_file("$d/wp-load.php")) {
            $dossier_wp = $d;
            break;
        }
    }
}
if ($dossier_wp === '' || !is_file("$dossier_wp/wp-load.php")) {
    journal("ERREUR : wp-load.php introuvable. Indiquez le dossier de WordPress dans reglages.php ('wordpress').");
    exit(1);
}
$_SERVER['HTTP_HOST'] = $_SERVER['SERVER_NAME'] = $REGLAGES['site'];
$_SERVER['HTTPS'] = 'on';
$_SERVER['SERVER_PORT'] = 443;
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
define('WP_DISABLE_FATAL_ERROR_HANDLER', true);
ini_set('display_errors', '0');
register_shutdown_function(function () {
    $err = error_get_last();
    if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
        journal("ERREUR PHP : {$err['message']} (fichier {$err['file']}, ligne {$err['line']})");
    }
});
journal("chargement de WordPress : $dossier_wp (PHP " . PHP_VERSION . ')');
require "$dossier_wp/wp-load.php";

// Sécurité : ne jamais écrire dans un autre site que celui prévu.
$hote = parse_url(home_url(), PHP_URL_HOST);
if (preg_replace('/^www\./', '', (string) $hote) !== preg_replace('/^www\./', '', $REGLAGES['site'])) {
    journal("ERREUR : le WordPress trouvé ($dossier_wp) est celui de $hote, pas de {$REGLAGES['site']}. "
        . "Indiquez le bon dossier dans reglages.php ('wordpress').");
    exit(1);
}
if (!post_type_exists('at_biz_dir') || !taxonomy_exists('at_biz_dir-category') || !taxonomy_exists('at_biz_dir-location')) {
    journal('ERREUR : le plugin Directorist (type at_biz_dir) n\'est pas actif sur ce WordPress.');
    exit(1);
}
journal("WordPress de $hote ($dossier_wp)");

if ($REGLAGES['utilisateur_wp'] !== '') {
    $utilisateur = get_user_by('login', $REGLAGES['utilisateur_wp']);
} else {
    $admins = get_users(['role' => 'administrator', 'number' => 1, 'orderby' => 'ID', 'order' => 'ASC']);
    $utilisateur = $admins ? $admins[0] : false;
}
if (!$utilisateur || !user_can($utilisateur, 'edit_posts')) {
    journal('ERREUR : utilisateur WordPress introuvable ou sans droits (réglage utilisateur_wp).');
    exit(1);
}
wp_set_current_user($utilisateur->ID);

// --- Outils de comparaison
function normaliser($texte)
{
    $t = remove_accents(html_entity_decode(wp_strip_all_tags((string) $texte), ENT_QUOTES, 'UTF-8'));
    $t = strtolower($t);
    $t = str_replace(['’', "'"], ' ', $t);
    $t = preg_replace('/[^a-z0-9]+/', ' ', $t);
    // Mots qui ne distinguent pas deux cabinets.
    $t = preg_replace('/\b(s ?e ?n ?c ?r ?l|s ?e ?n ?c|s ?r ?l|l ?l ?p|inc|ltee|limitee|avocats?|avocates?|notaires?|cabinet|me|et|associes?|associees?|les|le|la|du|de|des|d)\b/', ' ', $t);
    return trim(preg_replace('/\s+/', ' ', $t));
}

function chiffres_tel($tel)
{
    $c = preg_replace('/\D+/', '', (string) $tel);
    if (strlen($c) === 11 && $c[0] === '1') {
        $c = substr($c, 1);
    }
    return strlen($c) === 10 ? $c : '';
}

function normaliser_adresse($adresse)
{
    $t = normaliser($adresse);
    $t = preg_replace('/\b(bureau|suite|local|porte|rue|boulevard|boul|bd|avenue|av|chemin|ch|route|rte|quebec|qc|ontario|on|canada)\b/', ' ', $t);
    return trim(preg_replace('/\s+/', ' ', $t));
}

// Index des fiches existantes (tous statuts sauf corbeille), construit une fois par passage.
function index_existant()
{
    global $wpdb;
    $lignes = $wpdb->get_results(
        "SELECT p.ID, p.post_title,
                MAX(CASE WHEN m.meta_key = '_phone' THEN m.meta_value END) AS tel,
                MAX(CASE WHEN m.meta_key = '_phone2' THEN m.meta_value END) AS tel2,
                MAX(CASE WHEN m.meta_key = '_address' THEN m.meta_value END) AS adresse
         FROM {$wpdb->posts} p
         LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key IN ('_phone', '_phone2', '_address')
         WHERE p.post_type = 'at_biz_dir' AND p.post_status NOT IN ('trash', 'auto-draft')
         GROUP BY p.ID");
    $index = ['nom' => [], 'tel' => [], 'adresse' => []];
    foreach ($lignes as $l) {
        $n = normaliser($l->post_title);
        if ($n !== '') {
            $index['nom'][$n] = (int) $l->ID;
        }
        foreach ([$l->tel, $l->tel2] as $t) {
            $c = chiffres_tel($t);
            if ($c !== '') {
                $index['tel'][$c] = (int) $l->ID;
            }
        }
        $a = normaliser_adresse($l->adresse);
        if (strlen($a) >= 8) {
            $index['adresse'][$a] = (int) $l->ID;
        }
    }
    return $index;
}

function chercher_doublon($fiche, $index)
{
    $c = chiffres_tel($fiche['telephone'] ?? '');
    if ($c !== '' && isset($index['tel'][$c])) {
        return [$index['tel'][$c], 'même téléphone'];
    }
    $n = normaliser($fiche['titre'] ?? '');
    if ($n !== '' && isset($index['nom'][$n])) {
        return [$index['nom'][$n], 'même nom'];
    }
    $a = normaliser_adresse($fiche['adresse'] ?? '');
    if (strlen($a) >= 8 && isset($index['adresse'][$a])) {
        return [$index['adresse'][$a], 'même adresse'];
    }
    return null;
}

// Termes existants (jamais créés par ce script), comparés sans accents ni « Avocat en ».
function trouver_terme($nom, $taxonomie)
{
    static $cache = [];
    if (!isset($cache[$taxonomie])) {
        $cache[$taxonomie] = [];
        foreach ((array) get_terms(['taxonomy' => $taxonomie, 'hide_empty' => false]) as $t) {
            if (!is_object($t)) {
                continue;
            }
            $cle = normaliser(preg_replace('/^avocats? en /i', '', remove_accents($t->name)));
            $cache[$taxonomie][$cle] = $cache[$taxonomie][$cle] ?? (int) $t->term_id;
            $cache[$taxonomie][normaliser($t->slug)] = $cache[$taxonomie][normaliser($t->slug)] ?? (int) $t->term_id;
        }
    }
    $cle = normaliser(preg_replace('/^avocats? en /i', '', remove_accents((string) $nom)));
    return $cache[$taxonomie][$cle] ?? null;
}

function type_annuaire()
{
    $t = get_term_by('slug', 'general', 'atbdp_listing_types');
    if (!$t) {
        $tous = get_terms(['taxonomy' => 'atbdp_listing_types', 'hide_empty' => false, 'number' => 1]);
        $t = $tous && !is_wp_error($tous) ? $tous[0] : null;
    }
    return $t ? (int) $t->term_id : 72;
}

function creer_fiche($fiche)
{
    foreach (['titre', 'description_html', 'adresse', 'telephone', 'lieu'] as $k) {
        if (trim((string) ($fiche[$k] ?? '')) === '') {
            throw new RuntimeException("champ « $k » vide");
        }
    }
    $categories = [];
    $inconnues = [];
    foreach ((array) ($fiche['categories'] ?? []) as $nom) {
        $id = trouver_terme($nom, 'at_biz_dir-category');
        if ($id) {
            $categories[] = $id;
        } else {
            $inconnues[] = $nom;
        }
    }
    if (!$categories) {
        throw new RuntimeException('aucune catégorie existante parmi : ' . implode(', ', (array) ($fiche['categories'] ?? [])));
    }
    $lieu = trouver_terme($fiche['lieu'], 'at_biz_dir-location');
    if (!$lieu && strtoupper((string) ($fiche['province'] ?? 'QC')) !== 'QC') {
        $lieu = trouver_terme('Autres provinces', 'at_biz_dir-location');
    }
    if (!$lieu) {
        throw new RuntimeException("lieu « {$fiche['lieu']} » inexistant sur le site");
    }
    $type = type_annuaire();
    $id = wp_insert_post([
        'post_type'    => 'at_biz_dir',
        'post_status'  => 'publish',
        'post_title'   => wp_strip_all_tags($fiche['titre']),
        'post_content' => wp_kses_post($fiche['description_html']),
        'post_author'  => get_current_user_id(),
    ], true);
    if (is_wp_error($id)) {
        throw new RuntimeException('création refusée : ' . $id->get_error_message());
    }
    $meta = [
        '_address'            => $fiche['adresse'],
        '_phone'              => $fiche['telephone'],
        '_phone2'             => '',
        '_email'              => sanitize_email($fiche['email'] ?? ''),
        '_website'            => esc_url_raw($fiche['site_web'] ?? ''),
        '_zip'                => $fiche['code_postal'] ?? '',
        '_tagline'            => '',
        '_never_expire'       => '1',
        '_listing_status'     => 'post_status',
        '_directory_type'     => (string) $type,
        '_featured'           => '0',
        '_hide_contact_owner' => '',
        '_expiry_date'        => date('Y-m-d 00:00:00', strtotime('+10 years')),
    ];
    foreach ($meta as $cle => $valeur) {
        update_post_meta($id, $cle, $valeur);
    }
    wp_set_object_terms($id, $categories, 'at_biz_dir-category');
    wp_set_object_terms($id, [$lieu], 'at_biz_dir-location');
    wp_set_object_terms($id, [$type], 'atbdp_listing_types');
    // Contrôle : ce qui est enregistré est bien ce qui était demandé.
    if (get_post_meta($id, '_phone', true) !== $fiche['telephone'] || get_post_meta($id, '_address', true) !== $fiche['adresse']) {
        wp_update_post(['ID' => $id, 'post_status' => 'draft']);
        throw new RuntimeException("fiche $id créée mais adresse ou téléphone mal enregistrés : remise en brouillon");
    }
    if (function_exists('rocket_clean_post')) {
        rocket_clean_post($id);  // vide le cache WP Rocket de la fiche et des pages liées
    }
    $r = ['statut' => 'publiee', 'id' => $id, 'lien' => get_permalink($id)];
    if ($inconnues) {
        $r['categories_ignorees'] = $inconnues;
    }
    return $r;
}

// --- Traitement, ordre par ordre, fiche par fiche (reprise possible après une erreur)
$index = $a_faire ? index_existant() : null;
foreach ($a_faire as $id_ordre => $chemin) {
    $e = &$etat['ordres'][$id_ordre];
    $e = ($e ?? []) + ['statut' => 'en cours', 'essais' => 0, 'fiches' => []];
    $e['essais']++;
    try {
        $ordre = json_decode((string) github($chemin, true), true);
        if (!is_array($ordre) || !isset($ordre['fiches']) || !is_array($ordre['fiches'])) {
            throw new RuntimeException("ordre illisible : $chemin");
        }
        if (count($ordre['fiches']) > $REGLAGES['fiches_max']) {
            throw new RuntimeException(count($ordre['fiches']) . " fiches dans l'ordre, plus que le maximum ({$REGLAGES['fiches_max']})");
        }
        journal("ordre $id_ordre : " . count($ordre['fiches']) . ' fiche(s)');
        foreach ($ordre['fiches'] as $i => $fiche) {
            if (isset($e['fiches'][$i])) {
                continue;  // déjà traitée lors d'un passage précédent
            }
            $nom = (string) ($fiche['titre'] ?? "fiche $i");
            $doublon = chercher_doublon($fiche, $index);
            if ($doublon) {
                $e['fiches'][$i] = ['statut' => 'doublon', 'titre' => $nom, 'existant' => $doublon[0],
                    'raison' => $doublon[1], 'lien_existant' => get_permalink($doublon[0])];
                journal("  doublon ignoré : $nom ({$doublon[1]}, fiche {$doublon[0]})");
            } else {
                try {
                    $r = creer_fiche($fiche);
                    $e['fiches'][$i] = $r + ['titre' => $nom];
                    journal("  publiée : $nom ({$r['lien']})");
                    // La nouvelle fiche entre dans l'index (pas de doublon dans le même ordre).
                    $index['nom'][normaliser($nom)] = $r['id'];
                    if (chiffres_tel($fiche['telephone']) !== '') {
                        $index['tel'][chiffres_tel($fiche['telephone'])] = $r['id'];
                    }
                    $index['adresse'][normaliser_adresse($fiche['adresse'])] = $r['id'];
                } catch (Exception $ex) {
                    $e['fiches'][$i] = ['statut' => 'erreur', 'titre' => $nom, 'message' => $ex->getMessage()];
                    journal("  ERREUR $nom : " . $ex->getMessage());
                }
            }
            enregistrer_etat();
        }
        $e['statut'] = 'fait';
        $e['date'] = date('Y-m-d H:i:s');
        $e['message'] = '';
        journal("ordre $id_ordre : terminé");
    } catch (Exception $ex) {
        $e['statut'] = 'erreur';
        $e['message'] = $ex->getMessage();
        journal("ERREUR ordre $id_ordre (essai {$e['essais']}/{$REGLAGES['essais_max']}) : " . $ex->getMessage());
    }
    unset($e);
    enregistrer_etat();
}

// Relevé quotidien (lecture seule) des catégories et lieux avec leur nombre de fiches, lu par la routine.
$releve = ['date' => date('Y-m-d'), 'categories' => [], 'lieux' => []];
foreach (['at_biz_dir-category' => 'categories', 'at_biz_dir-location' => 'lieux'] as $tax => $cle) {
    foreach ((array) get_terms(['taxonomy' => $tax, 'hide_empty' => false]) as $t) {
        if (is_object($t)) {
            $releve[$cle][] = ['nom' => html_entity_decode($t->name, ENT_QUOTES, 'UTF-8'), 'fiches' => (int) $t->count];
        }
    }
}
$releve['total_fiches'] = (int) wp_count_posts('at_biz_dir')->publish;
$etat['taxonomies'] = $releve;
enregistrer_etat();
