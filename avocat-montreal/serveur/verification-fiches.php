<?php
/**
 * Corrections automatiques des fiches de l'annuaire avocat-montreal.ca, exécutées par le serveur.
 *
 * Fonctionnement : chaque jour, la tâche planifiée cloud vérifie 30 fiches et écrit, pour chaque
 * information périmée prouvée, un « ordre » JSON dans avocat-montreal/ordres/ sur GitHub
 * (dépôt geoseohat/lumenjuris-site, branche claude/fiches-avocat-montreal). Ce script, lancé par
 * une tâche Cron du cPanel, lit ces ordres et les applique directement dans WordPress (sans passer
 * par Internet, donc sans la protection anti-robots de l'hébergeur). Le PC peut rester éteint.
 *
 * Il ne fait que trois choses :
 *   « remplacer » : remplace une ancienne valeur (téléphone, adresse, courriel, site web…) par la
 *                   nouvelle, uniquement là où l'ancienne valeur est trouvée à l'identique dans la fiche ;
 *   « depublier » : repasse une fiche en brouillon (professionnel qui n'exerce plus). Réversible ;
 *   « ajouter »   : crée la fiche d'un nouveau professionnel (avocat ou cabinet, notaire, expert),
 *                   seulement si aucune fiche du même nom ou de la même adresse web n'existe déjà.
 * Il ne supprime jamais rien. Chaque fiche est sauvegardée (dossier sauvegardes/) avant modification.
 * Si l'ancienne valeur n'est pas trouvée, il ne touche à rien et note « manuel ».
 *
 * Il dépose aussi sur GitHub (même branche, dossier avocat-montreal/export/) :
 *   - une fois par jour, la liste des fiches publiées avec leurs informations (fichiers par paquets) ;
 *   - après chaque passage qui a traité des ordres, ses résultats (resultats.json).
 * La tâche cloud lit ces fichiers dans GitHub et n'a donc plus besoin de lire le site lui-même.
 * Il faut pour cela un jeton GitHub avec le droit d'écriture (« Contents : Read and write »).
 *
 * Installation : voir INSTALLATION.md dans le même dossier.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

$DIR = __DIR__;
// Version du script, recopiée dans resultats.json : la tâche cloud n'envoie d'ordres qu'à partir de celle-ci.
const VERSION_SCRIPT = '2026-12-30';
$REGLAGES = array_merge([
    'jeton_github'   => '',
    'depot'          => 'geoseohat/lumenjuris-site',
    'branche'        => 'claude/fiches-avocat-montreal',
    'dossier_ordres' => 'avocat-montreal/ordres',
    'site'           => 'avocat-montreal.ca',
    'wordpress'      => '',      // dossier contenant wp-load.php (vide = recherche automatique)
    'utilisateur_wp' => '',      // identifiant WordPress (vide = premier administrateur)
    'essai'          => false,   // true = n'écrit rien, raconte seulement ce qui serait fait
    'essais_max'     => 3,
    'jeton_github_ecriture' => '', // jeton « Contents : Read and write » (vide = jeton_github)
    'dossier_export' => 'avocat-montreal/export',
    'types_export'   => ['at_biz_dir', 'am_notaire', 'am_expert'],
    'taille_paquet'  => 200,     // fiches par fichier d'export
    'statut_nouvelles_fiches' => 'publish', // « publish » = en ligne tout de suite ; « draft » = brouillon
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
    if (!empty($REGLAGES['depot_local'])) {  // essais : copie locale du dépôt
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
        'User-Agent: avocat-montreal-verification',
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

/**
 * Écrit un fichier sur GitHub (branche des ordres) seulement si son contenu a changé.
 * Renvoie 'inchangé' ou 'écrit'. Lève une exception en cas d'échec.
 */
function github_ecrire($chemin, $contenu, $message)
{
    global $REGLAGES;
    if (!empty($REGLAGES['depot_local'])) {  // essais : copie locale du dépôt
        $p = $REGLAGES['depot_local'] . '/' . $chemin;
        if (is_file($p) && file_get_contents($p) === $contenu) {
            return 'inchangé';
        }
        if (!is_dir(dirname($p))) {
            mkdir(dirname($p), 0755, true);
        }
        file_put_contents($p, $contenu);
        return 'écrit';
    }
    $jeton = $REGLAGES['jeton_github_ecriture'] !== '' ? $REGLAGES['jeton_github_ecriture'] : $REGLAGES['jeton_github'];
    if ($jeton === '') {
        throw new RuntimeException('aucun jeton GitHub dans reglages.php');
    }
    $url = 'https://api.github.com/repos/' . $REGLAGES['depot'] . '/contents/'
        . implode('/', array_map('rawurlencode', explode('/', $chemin)));
    $entetes = [
        'User-Agent: avocat-montreal-verification',
        'Accept: application/vnd.github+json',
        'X-GitHub-Api-Version: 2022-11-28',
        'Authorization: Bearer ' . $jeton,
        'Content-Type: application/json',
    ];
    $appel = function ($methode, $adresse, $corps = null) use ($entetes) {
        $c = curl_init($adresse);
        $options = [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $entetes, CURLOPT_TIMEOUT => 120,
            CURLOPT_CUSTOMREQUEST => $methode];
        if ($corps !== null) {
            $options[CURLOPT_POSTFIELDS] = $corps;
        }
        curl_setopt_array($c, $options);
        $r = curl_exec($c);
        $code = curl_getinfo($c, CURLINFO_HTTP_CODE);
        $err = curl_error($c);
        curl_close($c);
        return [$code, $r, $err];
    };
    // Empreinte Git du contenu : identique à celle de GitHub si le fichier n'a pas changé.
    $empreinte = sha1('blob ' . strlen($contenu) . "\0" . $contenu);
    [$code, $corps] = $appel('GET', $url . '?ref=' . rawurlencode($REGLAGES['branche']));
    $sha = null;
    if ($code === 200) {
        $sha = json_decode($corps, true)['sha'] ?? null;
        if ($sha === $empreinte) {
            return 'inchangé';
        }
    } elseif ($code !== 404) {
        throw new RuntimeException("GitHub lecture $chemin : HTTP $code " . substr((string) $corps, 0, 200));
    }
    $donnees = ['message' => $message, 'content' => base64_encode($contenu), 'branch' => $REGLAGES['branche']];
    if ($sha) {
        $donnees['sha'] = $sha;
    }
    [$code, $corps, $err] = $appel('PUT', $url, json_encode($donnees));
    if ($code !== 200 && $code !== 201) {
        $aide = in_array($code, [403, 404], true) ? ' (le jeton n\'a probablement pas le droit d\'écriture « Contents : Read and write »)' : '';
        throw new RuntimeException("GitHub écriture $chemin : HTTP $code $err$aide " . substr((string) $corps, 0, 200));
    }
    return 'écrit';
}

// --- État local
$FICHIER_ETAT = "$DIR/etat-serveur.json";
$etat = is_file($FICHIER_ETAT) ? json_decode(file_get_contents($FICHIER_ETAT), true) : null;
if (!is_array($etat)) {
    $etat = ['ordres' => []];
}
function enregistrer_etat()
{
    global $etat, $FICHIER_ETAT;
    $etat['maj'] = date('c');
    $etat['version_script'] = VERSION_SCRIPT;
    file_put_contents($FICHIER_ETAT, json_encode($etat, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    // Copie publique lue par la tâche cloud (aucun secret : uniquement des informations déjà publiques).
    if (function_exists('wp_upload_dir')) {
        $dossier = wp_upload_dir()['basedir'] . '/verification-fiches';
        if (!is_dir($dossier)) {
            mkdir($dossier, 0755, true);
            file_put_contents("$dossier/index.html", '');
        }
        file_put_contents("$dossier/resultats.json",
            json_encode($etat, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}

// --- Ordres à exécuter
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
    if (in_array($e['statut'] ?? '', ['fait', 'manuel', 'refusé'], true) || ($e['essais'] ?? 0) >= $REGLAGES['essais_max']) {
        continue;
    }
    $a_faire[$id_ordre] = $f['path'];
}
ksort($a_faire);
file_put_contents("$DIR/dernier-passage.txt", date('Y-m-d H:i:s') . ' OK : GitHub lisible, '
    . count($a_faire) . " ordre(s) à exécuter\n");
$premier_passage = !isset($etat['maj']);
// Export du jour : une fois par jour ; après un échec, nouvel essai au plus toutes les 2 heures.
$export_du = ($etat['export_date'] ?? '') !== date('Y-m-d')
    && time() - (int) ($etat['export_essai'] ?? 0) >= 7200;
if (!$a_faire && !$premier_passage && !$export_du) {
    exit;
}

// --- Chargement de WordPress
$dossier_wp = $REGLAGES['wordpress'];
if ($dossier_wp === '') {
    $maison = dirname($DIR);
    $nu = preg_replace('/^www\./', '', $REGLAGES['site']);
    foreach (["$maison/$nu", "$maison/www.$nu", "$maison/public_html/$nu", "$maison/public_html", "$maison/www"] as $d) {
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
require "$dossier_wp/wp-load.php";

// Sécurité : ne jamais écrire dans un autre site que celui prévu.
$hote = parse_url(home_url(), PHP_URL_HOST);
if (preg_replace('/^www\./', '', (string) $hote) !== preg_replace('/^www\./', '', $REGLAGES['site'])) {
    journal("ERREUR : le WordPress trouvé ($dossier_wp) est celui de $hote, pas de {$REGLAGES['site']}. "
        . "Indiquez le bon dossier dans reglages.php ('wordpress').");
    exit(1);
}
journal("WordPress de $hote ($dossier_wp)" . ($REGLAGES['essai'] ? ' — MODE ESSAI, rien n\'est écrit' : ''));

if ($REGLAGES['utilisateur_wp'] !== '') {
    $utilisateur = get_user_by('login', $REGLAGES['utilisateur_wp']);
} else {
    $admins = get_users(['role' => 'administrator', 'number' => 1, 'orderby' => 'ID', 'order' => 'ASC']);
    $utilisateur = $admins ? $admins[0] : false;
}
if (!$utilisateur) {
    journal('ERREUR : utilisateur WordPress introuvable (réglage utilisateur_wp).');
    exit(1);
}
wp_set_current_user($utilisateur->ID);

// --- Outils
/** Forme comparable d'une valeur : minuscules, sans accents, sans ponctuation ni espaces. */
function normaliser($v)
{
    $v = html_entity_decode(wp_strip_all_tags((string) $v), ENT_QUOTES, 'UTF-8');
    $v = remove_accents(mb_strtolower($v, 'UTF-8'));
    $v = preg_replace('#^https?://(www\.)?#', '', trim($v));
    return preg_replace('/[^a-z0-9@]/', '', $v);
}

function trouver_fiche($ordre)
{
    $slug = sanitize_title($ordre['slug'] ?? basename(parse_url($ordre['url'] ?? '', PHP_URL_PATH) ?: ''));
    if ($slug === '') {
        return null;
    }
    $types = array_values(array_diff(get_post_types(['public' => true]), ['attachment', 'page', 'post']));
    $posts = get_posts(['name' => $slug, 'post_type' => $types, 'post_status' => ['publish', 'draft', 'pending', 'private'],
        'numberposts' => 5, 'suppress_filters' => true]);
    if (!$posts) {
        return null;
    }
    $chemin = untrailingslashit((string) parse_url($ordre['url'] ?? '', PHP_URL_PATH));
    foreach ($posts as $p) {
        if ($chemin !== '' && untrailingslashit((string) parse_url(get_permalink($p), PHP_URL_PATH)) === $chemin) {
            return $p;
        }
    }
    return count($posts) === 1 ? $posts[0] : null;
}

function sauvegarder($post)
{
    global $DIR;
    $dossier = "$DIR/sauvegardes";
    if (!is_dir($dossier)) {
        mkdir($dossier, 0700, true);
    }
    $copie = ['post' => $post->to_array(), 'meta' => get_post_meta($post->ID)];
    file_put_contents("$dossier/" . date('Ymd-His') . "-{$post->ID}-{$post->post_name}.json",
        json_encode($copie, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
}

function vider_cache($id)
{
    clean_post_cache($id);
    do_action('litespeed_purge_post', $id);
    if (function_exists('rocket_clean_post')) {
        rocket_clean_post($id);
    }
    if (function_exists('w3tc_flush_post')) {
        w3tc_flush_post($id);
    }
    if (function_exists('wp_cache_post_change')) {
        wp_cache_post_change($id);
    }
}

$CLES_IGNOREES = '/^(_edit_|_wp_|_oembed|_thumbnail_id|_yoast|rank_math|_elementor|_encloseme|_pingme)/';

/** Champs qu'un ordre « ajouter » peut remplir, par type de fiche. */
$CHAMPS_AJOUT = [
    'at_biz_dir' => ['_address', '_phone', '_email', '_website', '_am_source', '_am_courriel_source', '_custom-textarea'],
    'am_notaire' => ['_address', '_phone', '_email', '_am_cabinet', '_am_titre', '_am_ville', '_am_ville_slug', '_am_source', '_am_langues'],
    'am_expert'  => ['_address', '_phone', '_email', '_am_cabinet', '_am_titre', '_am_ville', '_am_ville_slug', '_am_source', '_am_langues'],
];

/** Fiche déjà présente (tous statuts sauf corbeille) avec le même nom, la même adresse web ou le même lien de fiche. */
function fiche_existante($type, $titre, $slug, $site)
{
    global $wpdb;
    $n_titre = normaliser($titre);
    $lignes = $wpdb->get_results($wpdb->prepare(
        "SELECT ID, post_title, post_name FROM {$wpdb->posts} WHERE post_type = %s AND post_status NOT IN ('trash', 'auto-draft', 'inherit')",
        $type));
    foreach ($lignes as $l) {
        if ($l->post_name === $slug || normaliser(html_entity_decode($l->post_title, ENT_QUOTES, 'UTF-8')) === $n_titre) {
            return (int) $l->ID;
        }
    }
    if ($site !== '' && $type === 'at_biz_dir') {
        // Même site web : seulement si l'adresse va plus loin que la page d'accueil (un cabinet peut avoir plusieurs bureaux).
        $n_site = normaliser($site);
        $chemin = trim((string) parse_url($site, PHP_URL_PATH), '/');
        if ($chemin !== '') {
            $ids = $wpdb->get_results($wpdb->prepare(
                "SELECT m.post_id, m.meta_value FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id
                 WHERE p.post_type = %s AND p.post_status NOT IN ('trash', 'auto-draft', 'inherit') AND m.meta_key = '_website'", $type));
            foreach ($ids as $l) {
                if (normaliser($l->meta_value) === $n_site) {
                    return (int) $l->post_id;
                }
            }
        }
    }
    return 0;
}

/** Crée la fiche d'un nouveau professionnel. */
function ajouter($ordre)
{
    global $REGLAGES, $CHAMPS_AJOUT;
    $type = (string) ($ordre['type'] ?? '');
    if (!isset($CHAMPS_AJOUT[$type]) || !post_type_exists($type)) {
        return ['statut' => 'refusé', 'message' => "type de fiche inconnu « $type »"];
    }
    if (($ordre['confiance'] ?? '') !== 'élevée') {
        return ['statut' => 'refusé', 'message' => 'ajout refusé : confiance non élevée'];
    }
    $titre = texte_simple($ordre['titre'] ?? '', 150);
    $slug = sanitize_title($ordre['slug'] ?? $titre);
    $champs = is_array($ordre['champs'] ?? null) ? $ordre['champs'] : [];
    $propres = [];
    foreach ($CHAMPS_AJOUT[$type] as $cle) {
        $v = texte_simple($champs[$cle] ?? '', 300);
        if ($v !== '') {
            $propres[$cle] = $v;
        }
    }
    if (mb_strlen($titre) < 3 || $slug === '' || empty($propres['_address']) || (empty($propres['_phone']) && empty($propres['_email']))) {
        return ['statut' => 'refusé', 'message' => 'ajout incomplet (nom, adresse, et téléphone ou courriel obligatoires)'];
    }
    $existe = fiche_existante($type, $titre, $slug, $propres['_website'] ?? '');
    if ($existe) {
        return ['statut' => 'manuel', 'message' => "une fiche semblable existe déjà (ID $existe) : rien créé", 'post_id' => $existe,
            'url' => (string) get_permalink($existe)];
    }
    $statut = in_array($REGLAGES['statut_nouvelles_fiches'], ['publish', 'draft'], true) ? $REGLAGES['statut_nouvelles_fiches'] : 'draft';
    $texte = texte_simple($ordre['texte'] ?? '', 2000);
    if ($REGLAGES['essai']) {
        return ['statut' => 'fait', 'message' => "fiche « $titre » à créer ($type, $statut)", 'type' => $type];
    }

    // Réglages techniques repris d'une fiche existante du même type (annuaire, statut, gabarit).
    $modele = get_posts(['post_type' => $type, 'post_status' => 'publish', 'numberposts' => 1, 'orderby' => 'ID',
        'order' => 'DESC', 'suppress_filters' => true]);
    $id = wp_insert_post(wp_slash([
        'post_type'    => $type,
        'post_status'  => $statut,
        'post_title'   => $titre,
        'post_name'    => $slug,
        'post_content' => $texte,
        'post_author'  => get_current_user_id(),
    ]), true);
    if (is_wp_error($id) || !$id) {
        return ['statut' => 'erreur', 'message' => 'création impossible : ' . (is_wp_error($id) ? $id->get_error_message() : 'inconnue')];
    }
    foreach ($propres as $cle => $v) {
        update_post_meta($id, $cle, $v);
    }
    $ignores = [];
    if ($modele) {
        $m = $modele[0];
        foreach (['_directory_type', '_listing_status', '_never_expire', '_featured', '_wp_page_template'] as $cle) {
            $v = get_post_meta($m->ID, $cle, true);
            if ($v !== '' && !is_array($v)) {
                update_post_meta($id, $cle, $v);
            }
        }
        if ($type === 'at_biz_dir') {
            update_post_meta($id, '_expiry_date', date('Y-m-d 00:00:00', strtotime('+10 years')));
            update_post_meta($id, '_featured', '0');
            $types_annuaire = wp_get_post_terms($m->ID, 'atbdp_listing_types', ['fields' => 'ids']);
            if (!is_wp_error($types_annuaire) && $types_annuaire) {
                wp_set_object_terms($id, array_map('intval', $types_annuaire), 'atbdp_listing_types');
            }
        }
    }
    // Catégories et régions : seulement des termes qui existent déjà (jamais de nouveau terme).
    foreach ((array) ($ordre['termes'] ?? []) as $tax => $noms) {
        if (!in_array($tax, get_object_taxonomies($type), true) || $tax === 'atbdp_listing_types') {
            continue;
        }
        $ids_termes = [];
        foreach ((array) $noms as $nom) {
            $t = get_term_by('name', (string) $nom, $tax);
            if ($t) {
                $ids_termes[] = (int) $t->term_id;
            } else {
                $ignores[] = "$tax : $nom";
            }
        }
        if ($ids_termes) {
            wp_set_object_terms($id, $ids_termes, $tax);
        }
    }
    vider_cache($id);
    return ['statut' => 'fait', 'post_id' => $id, 'type' => $type, 'url' => (string) get_permalink($id),
        'message' => 'fiche créée' . ($statut === 'publish' ? ' et publiée' : ' en brouillon')
            . ($ignores ? ' ; termes inconnus ignorés : ' . implode(', ', $ignores) : '')];
}

function executer($ordre)
{
    global $REGLAGES, $CLES_IGNOREES;
    $action = $ordre['action'] ?? '';
    if ($action === 'ajouter') {
        return ajouter($ordre);
    }
    $post = trouver_fiche($ordre);
    if (!$post) {
        return ['statut' => 'manuel', 'message' => 'fiche introuvable dans WordPress (slug ' . ($ordre['slug'] ?? '?') . ')'];
    }
    $res = ['post_id' => $post->ID, 'type' => $post->post_type];

    if ($action === 'depublier') {
        if (($ordre['confiance'] ?? '') !== 'élevée') {
            return $res + ['statut' => 'refusé', 'message' => 'dépublication refusée : confiance non élevée'];
        }
        if ($post->post_status !== 'publish') {
            return $res + ['statut' => 'fait', 'message' => "déjà au statut {$post->post_status}"];
        }
        if (!$REGLAGES['essai']) {
            sauvegarder($post);
            wp_update_post(['ID' => $post->ID, 'post_status' => 'draft']);
            vider_cache($post->ID);
        }
        return $res + ['statut' => 'fait', 'message' => 'fiche repassée en brouillon'];
    }

    if ($action !== 'remplacer') {
        return $res + ['statut' => 'refusé', 'message' => "action inconnue « $action »"];
    }
    $ancienne = trim((string) ($ordre['ancienne_valeur'] ?? ''));
    $nouvelle = trim(wp_strip_all_tags((string) ($ordre['nouvelle_valeur'] ?? '')));
    $n_anc = normaliser($ancienne);
    if (strlen($n_anc) < 4 || $nouvelle === '' || mb_strlen($nouvelle) > 300 || normaliser($nouvelle) === $n_anc) {
        return $res + ['statut' => 'refusé', 'message' => 'valeurs invalides (trop courtes, vides, trop longues ou identiques)'];
    }

    // Champs de la fiche (méta) dont la valeur est exactement l'ancienne valeur.
    $cles = [];
    $cles_vues = [];
    $variantes = [$ancienne];  // écritures exactes de l'ancienne valeur, cherchées aussi dans le texte
    foreach (get_post_meta($post->ID) as $cle => $valeurs) {
        if (preg_match($CLES_IGNOREES, $cle) || count($valeurs) !== 1 || is_serialized($valeurs[0])) {
            continue;
        }
        $cles_vues[] = $cle;
        if (normaliser($valeurs[0]) === $n_anc) {
            $cles[] = $cle;
            $variantes[] = trim($valeurs[0]);
        }
    }
    $variantes = array_values(array_unique(array_filter($variantes, 'strlen')));
    // Titre et texte de la fiche.
    $titre = normaliser($post->post_title) === $n_anc;
    $dans_texte = false;
    foreach ($variantes as $v) {
        if (strpos($post->post_content, $v) !== false) {
            $dans_texte = true;
        }
    }

    if (!$cles && !$titre && !$dans_texte) {
        return $res + ['statut' => 'manuel', 'message' => 'ancienne valeur introuvable telle quelle dans la fiche',
            'champs_examines' => $cles_vues];
    }
    if (!$REGLAGES['essai']) {
        sauvegarder($post);
        foreach ($cles as $cle) {
            update_post_meta($post->ID, $cle, $nouvelle);
        }
        $maj = ['ID' => $post->ID];
        if ($titre) {
            $maj['post_title'] = $nouvelle;
        }
        if ($dans_texte) {
            $maj['post_content'] = str_replace($variantes, $nouvelle, $post->post_content);
        }
        if (count($maj) > 1) {
            wp_update_post(wp_slash($maj));
        }
        vider_cache($post->ID);
    }
    $ou = $cles;
    if ($titre) {
        $ou[] = 'titre';
    }
    if ($dans_texte) {
        $ou[] = 'texte';
    }
    return $res + ['statut' => 'fait', 'message' => 'remplacé dans : ' . implode(', ', $ou)];
}

// --- Exécution
foreach ($a_faire as $id_ordre => $chemin) {
    $e = $etat['ordres'][$id_ordre] ?? ['essais' => 0];
    $e['essais'] = ($e['essais'] ?? 0) + 1;
    $ordre = [];
    try {
        // Contenu brut du fichier d'ordre (et non sa description technique par l'API GitHub).
        $ordre = json_decode((string) github($chemin, true), true);
        if (!is_array($ordre)) {
            throw new RuntimeException('ordre illisible');
        }
        $r = executer($ordre);
    } catch (Throwable $t) {
        $r = ['statut' => 'erreur', 'message' => $t->getMessage()];
    }
    if ($REGLAGES['essai'] && $r['statut'] === 'fait') {
        $r['statut'] = 'essai';  // rejoué une fois le mode essai désactivé
        $e['essais'] = 0;
    }
    $etat['ordres'][$id_ordre] = array_merge($e, $r, ['date' => date('c'), 'url' => $r['url'] ?? ($ordre['url'] ?? ''),
        'action' => $ordre['action'] ?? '']);
    journal("$id_ordre : {$r['statut']} — {$r['message']}");
}
enregistrer_etat();
journal('passage terminé : ' . count($a_faire) . ' ordre(s)');

// --- Dépôt sur GitHub de la liste des fiches (une fois par jour) et des résultats

/** Texte lisible d'une valeur : sans balises, espaces regroupés, longueur limitée. */
function texte_simple($v, $max)
{
    $v = html_entity_decode(wp_strip_all_tags((string) $v), ENT_QUOTES, 'UTF-8');
    $v = trim(preg_replace('/\s+/u', ' ', $v));
    return mb_strlen($v) > $max ? mb_substr($v, 0, $max) . '…' : $v;
}

/** Informations publiques d'une fiche (jamais d'identifiants, mots de passe ou jetons). */
function decrire_fiche($post)
{
    global $CLES_IGNOREES;
    $infos = [];
    foreach (get_post_meta($post->ID) as $cle => $valeurs) {
        if (preg_match($CLES_IGNOREES, $cle) || preg_match('/pass|token|jeton|secret|api_?key|session|_ip$|hash|nonce/i', $cle)
            || count($valeurs) !== 1 || is_serialized($valeurs[0])) {
            continue;
        }
        $v = trim((string) $valeurs[0]);
        if ($v === '' || mb_strlen($v) > 500) {
            continue;
        }
        $infos[$cle] = $v;
    }
    ksort($infos);
    $termes = [];
    foreach (get_object_taxonomies($post->post_type) as $tax) {
        $noms = wp_get_post_terms($post->ID, $tax, ['fields' => 'names']);
        if (!is_wp_error($noms) && $noms) {
            $termes[$tax] = array_values($noms);
        }
    }
    return [
        'id'       => $post->ID,
        'url'      => get_permalink($post),
        'slug'     => $post->post_name,
        'titre'    => html_entity_decode($post->post_title, ENT_QUOTES, 'UTF-8'),
        'modifiee' => $post->post_modified,
        'champs'   => $infos,
        'termes'   => $termes,
        'texte'    => texte_simple($post->post_content, 2000),
    ];
}

function exporter_fiches()
{
    global $REGLAGES;
    $dossier = $REGLAGES['dossier_export'];
    $index = ['date' => date('c'), 'site' => $REGLAGES['site'], 'types' => []];
    $ecrits = 0;
    foreach ($REGLAGES['types_export'] as $type) {
        if (!post_type_exists($type)) {
            $index['types'][$type] = ['erreur' => "type de fiche inconnu dans WordPress"];
            continue;
        }
        $ids = get_posts(['post_type' => $type, 'post_status' => 'publish', 'numberposts' => -1,
            'orderby' => 'ID', 'order' => 'ASC', 'fields' => 'ids', 'suppress_filters' => true]);
        $paquets = array_chunk($ids, max(1, (int) $REGLAGES['taille_paquet']));
        $fichiers = [];
        foreach ($paquets as $n => $paquet) {
            $fiches = [];
            foreach ($paquet as $i => $id) {
                $fiche = decrire_fiche(get_post($id));
                $fiche = ['position' => $n * (int) $REGLAGES['taille_paquet'] + $i + 1] + $fiche;
                $fiches[] = $fiche;
                clean_post_cache($id);
            }
            $nom = sprintf('%s-%03d.json', $type, $n + 1);
            $contenu = json_encode(['type' => $type, 'fiches' => $fiches],
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
            if (github_ecrire("$dossier/$nom", $contenu, "Export des fiches avocat-montreal : $nom") === 'écrit') {
                $ecrits++;
            }
            $fichiers[] = ['fichier' => $nom, 'de' => $n * (int) $REGLAGES['taille_paquet'] + 1,
                'a' => $n * (int) $REGLAGES['taille_paquet'] + count($paquet)];
        }
        $index['types'][$type] = ['nombre' => count($ids), 'fichiers' => $fichiers];
    }
    $contenu = json_encode($index, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    github_ecrire("$dossier/index.json", $contenu, 'Export des fiches avocat-montreal : index');
    return $ecrits;
}

if ($export_du) {
    $etat['export_essai'] = time();
    try {
        $n = exporter_fiches();
        $etat['export_date'] = date('Y-m-d');
        $etat['export_message'] = "export du " . date('Y-m-d H:i') . " : $n fichier(s) mis à jour";
    } catch (Throwable $t) {
        $etat['export_message'] = 'ERREUR export : ' . $t->getMessage();
    }
    journal($etat['export_message']);
    enregistrer_etat();
}
if ($a_faire || $export_du || $premier_passage) {
    try {
        github_ecrire($REGLAGES['dossier_export'] . '/resultats.json',
            json_encode($etat, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n",
            'Résultats du serveur avocat-montreal');
    } catch (Throwable $t) {
        journal('ERREUR dépôt des résultats sur GitHub : ' . $t->getMessage());
    }
}
file_put_contents("$DIR/dernier-passage.txt", date('Y-m-d H:i:s') . ' OK : GitHub lisible, '
    . count($a_faire) . ' ordre(s) traité(s)' . (isset($etat['export_message']) ? ' ; ' . $etat['export_message'] : '') . "\n");
