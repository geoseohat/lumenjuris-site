# Ordres de correction des fiches avocat-montreal.ca

Un fichier JSON par correction, écrit par la tâche planifiée cloud et exécuté par le serveur
(voir `../serveur/verification-fiches.php`). Nom : `AAAA-MM-JJ-NNN-<slug>-<champ>.json`.
Un ordre déjà exécuté n'est jamais rejoué. Ne modifiez pas un ordre existant : écrivez-en un nouveau.

Remplacer une valeur :

```json
{
  "action": "remplacer",
  "url": "https://avocat-montreal.ca/avocat/lampron-avocats/",
  "slug": "lampron-avocats",
  "champ": "Téléphone",
  "ancienne_valeur": "450 305-0122",
  "nouvelle_valeur": "450 555-0101",
  "source": "https://lampronavocats.ca/contact/",
  "confiance": "élevée",
  "date": "2026-12-04"
}
```

Repasser une fiche en brouillon (confiance élevée obligatoire) :

```json
{
  "action": "depublier",
  "url": "https://avocat-montreal.ca/avocat/exemple/",
  "slug": "exemple",
  "raison": "n'exerce plus selon le répertoire du Barreau du Québec",
  "source": "https://...",
  "confiance": "élevée",
  "date": "2026-12-04"
}
```
