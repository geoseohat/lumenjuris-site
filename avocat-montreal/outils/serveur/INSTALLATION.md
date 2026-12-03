# Publication des fiches avocat-montreal.ca par le serveur – installation (une seule fois)

Même technique que pour les modèles de contrat Lumen Juris : la routine du jour écrit les fiches sur GitHub,
puis le serveur va les chercher toutes les 15 minutes et les publie lui-même dans WordPress.
La protection anti-robots de l'hébergeur n'intervient pas, et le PC peut rester éteint.

Durée : environ 10 minutes. Trois étapes, dans le cPanel **qui héberge avocat-montreal.ca**.

## Étape 1 – Jeton GitHub en lecture seule

Les ordres sont sur le même dépôt que Lumen Juris (`geoseohat/lumenjuris-site`, branche `claude/avocat-montreal`).

Si avocat-montreal.ca est sur le **même compte cPanel** que lumenjuris.com, réutilisez le jeton déjà présent
dans `publication-lumenjuris/reglages.php` (ligne `jeton_github`) : rien à créer.

Sinon, créez-en un comme pour Lumen Juris : https://github.com/settings/personal-access-tokens/new ,
nom `publication avocat-montreal`, Resource owner `geoseohat`, Only select repositories → `lumenjuris-site`,
Repository permissions → Contents : `Read-only`, puis Generate token et copiez-le (il commence par `github_pat_`).

## Étape 2 – Deux fichiers sur le serveur (cPanel → Gestionnaire de fichiers)

1. Restez dans le dossier de base du compte (ex. `/home/xxxx`), surtout **pas** dans `public_html`.
2. **+ Dossier** → nom : `publication-avocat-montreal` → ouvrez-le.
3. **+ Fichier** → `publication-avocat-montreal.php` → clic droit → **Edit** → collez tout le contenu de
   https://github.com/geoseohat/lumenjuris-site/blob/claude/avocat-montreal/avocat-montreal/outils/serveur/publication-avocat-montreal.php
   (bouton « Copy raw file ») → **Save Changes**.
4. **+ Fichier** → `reglages.php` → **Edit** → collez :

   ```php
   <?php
   return [
       'jeton_github' => 'COLLER_LE_JETON_ICI',
       'wordpress' => '',
   ];
   ```

   Remplacez `COLLER_LE_JETON_ICI` par le jeton (gardez les apostrophes) → **Save Changes**.
5. Clic droit sur `reglages.php` → **Change Permissions** → `600`.

## Étape 3 – Tâche programmée (cPanel → Tâches Cron)

1. **Paramètre commun** : « Toutes les 15 minutes » (`*/15 * * * *`).
2. **Commande** (remplacez `xxxx` par le nom du compte, visible en haut du Gestionnaire de fichiers) :

   ```
   /usr/local/bin/php /home/xxxx/publication-avocat-montreal/publication-avocat-montreal.php >> /home/xxxx/publication-avocat-montreal/journal.txt 2>&1
   ```

3. **Ajouter une nouvelle tâche Cron**.

## Vérifier

Après 15 minutes, dans le dossier `publication-avocat-montreal` :
- `dernier-passage.txt` doit dire « OK : GitHub lisible » ;
- `journal.txt` dit quelles fiches ont été publiées, sautées (doublon) ou refusées.

Si `journal.txt` dit « wp-load.php introuvable » ou « le WordPress trouvé est celui de … », indiquez le dossier
de WordPress d'avocat-montreal.ca dans `reglages.php`, par exemple `'wordpress' => '/home/xxxx/avocat-montreal.ca',`.

## Ce que le serveur fait, et ne fait pas

- Il crée seulement de nouvelles fiches d'annuaire (Directorist), publiées, avec leurs catégories et leur lieu
  existants. Il ne modifie ni ne supprime jamais rien d'autre.
- Avant chaque fiche, il cherche dans la base une fiche au même téléphone, au même nom ou à la même adresse :
  si elle existe, il saute la nouvelle.
- Il vide le cache WP Rocket de chaque nouvelle fiche.
- Le jeton GitHub ne permet que de lire le dépôt.
- Pour tout arrêter : supprimer la tâche Cron.
