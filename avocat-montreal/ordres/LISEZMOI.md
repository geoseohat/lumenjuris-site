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

Ajouter un nouveau professionnel (confiance élevée obligatoire ; le serveur refuse s'il existe déjà une fiche
du même nom ou du même lien). `type` : `at_biz_dir` (avocat ou cabinet), `am_notaire` ou `am_expert`.
Nom du fichier : `AAAA-MM-JJ-NNN-<slug>-ajout.json`.

```json
{
  "action": "ajouter",
  "type": "at_biz_dir",
  "titre": "Cabinet Exemple Avocats",
  "slug": "cabinet-exemple-avocats",
  "champs": {
    "_address": "1000, rue Sherbrooke Ouest, bureau 2700, Montréal (Québec) H3A 3G4",
    "_phone": "514 555-0101",
    "_email": "info@exemple.ca",
    "_website": "https://exemple.ca/",
    "_am_source": "https://exemple.ca/equipe/"
  },
  "termes": {
    "at_biz_dir-category": ["Avocat en Droit de la famille", "Avocat en Droit civil"],
    "at_biz_dir-location": ["Montréal"]
  },
  "texte": "Cabinet d'avocats de Montréal… (1 à 3 phrases factuelles tirées de la source)",
  "source": "https://exemple.ca/equipe/",
  "confiance": "élevée",
  "date": "2026-12-31"
}
```

Pour un notaire ou un expert, `champs` contient `_address` (numéro et rue), `_am_ville`, `_am_ville_slug`,
`_am_cabinet`, `_am_titre` (Notaire, Parajuriste, Technicienne juridique…), `_phone`, `_email`, `_am_source`
et, si connu, `_am_langues` ; pas de `termes`, `texte` vide.
