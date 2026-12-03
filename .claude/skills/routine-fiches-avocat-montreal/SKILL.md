---
name: routine-fiches-avocat-montreal
description: Ajouter les fiches du jour (10 par passage par défaut) de professionnels du droit (cabinets d'avocats, avocats autonomes, notaires, médiateurs) du Québec et du Canada sur l'annuaire avocat-montreal.ca, avec une description unique par fiche, par le chemin preparer → rechercher → rédiger → controler → envoyer → git push. La routine n'écrit jamais au site : le serveur publie les ordres poussés sur GitHub. À utiliser pour la routine quotidienne avocat-montreal ou dès qu'il faut ajouter des professionnels à cet annuaire.
---

# Fiches du jour pour avocat-montreal.ca

Même technique que les modèles de contrat Lumen Juris : **la routine n'envoie rien au site**. Elle prépare
les fiches, les contrôle, écrit un « ordre » dans `avocat-montreal/ordres/` et le pousse sur GitHub
(branche `claude/avocat-montreal`). Le serveur de l'hébergeur lit l'ordre toutes les 15 minutes, vérifie
lui-même les doublons dans la base, puis publie les fiches (`outils/serveur/publication-avocat-montreal.php`).
N'essayez jamais d'écrire au site par l'API REST, curl ou un navigateur.

Travaillez depuis la racine du dépôt, sur la branche `claude/avocat-montreal`.

## Combien de fiches

**10 par passage**, sauf si les instructions de la routine fixent un autre nombre (ligne `NOMBRE : n`).
Mieux vaut 7 fiches vérifiées que 10 dont une douteuse. Un passage = un seul ordre.

## Les étapes

1. **Préparer** : `python avocat-montreal/outils/fiches.py preparer`.
   Affiche le dossier du jour, les villes et domaines des 7 derniers jours (à éviter), le compte rendu du
   serveur s'il est lisible (fiches publiées, doublons, erreurs, nombre de fiches par catégorie et par lieu),
   et le modèle de fiche. Si des fiches ont déjà été envoyées aujourd'hui, arrêtez-vous : c'est fait.

2. **Choisir les zones du jour** : environ 7 fiches au Québec et 3 ailleurs au Canada (Ontario,
   Nouveau-Brunswick, Manitoba, Alberta, Colombie-Britannique…, en priorité les cabinets qui servent en
   français). Prenez d'abord les lieux et les domaines qui ont le moins de fiches, et des villes différentes
   de celles des 7 derniers jours.

3. **Rechercher et vérifier** (WebSearch puis WebFetch). De vrais professionnels en activité. Ouvrez leur site
   officiel (ou, à défaut, le répertoire officiel de leur ordre professionnel) et ne relevez que ce qui y est
   écrit : nom exact, adresse complète du bureau, code postal, téléphone, site web, email professionnel s'il
   est affiché, domaines de pratique, langues, clientèle. **N'inventez jamais rien.** Adresse ou téléphone
   invérifiable : écartez. Écartez aussi les annuaires, agrégateurs, pages mortes, cabinets fermés.

4. **Doublons, avant de rédiger** :
   `python avocat-montreal/outils/fiches.py verifier "Nom" --tel "418 555-1234" --site https://…`
   puis WebFetch sur l'adresse de recherche affichée (`…/wp-json/wp/v2/at_biz_dir?search=Nom…`) avec la
   consigne « liste les titres trouvés ». Cherchez aussi par le nom de famille de l'avocat seul. Si une fiche
   existe déjà pour ce bureau, passez au suivant. Un autre bureau d'un cabinet déjà présent est permis si
   l'adresse et la ville sont différentes : titre « Nom du cabinet – Ville ».

5. **Rédiger** un fichier JSON par fiche dans le dossier du jour (`avocat-montreal/fiches/AAAA-MM-JJ/<slug>.json`),
   au format affiché par `preparer` (voir « Rédaction »).

6. **Contrôler** : `python avocat-montreal/outils/fiches.py controler`, corrigez jusqu'à 0 erreur.
   Une fiche impossible à corriger : supprimez son fichier.

7. **Envoyer** : `python avocat-montreal/outils/fiches.py envoyer` (écrit l'ordre et le journal, range les fiches
   dans `envoyees/`).

8. **Enregistrer** : `git add avocat-montreal && git commit -m "Fiches du jour : n fiches" && git push origin claude/avocat-montreal`
   (en cas d'erreur réseau, réessayez jusqu'à 4 fois en attendant 2, 4, 8 puis 16 s). Le serveur publie dans
   les 15 minutes ; le résultat (adresses des fiches, doublons sautés) apparaît au `preparer` suivant.

## Rédaction

- `titre` : nom officiel, sans « Me » devant un nom de cabinet. Avocat autonome : « Me Prénom Nom, avocat(e) »
  ou le nom de son cabinet tel qu'il l'écrit.
- `description_html` : **150 à 250 mots, 2 ou 3 `<p>`**, en français, écrite entièrement par vous à partir des
  faits vérifiés : qui ils sont, où est le bureau et quelle région il sert, les types de dossiers concrets, la
  clientèle, les langues, ce qui les distingue selon leur propre site. Mentionnez naturellement la ville et un
  ou deux domaines de droit, sans répétition forcée.
- **Unique** : aucune phrase recopiée du site du cabinet ; aucune tournure reprise d'une autre fiche (le
  contrôle refuse toute suite de 8 mots commune avec une fiche déjà envoyée, et deux fiches qui commencent
  pareil). Variez l'entrée en matière : par la ville, par la clientèle, par un type de dossier, par l'historique
  du bureau s'il est écrit sur leur site…
- Ton neutre d'annuaire : pas de superlatif, pas de promesse de résultat, pas de note ni d'avis, pas de prix,
  pas d'année ou de distinction absente de leur site, pas de point d'exclamation.
- `telephone` au format `514 555-1234` ; `code_postal` au format `H2X 1Y4` ; `province` en code à 2 lettres.
- `categories` : 1 à 6 parmi la liste affichée par `preparer`, celles qui correspondent vraiment à leur pratique.
  Écrivez-les sans « Avocat en » (ex. « Droit de la famille »).
- `lieu` : un lieu existant (liste affichée par `preparer`) : la ville si elle existe, sinon la région
  administrative du Québec, sinon « Ontario » ou « Autres provinces ». Hors Québec, un lieu inconnu devient
  « Autres provinces » ; au Québec, un lieu inconnu fait refuser la fiche par le serveur.
- `source` : l'adresse de la page où l'adresse et le téléphone ont été lus ; `verifie_le` : la date du jour.

## Rapport final

Court, en français simple, sans liste à tirets, pour Geoffrey (il n'est pas développeur) : nombre de fiches
envoyées sur le nombre prévu (et pourquoi s'il en manque), pour chacune le nom et la ville ; le résultat du
passage précédent affiché par `preparer` (fiches publiées avec leur adresse, doublons sautés, erreurs) ;
tout problème. Terminez par ce que Geoffrey doit faire (en général : rien).

## En cas de problème

- Compte rendu du serveur « illisible depuis ici » : normal si l'environnement cloud n'a pas accès au site.
  Pas bloquant : le serveur vérifie lui-même les doublons.
- Un ordre « en ERREUR » ou « pas encore traité » depuis plus d'un jour : recopiez le message dans le rapport
  et dites à Geoffrey de regarder `journal.txt` dans le dossier `publication-avocat-montreal` du serveur (cPanel).
- `git push` refusé parce que la branche a avancé : `git pull --rebase origin claude/avocat-montreal`, puis repoussez.
