# Corrections automatiques des fiches avocat-montreal.ca – installation (une seule fois)

But : la tâche planifiée cloud vérifie chaque jour 30 fiches et écrit les corrections sur GitHub
(dossier `avocat-montreal/ordres/`, branche `claude/fiches-avocat-montreal`). Le serveur qui héberge
avocat-montreal.ca va les chercher toutes les 15 minutes et les applique lui-même dans WordPress.
Le PC peut rester éteint. C'est le même principe que la publication des modèles de contrat Lumen Juris.

Durée : environ 10 minutes. Trois étapes, dans le cPanel de l'hébergement d'avocat-montreal.ca.

## Étape 1 – Le jeton GitHub

**Cas le plus simple : avocat-montreal.ca est sur le même compte o2switch que lumenjuris.com.**
Dans le Gestionnaire de fichiers, ouvrez `publication-lumenjuris/reglages.php`, et copiez la valeur de
`jeton_github` (elle commence par `github_pat_`). Ce jeton lit déjà le dépôt `lumenjuris-site` : il suffit.

**Sinon** (autre hébergement), créez un jeton en lecture seule :
1. https://github.com/settings/personal-access-tokens/new
2. Token name : `fiches avocat-montreal` ; Expiration : la plus longue ; Resource owner : `geoseohat`.
3. Repository access : « Only select repositories » → `lumenjuris-site`.
4. Repository permissions → Contents : `Read-only`. Puis **Generate token** et copiez-le.

## Étape 2 – Deux fichiers sur le serveur (cPanel → Gestionnaire de fichiers)

1. Restez dans le dossier de base (`/home/<compte>`), surtout **pas** dans `public_html`.
2. **+ Dossier** → nom : `verification-fiches` → ouvrez-le.
3. **+ Fichier** → `verification-fiches.php` → clic droit → **Edit** → collez tout le contenu de
   https://github.com/geoseohat/lumenjuris-site/blob/claude/fiches-avocat-montreal/avocat-montreal/serveur/verification-fiches.php
   (bouton « Copy raw file ») → **Save Changes**.
4. **+ Fichier** → `reglages.php` → **Edit** → collez :

   ```php
   <?php
   return [
       'jeton_github' => 'COLLER_LE_JETON_ICI',
       'wordpress' => '',
       'essai' => false,
   ];
   ```

   Remplacez `COLLER_LE_JETON_ICI` par le jeton (gardez les apostrophes) → **Save Changes**.
5. Clic droit sur `reglages.php` → **Change Permissions** → `600`.

## Étape 3 – Tâche Cron (cPanel → Tâches Cron)

1. Paramètre commun : « Toutes les 15 minutes » (`*/15 * * * *`).
2. Commande (remplacez `<compte>` par votre identifiant cPanel, par exemple `dxin1098`) :

   ```
   /usr/local/bin/php /home/<compte>/verification-fiches/verification-fiches.php >> /home/<compte>/verification-fiches/journal.txt 2>&1
   ```

3. **Ajouter une nouvelle tâche Cron**.

## Vérifier

Après 15 minutes, dans le dossier `verification-fiches` :
- `dernier-passage.txt` doit dire « OK : GitHub lisible » ;
- `journal.txt` doit dire « WordPress de avocat-montreal.ca », puis ce qui a été corrigé.

Si `journal.txt` dit « wp-load.php introuvable » ou « le WordPress trouvé est celui de … », indiquez dans
`reglages.php` le dossier du site, par exemple `'wordpress' => '/home/<compte>/avocat-montreal.ca',`.

## Ce que le serveur fait, et ne fait pas

- Il remplace une ancienne information (téléphone, adresse, courriel, site web, cabinet) par la nouvelle,
  seulement si l'ancienne valeur est trouvée telle quelle dans la fiche. Sinon il ne touche à rien et la
  correction revient à Geoffrey dans le fichier Drive « Fiches à corriger ».
- Il peut repasser en brouillon (jamais supprimer) la fiche d'un professionnel dont la cessation
  d'exercice est prouvée par une source officielle.
- Avant toute modification, il sauvegarde la fiche dans `verification-fiches/sauvegardes/`.
- Il publie le résultat dans `wp-content/uploads/verification-fiches/resultats.json`, que la tâche cloud
  relit le lendemain pour mettre à jour le fichier Drive.
- Le jeton GitHub ne permet que de lire le dépôt.
- Pour tester sans rien modifier : `'essai' => true` dans `reglages.php`.
- Pour tout arrêter : supprimer la tâche Cron.
