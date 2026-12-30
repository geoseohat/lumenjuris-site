# Corrections automatiques des fiches avocat-montreal.ca – installation

But : la tâche planifiée cloud vérifie chaque jour 30 fiches et écrit les corrections sur GitHub
(dossier `avocat-montreal/ordres/`, branche `claude/fiches-avocat-montreal`). Le serveur qui héberge
avocat-montreal.ca va les chercher toutes les 15 minutes et les applique lui-même dans WordPress.

Depuis le 8 décembre 2026, le serveur dépose aussi sur GitHub, dans `avocat-montreal/export/` :
la liste des fiches publiées (une fois par jour) et ses résultats. La tâche cloud lit tout dans GitHub
et ne lit plus jamais le site : plus aucune demande d'autorisation. Le PC peut rester éteint.

Durée : environ 10 minutes, dans le cPanel de l'hébergement d'avocat-montreal.ca.

## Mise à jour du 30 décembre 2026 (2 minutes)

Elle corrige la lecture des ordres sur GitHub (depuis le 8 décembre, le serveur lisait la description
technique du fichier au lieu de l'ordre, et refusait toutes les corrections) et ajoute la création des
fiches de nouveaux professionnels. Une seule chose à faire : refaire l'étape 2, point 3 (recopier tout le
fichier `verification-fiches.php`). Rien d'autre ne change. La tâche cloud reprend les envois d'elle-même
dès que `resultats.json` contient `"version_script": "2026-12-30"` (après le prochain passage du serveur).

Les nouvelles fiches sont mises en ligne tout de suite. Pour qu'elles restent en brouillon, ajoutez dans
`reglages.php` la ligne `'statut_nouvelles_fiches' => 'draft',`.

## Étape 1 – Le jeton GitHub avec droit d'écriture

1. Ouvrez https://github.com/settings/personal-access-tokens/new
2. Token name : `fiches avocat-montreal ecriture` ; Expiration : la plus longue ; Resource owner : `geoseohat`.
3. Repository access : « Only select repositories » → `lumenjuris-site`.
4. Repository permissions → Contents : `Read and write`. Puis **Generate token** et copiez-le
   (il commence par `github_pat_`, il ne s'affiche qu'une fois).

## Étape 2 – Les fichiers sur le serveur (cPanel → Gestionnaire de fichiers)

1. Restez dans le dossier de base (`/home/<compte>`), surtout **pas** dans `public_html`.
2. Si le dossier `verification-fiches` n'existe pas : **+ Dossier** → `verification-fiches`. Ouvrez-le.
3. Fichier `verification-fiches.php` (créez-le avec **+ Fichier** s'il n'existe pas) → clic droit →
   **Edit** → effacez tout → collez tout le contenu de
   https://github.com/geoseohat/lumenjuris-site/blob/claude/fiches-avocat-montreal/avocat-montreal/serveur/verification-fiches.php
   (bouton « Copy raw file ») → **Save Changes**.
4. Fichier `reglages.php` (créez-le s'il n'existe pas) → **Edit** → il doit contenir exactement :

   ```php
   <?php
   return [
       'jeton_github' => 'COLLER_LE_JETON_ICI',
       'jeton_github_ecriture' => 'COLLER_LE_JETON_ICI',
       'wordpress' => '',
       'essai' => false,
   ];
   ```

   Collez le jeton de l'étape 1 aux deux endroits (gardez les apostrophes) → **Save Changes**.
5. Clic droit sur `reglages.php` → **Change Permissions** → `600`.

## Étape 3 – Tâche Cron (cPanel → Tâches Cron)

Si une tâche contenant `verification-fiches.php` existe déjà, ne touchez à rien. Sinon :

1. Paramètre commun : « Toutes les 15 minutes » (`*/15 * * * *`).
2. Commande (remplacez `<compte>` par votre identifiant cPanel, par exemple `dxin1098`) :

   ```
   /usr/local/bin/php /home/<compte>/verification-fiches/verification-fiches.php >> /home/<compte>/verification-fiches/journal.txt 2>&1
   ```

3. **Ajouter une nouvelle tâche Cron**.

## Vérifier

Après 15 minutes, dans le dossier `verification-fiches` :
- `dernier-passage.txt` doit dire « OK : GitHub lisible » puis « export du … : N fichier(s) mis à jour » ;
- `journal.txt` doit dire « WordPress de avocat-montreal.ca », puis ce qui a été corrigé.

Sur GitHub, le dossier `avocat-montreal/export/` de la branche `claude/fiches-avocat-montreal`
doit contenir `index.json`, `resultats.json` et des fichiers `at_biz_dir-001.json`, etc.

Si `journal.txt` dit « wp-load.php introuvable » ou « le WordPress trouvé est celui de … », indiquez dans
`reglages.php` le dossier du site, par exemple `'wordpress' => '/home/<compte>/avocat-montreal.ca',`.
S'il dit « le jeton n'a probablement pas le droit d'écriture », refaites l'étape 1 en choisissant bien
`Read and write`.

## Ce que le serveur fait, et ne fait pas

- Il remplace une ancienne information (téléphone, adresse, courriel, site web, cabinet) par la nouvelle,
  seulement si l'ancienne valeur est trouvée telle quelle dans la fiche. Sinon il ne touche à rien et la
  correction revient à Geoffrey dans le fichier Drive « Fiches à corriger ».
- Il crée la fiche d'un nouveau professionnel (avocat ou cabinet, notaire, expert) trouvé par la tâche cloud,
  seulement si aucune fiche du même nom ou du même lien n'existe déjà, et la met en ligne (ou en brouillon,
  selon `reglages.php`). Il n'utilise que les catégories et régions qui existent déjà dans l'annuaire.
- Il peut repasser en brouillon (jamais supprimer) la fiche d'un professionnel dont la cessation
  d'exercice est prouvée par une source officielle.
- Avant toute modification, il sauvegarde la fiche dans `verification-fiches/sauvegardes/`.
- Une fois par jour, il dépose sur GitHub la liste des fiches publiées (nom, adresse de la fiche,
  informations affichées) : uniquement des informations déjà publiques, jamais de mot de passe ni de jeton.
- Après chaque passage qui a traité des ordres, il dépose ses résultats dans `avocat-montreal/export/resultats.json`
  (et toujours dans `wp-content/uploads/verification-fiches/resultats.json`).
- Il n'écrit sur GitHub que dans `avocat-montreal/export/`, sur la branche `claude/fiches-avocat-montreal`.
- Pour tester sans rien modifier dans les fiches : `'essai' => true` dans `reglages.php` (l'export a lieu quand même).
- Pour tout arrêter : supprimer la tâche Cron.
