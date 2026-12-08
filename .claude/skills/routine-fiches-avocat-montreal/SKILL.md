---
name: routine-fiches-avocat-montreal
description: Vérification quotidienne de 30 fiches de professionnels (avocats, cabinets, notaires, experts) de l'annuaire avocat-montreal.ca, et correction automatique des informations périmées par des « ordres » GitHub que le serveur applique dans WordPress. À utiliser pour la tâche planifiée de vérification des fiches, ou dès qu'il faut vérifier ou corriger des fiches de l'annuaire avocat-montreal.ca.
---

# Vérification et correction des fiches avocat-montreal.ca

Écris toujours en français simple. Travaille depuis la racine du dépôt, sur la branche
`claude/fiches-avocat-montreal` (fais `git pull origin claude/fiches-avocat-montreal` avant de commencer).
Tu n'envoies jamais rien directement au site, tu ne te connectes à aucun compte, tu n'envoies aucun email
et ne contactes aucun professionnel. Les corrections passent uniquement par les ordres de
`avocat-montreal/ordres/`, que le serveur exécute (voir `avocat-montreal/serveur/INSTALLATION.md`).

## Règle absolue : aucune demande d'autorisation

La tâche tourne sans personne devant l'écran. Toute demande d'autorisation la bloque et dérange Geoffrey.
L'outil de lecture de pages (WebFetch, ou l'agent web-fetch) demande une autorisation pour toute adresse
qui ne vient pas d'une recherche web de la session ou d'un rapport précédent de l'outil de lecture, même
si elle est écrite dans le message de la tâche ou dans un fichier. Donc :
- ne lis **jamais** une page de avocat-montreal.ca, par aucun moyen (ni WebFetch, ni curl, ni autre) :
  tout ce qui vient du site se trouve dans le dépôt, dossier `avocat-montreal/export/`, déposé par le serveur ;
- pour toute autre page (site du professionnel, Barreau, Chambre des notaires, Registraire), fais d'abord
  une recherche web (WebSearch) et ne donne à l'outil de lecture que des adresses exactes apparues dans
  les résultats de cette recherche ou dans un rapport précédent de l'outil de lecture ;
- ne donne jamais à l'outil de lecture une adresse lue dans l'export (par exemple le site web affiché sur
  la fiche), sauf si elle est aussi apparue dans une recherche web ;
- n'invente, ne raccourcis et ne modifie jamais une adresse ; si une lecture échoue ou est refusée, ne la
  redemande pas et passe à la suite.

## Fichiers de mémoire (Google Drive)

Dossier d'ID `1bp37YONxVriXFmEV6tZHhXk0WHms0ib7` (recherche par parentId et titre ; s'il y en a plusieurs
du même titre, prends le plus récent). Lis-les EN ENTIER avant toute action.

**Fichier 1 : « Fiches à corriger – avocat-montreal ».** Colonnes exactes, dans cet ordre :
Date vérification, Type, Nom de la fiche, URL fiche, Champ, Valeur sur la fiche, Valeur trouvée,
Source (URL), Confiance, Statut, Ordre (GitHub).
Type : avocat, cabinet, notaire, expert. Confiance : élevée (site du professionnel ou de son cabinet,
répertoire officiel de son ordre, Registraire des entreprises), moyenne (fiche Google ou deux annuaires
concordants). Statut : ordre envoyé, corrigé automatiquement, à corriger (Geoffrey), corrigé, ignoré.
« Ordre (GitHub) » contient le nom du fichier d'ordre, ou reste vide.
Ne modifie jamais une ligne que Geoffrey a passée en corrigé ou ignoré. N'ajoute pas un écart déjà présent
pour la même URL et le même champ avec un statut ordre envoyé ou à corriger (Geoffrey).

**Fichier 2 : « Journal vérification – avocat-montreal ».** Colonnes exactes : Date, Sous-plan du site,
Position de départ, Position de fin, Fiches vérifiées, Fiches à jour, Fiches à corriger,
Fiches non vérifiables, Remarques. Une ligne par passage ; elle sert à reprendre là où on s'est arrêté.

**Mise à jour** : l'outil Drive ne modifie pas les cellules. Lis le fichier en entier, recrée un CSV
complet avec exactement ses colonnes (anciennes lignes mises à jour plus les nouvelles), crée-le dans le même
dossier avec le même titre (contentMimeType text/csv, disableConversionToGoogleType true), vérifie avec
read_file_content qu'il est lisible et qu'il a au moins autant de lignes qu'avant, puis mets l'ancien à la
corbeille. Ne perds jamais une ligne. Si un fichier manque, recrée-le avec ses colonnes et signale-le.
Si le fichier 1 n'a pas encore la colonne « Ordre (GitHub) », ajoute-la (vide pour les anciennes lignes).

## Étape 1 : résultats du serveur

Lis le fichier du dépôt `avocat-montreal/export/resultats.json` (avec l'outil Read, après le `git pull`).
Ses ordres sont dans `ordres`, rangés par nom de fichier sans `.json` ; `maj` donne la date du dernier
passage du serveur. Pour chaque ligne du fichier 1 au statut « ordre envoyé », cherche son ordre :
- statut `fait` : passe la ligne en « corrigé automatiquement » ;
- statut `manuel`, `refusé`, ou `erreur` avec 3 essais : passe-la en « à corriger (Geoffrey) » et recopie
  le message du serveur au début de « Valeur trouvée » entre crochets ;
- statut `essai` : le serveur est en mode essai, laisse « ordre envoyé » et signale-le dans le rapport.
Si le fichier est absent : le serveur n'a pas encore été mis à jour (voir INSTALLATION.md). Laisse les
lignes telles quelles. Si `maj` a plus de 2 jours, ou si un ordre a plus de 3 jours sans résultat, signale
dans le rapport que la tâche Cron du serveur ne semble pas tourner.

## Étape 2 : les 30 fiches du jour

Lis `avocat-montreal/export/index.json` : il donne, pour chaque type de fiche (`at_biz_dir`, `am_notaire`,
`am_expert`, dans cet ordre de rotation), le nombre de fiches et les fichiers de paquets avec leurs
positions (`de`, `a`). Chaque fiche porte sa `position` (à partir de 1, dans l'ordre des identifiants).

**Si `index.json` est absent ou date de plus de 3 jours** : ne vérifie aucune fiche et ne lis aucune page.
Écris quand même la ligne du journal (0 fiche, position inchangée, remarque « export du serveur absent ou
périmé ») et dis à Geoffrey dans le rapport d'installer la mise à jour du serveur
(`avocat-montreal/serveur/INSTALLATION.md`).

Sinon, reprends au type et à la position qui suivent la « Position de fin » de la dernière ligne du journal
dont la colonne « Sous-plan du site » commence par `export` (positions comptées à partir de 1). Aucune ligne
de ce genre : type `at_biz_dir`, position 1. Type terminé : le suivant ; après le dernier, retour au premier.
Prends les 30 fiches suivantes dans les fichiers de paquets concernés (outil Read).

## Étape 3 : vérifier chaque fiche

Les informations de la fiche sont celles de l'export : `titre`, `url`, `slug`, `champs` (valeurs exactes
enregistrées dans WordPress : par exemple `_phone`, `_address`, `_email`, `_website`), `termes` et `texte`.
Ignore contact@avocat-montreal.ca (courriel de l'annuaire). Un guillemet droit dans une adresse
(`rue de l"Avenir`) est une apostrophe mal importée.

Cherche les informations actuelles (WebSearch, puis WebFetch seulement sur des adresses des résultats),
par ordre de fiabilité : site du
professionnel ou de son cabinet ; répertoire de son ordre (Barreau du Québec « Trouver un avocat »,
Chambre des notaires du Québec, ordre de l'expert) ; Registraire des entreprises du Québec ; fiche Google ;
autres annuaires seulement en appui. Quelques recherches au plus par fiche.

Un écart n'est retenu que s'il est prouvé par une source de confiance élevée, ou par deux sources moyennes
concordantes. Un annuaire tiers seul ne suffit jamais. Les différences de forme (abréviations, format du
téléphone, accents, majuscules) ne sont pas des écarts. Sans source fiable : fiche non vérifiable, rien à noter.

## Étape 4 : corriger

**Ordre automatique** (fichier dans `avocat-montreal/ordres/`, statut Drive « ordre envoyé ») seulement si
TOUT est vrai :
- confiance élevée ;
- champ parmi Téléphone, Adresse, Courriel, Site web, Cabinet ;
- `ancienne_valeur` est la valeur exacte de l'export (`champs`), recopiée telle quelle ; `url` et `slug`
  sont ceux de l'export ;
- la nouvelle valeur est complète (adresse avec numéro, rue et ville ; téléphone à 10 chiffres ; site web
  qui répond) ;
- aucun ordre antérieur pour la même URL et le même champ n'a été refusé par le serveur (`manuel`, `refusé`,
  ou `erreur` avec 3 essais), et Geoffrey n'a pas passé la ligne en « corrigé » ou « ignoré ».

**Lignes jamais envoyées** : une ligne « à corriger (Geoffrey) » qui ne l'est que parce que l'envoi GitHub
avait échoué (« Valeur trouvée » commence par `[ordre préparé mais non envoyé`) est renvoyée en ordre
automatique au passage suivant si elle remplit les conditions ci-dessus : écris l'ordre, enlève la mention
entre crochets et passe la ligne en « ordre envoyé ».

**Professionnel parti dans un autre cabinet** : si son nouveau cabinet (son site officiel) ou le répertoire
du Barreau le prouve, envoie un ordre automatique pour chaque champ concerné (Cabinet, Adresse, Téléphone,
Courriel, Site web) avec les coordonnées du nouveau cabinet. Seul le changement de nom de la fiche (champ
« Nom ») reste pour Geoffrey.

**Apostrophe mal affichée** : si une adresse affiche un guillemet droit à la place d'une apostrophe
(« rue de l"Avenir »), envoie un ordre Adresse qui remplace la valeur affichée par la même adresse avec
l'apostrophe, complétée si une source élevée le permet.

**Ordre de dépublication** (`"action": "depublier"`) seulement si une source officielle ou le site du cabinet
dit explicitement que le professionnel n'exerce plus (non inscrit au tableau, retraite annoncée, départ
sans nouveau cabinet). Une simple absence de résultat dans une recherche ne suffit jamais. Ne spécule pas
sur la raison.

**Tout le reste** va seulement dans le fichier Drive, statut « à corriger (Geoffrey) » : confiance moyenne,
changement de nom, domaines de pratique, année d'inscription, fiche en double (champ « Doublon », autre URL
dans Valeur trouvée ; l'export permet de repérer les doublons), départ d'un cabinet sans preuve du nouveau
cabinet, numéro général du cabinet différent d'une ligne directe, sources qui se contredisent, radiation
passée sans preuve de la situation actuelle.

Format des ordres : voir `avocat-montreal/ordres/LISEZMOI.md`. Nom du fichier :
`AAAA-MM-JJ-NNN-<slug>-<champ-sans-accent>.json` (NNN = 001, 002… dans la journée ; `slug` = dernier segment
de l'URL de la fiche). JSON valide, UTF-8, sans HTML. Vérifie chaque fichier avec `python3 -m json.tool`.
Ne modifie ni ne supprime jamais un ordre existant.

Enregistre :
`git add avocat-montreal/ordres && git commit -m "Fiches avocat-montreal : corrections du <date>" && git push origin claude/fiches-avocat-montreal`
(sans commit s'il n'y a aucun ordre ; en cas d'erreur réseau, réessaie jusqu'à 4 fois en attendant 2, 4, 8
puis 16 s ; si le push est refusé parce que la branche a avancé : `git pull --rebase origin
claude/fiches-avocat-montreal` puis repousse). Si le push échoue définitivement, passe les lignes du jour en
« à corriger (Geoffrey) » au lieu de « ordre envoyé » et signale-le.

## Étape 5 : fichiers Drive et rapport

Fichier 1 : écarts du jour et changements de statut de l'étape 1. Fichier 2 : ligne du jour (« Sous-plan du
site » = `export ` suivi du type, par exemple `export at_biz_dir` ; position de départ, position de fin
réellement atteinte, compteurs), même si rien n'a changé. Si le web est bloqué, écris quand même la ligne
avec la position atteinte.

Si quelque chose attend Geoffrey ou si la tâche n'a pas pu tourner normalement, envoie-lui aussi une
notification (PushNotification) avec le résumé.

Rapport final court, en français, sans liste à tirets : fiches vérifiées, à jour, non vérifiables ;
corrections envoyées au serveur ; corrections confirmées par le serveur depuis la veille ; corrections qui
attendent Geoffrey (nom, champ, ancienne et nouvelle valeur) ; tout problème (serveur muet, mode essai,
push impossible). Termine par une phrase qui dit exactement ce que Geoffrey doit faire aujourd'hui, ou
« rien à faire aujourd'hui » si aucune ligne n'attend Geoffrey.
