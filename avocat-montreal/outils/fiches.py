# -*- coding: utf-8 -*-
"""Fiches du jour pour l'annuaire avocat-montreal.ca (routine cloud).

Même technique que les modèles de contrat Lumen Juris : la routine n'envoie RIEN au site.
Elle prépare les fiches, les contrôle, puis écrit un « ordre » dans avocat-montreal/ordres/.
Une fois l'ordre poussé sur GitHub (branche claude/avocat-montreal), le serveur l'exécute
(outils/serveur/publication-avocat-montreal.php, tâche programmée du cPanel) et publie les fiches.

Commandes (depuis la racine du dépôt) :
  python avocat-montreal/outils/fiches.py preparer
  python avocat-montreal/outils/fiches.py verifier "Nom du cabinet" [--tel "418 555-1234"] [--site https://...]
  python avocat-montreal/outils/fiches.py controler
  python avocat-montreal/outils/fiches.py envoyer
"""
import csv
import io
import json
import re
import sys
import unicodedata
import urllib.request
from datetime import date, datetime, timedelta
from pathlib import Path

sys.stdout = io.TextIOWrapper(sys.stdout.buffer, encoding="utf-8")

RACINE = Path(__file__).resolve().parents[1]          # avocat-montreal/
FICHES = RACINE / "fiches"
ORDRES = RACINE / "ordres"
JOURNAL = RACINE / "journal-fiches.csv"
JOURNAL_ROUTINE = RACINE / "journal-routine.txt"
RESULTATS_URL = "https://avocat-montreal.ca/wp-content/uploads/avocat-montreal-publication/resultats.json"
COLONNES = ["date", "ordre", "titre", "ville", "province", "telephone", "site_web", "adresse", "categories", "lieu"]

NOMBRE_PAR_DEFAUT = 10
MOTS_MIN, MOTS_MAX = 150, 250

# Catégories existantes sur le site (relevé du 3 déc. 2026). Le serveur relit la liste exacte chaque jour.
CATEGORIES = [
    "Droit civil", "Droit des affaires", "Droit commercial", "Droit de la famille", "Droit administratif",
    "Droit immobilier", "Droit du travail", "Droit criminel", "Droit de la personne",
    "Droit de la construction", "Droit des assurances", "Droit de l'immigration", "Droit municipal",
    "Droit fiscal",
]
# Lieux existants (extrait). Hors Québec : « Ontario » ou « Autres provinces ».
LIEUX = [
    "Montréal", "Québec", "Longueuil", "Laval", "Terrebonne", "Estrie", "Gatineau", "Ontario", "Joliette",
    "Beauharnois", "Bedford", "Saint-Hyacinthe", "Saguenay–Lac-Saint-Jean", "Centre-du-Québec",
    "Abitibi-Témiscamingue", "Autres provinces", "Bas-Saint-Laurent", "Chaudière-Appalaches", "Côte-Nord",
    "Gaspésie", "Iberville",
]
PROVINCES = {"QC", "ON", "NB", "NS", "PE", "NL", "MB", "SK", "AB", "BC", "YT", "NT", "NU"}
MOTS_INTERDITS = [
    "meilleur", "meilleure", "leader", "incontournable", "numéro un", "n°1", "n° 1", "réputé", "réputée",
    "renommé", "renommée", "excellence", "exceptionnel", "résultat garanti", "résultats garantis", "100 %",
    "100%", "sans risque", "succès assuré", "imbattable", "top ",
]
CHAMPS = ["titre", "description_html", "adresse", "ville", "province", "code_postal", "telephone",
          "email", "site_web", "categories", "lieu", "source", "verifie_le"]


def sans_accents(t):
    return "".join(c for c in unicodedata.normalize("NFD", t) if unicodedata.category(c) != "Mn")


def normaliser(t):
    t = sans_accents(re.sub(r"<[^>]+>", " ", str(t))).lower().replace("’", " ").replace("'", " ")
    t = re.sub(r"[^a-z0-9]+", " ", t)
    t = re.sub(r"\b(s ?e ?n ?c ?r ?l|s ?e ?n ?c|s ?r ?l|l ?l ?p|inc|ltee|limitee|avocats?|avocates?|notaires?|"
               r"cabinet|me|et|associes?|associees?|les|le|la|du|de|des|d)\b", " ", t)
    return re.sub(r"\s+", " ", t).strip()


def chiffres_tel(t):
    c = re.sub(r"\D+", "", str(t or ""))
    if len(c) == 11 and c.startswith("1"):
        c = c[1:]
    return c if len(c) == 10 else ""


def domaine(url):
    m = re.match(r"^(?:https?://)?(?:www\.)?([^/:?#]+)", str(url or "").strip().lower())
    return m.group(1) if m and "." in m.group(1) else ""


def mots(html):
    return re.findall(r"[\wÀ-ÿ’'-]+", re.sub(r"<[^>]+>", " ", html))


def lire_journal():
    if not JOURNAL.exists():
        return []
    with JOURNAL.open(encoding="utf-8", newline="") as f:
        return list(csv.DictReader(f))


def descriptions_envoyees():
    """Descriptions de tous les ordres déjà écrits (pour éviter les phrases reprises d'une fiche à l'autre)."""
    out = []
    for p in sorted(ORDRES.glob("*.json")):
        try:
            for fi in json.loads(p.read_text(encoding="utf-8")).get("fiches", []):
                out.append((fi.get("titre", "?"), fi.get("description_html", "")))
        except (ValueError, OSError):
            pass
    return out


def dossier_du_jour():
    d = FICHES / date.today().isoformat()
    d.mkdir(parents=True, exist_ok=True)
    return d


def fiches_du_jour():
    d = dossier_du_jour()
    return [(p, json.loads(p.read_text(encoding="utf-8"))) for p in sorted(d.glob("*.json"))]


def resultats_serveur():
    try:
        r = urllib.request.Request(RESULTATS_URL, headers={"User-Agent": "Mozilla/5.0 (avocat-montreal routine)"})
        with urllib.request.urlopen(r, timeout=30) as resp:
            return json.loads(resp.read().decode("utf-8")), None
    except Exception as e:  # réseau fermé depuis le cloud : ce n'est pas bloquant
        return None, str(e)[:120]


# ---------------------------------------------------------------- commandes

def preparer():
    d = dossier_du_jour()
    print(f"Dossier du jour : {d.relative_to(RACINE.parent).as_posix()}")
    deja = list(d.glob("*.json"))
    if deja:
        print(f"  {len(deja)} fiche(s) préparée(s) mais pas encore envoyée(s) (reprise) : " + ", ".join(p.stem for p in deja))
    parties = list((d / "envoyees").glob("*.json"))
    if parties:
        print(f"  {len(parties)} fiche(s) déjà envoyée(s) aujourd'hui : la routine du jour est faite, ne recommencez pas.")

    journal = lire_journal()
    print(f"\nFiches déjà envoyées au serveur depuis le début : {len(journal)}")
    limite = (date.today() - timedelta(days=7)).isoformat()
    recents = [l for l in journal if l["date"] >= limite]
    if recents:
        villes = sorted({l["ville"] for l in recents})
        cats = {}
        for l in recents:
            for c in l["categories"].split(" | "):
                cats[c] = cats.get(c, 0) + 1
        print("  villes des 7 derniers jours (à éviter aujourd'hui) : " + ", ".join(villes))
        print("  domaines des 7 derniers jours : " + ", ".join(f"{c} ({n})" for c, n in sorted(cats.items(), key=lambda x: -x[1])))

    res, err = resultats_serveur()
    if res is None:
        print(f"\nCompte rendu du serveur : illisible depuis ici ({err}). Ce n'est pas bloquant :"
              " le serveur refait lui-même la vérification des doublons avant de publier.")
        print("\nCatégories utilisables : " + " ; ".join(CATEGORIES))
        print("Lieux utilisables (extrait) : " + " ; ".join(LIEUX))
    else:
        print(f"\nCompte rendu du serveur (mis à jour le {res.get('maj', '?')}) :")
        for oid, o in sorted(res.get("ordres", {}).items())[-3:]:
            fi = o.get("fiches", {}).values() if isinstance(o.get("fiches"), dict) else o.get("fiches", [])
            fi = list(fi)
            pub = [f for f in fi if f.get("statut") == "publiee"]
            dbl = [f for f in fi if f.get("statut") == "doublon"]
            errs = [f for f in fi if f.get("statut") == "erreur"]
            print(f"  ordre {oid} : {o.get('statut')} — {len(pub)} publiée(s), {len(dbl)} doublon(s), {len(errs)} erreur(s)"
                  + (f" — {o.get('message')}" if o.get("message") else ""))
            for f in pub:
                print(f"    publiée : {f.get('titre')} {f.get('lien')}")
            for f in dbl:
                print(f"    doublon : {f.get('titre')} ({f.get('raison')}, {f.get('lien_existant')})")
            for f in errs:
                print(f"    ERREUR : {f.get('titre')} : {f.get('message')}")
        tax = res.get("taxonomies") or {}
        if tax:
            print(f"\nFiches publiées sur le site : {tax.get('total_fiches')}")
            cats = sorted(tax.get("categories", []), key=lambda c: c["fiches"])
            lieux = sorted(tax.get("lieux", []), key=lambda c: c["fiches"])
            print("Catégories (de la moins fournie à la plus fournie) : "
                  + " ; ".join(f"{c['nom']} ({c['fiches']})" for c in cats))
            print("Lieux (du moins fourni au plus fourni) : " + " ; ".join(f"{c['nom']} ({c['fiches']})" for c in lieux))
    attente = [p.stem for p in ORDRES.glob("*.json")]
    if res is not None:
        attente = [o for o in attente if res.get("ordres", {}).get(o, {}).get("statut") != "fait"]
        if attente:
            print("\nOrdres pas encore traités par le serveur : " + ", ".join(sorted(attente)))

    print("\nModèle de fiche (un fichier JSON par fiche dans le dossier du jour) :")
    print(json.dumps({
        "titre": "Nom officiel du cabinet (– Ville si bureau secondaire)",
        "description_html": "<p>…</p><p>…</p>",
        "adresse": "865, boulevard Laure, Sept-Îles (Québec) G4R 1Y6",
        "ville": "Sept-Îles", "province": "QC", "code_postal": "G4R 1Y6",
        "telephone": "418 962-9775", "email": "", "site_web": "https://…",
        "categories": ["Droit de la famille", "Droit civil"], "lieu": "Côte-Nord",
        "source": "https://… (page où l'adresse et le téléphone ont été vérifiés)",
        "verifie_le": date.today().isoformat(),
    }, ensure_ascii=False, indent=1))


def verifier(argv):
    if not argv:
        print('usage : verifier "Nom" [--tel …] [--site …]')
        sys.exit(2)
    nom = argv[0]
    tel = argv[argv.index("--tel") + 1] if "--tel" in argv else ""
    site = argv[argv.index("--site") + 1] if "--site" in argv else ""
    n, c, dm = normaliser(nom), chiffres_tel(tel), domaine(site)
    trouves = []
    lignes = lire_journal() + [
        {"titre": f.get("titre", ""), "telephone": f.get("telephone", ""), "site_web": f.get("site_web", ""),
         "ville": f.get("ville", ""), "date": "aujourd'hui"} for _, f in fiches_du_jour()]
    for l in lignes:
        if n and normaliser(l["titre"]) == n:
            trouves.append(f"même nom : {l['titre']} ({l['ville']}, {l['date']})")
        elif c and chiffres_tel(l["telephone"]) == c:
            trouves.append(f"même téléphone : {l['titre']} ({l['ville']}, {l['date']})")
        elif dm and domaine(l["site_web"]) == dm:
            trouves.append(f"même site web (autre bureau possible si l'adresse diffère) : {l['titre']} ({l['ville']}, {l['date']})")
    if trouves:
        print("DÉJÀ ENVOYÉ PAR LA ROUTINE :")
        for t in trouves:
            print("  " + t)
    else:
        print("Pas dans le journal de la routine.")
    print("Vérifiez aussi sur le site avec WebFetch : https://avocat-montreal.ca/wp-json/wp/v2/at_biz_dir?search="
          + urllib.request.quote(nom) + "&_fields=id,title,link")


def controler(silencieux=False):
    fiches = fiches_du_jour()
    erreurs, alertes = [], []
    if not fiches:
        erreurs.append("aucune fiche dans le dossier du jour")
    journal = lire_journal()
    noms_j = {normaliser(l["titre"]): l for l in journal}
    tels_j = {chiffres_tel(l["telephone"]): l for l in journal if chiffres_tel(l["telephone"])}
    anciennes = descriptions_envoyees()
    vus_noms, vus_tels, vus_adr = {}, {}, {}
    adr_j = {normaliser(l["adresse"]): l for l in journal if len(normaliser(l["adresse"])) >= 8}
    debuts = {" ".join(mots(d)[:6]).lower(): t for t, d in anciennes}
    for p, f in fiches:
        nom = p.stem
        def err(m):
            erreurs.append(f"{nom} : {m}")
        manquants = [k for k in CHAMPS if k not in f]
        if manquants:
            err("champs manquants : " + ", ".join(manquants))
            continue
        for k in ["titre", "description_html", "adresse", "ville", "province", "telephone", "lieu", "source"]:
            if not str(f[k]).strip():
                err(f"« {k} » est vide")
        if str(f["province"]).upper() not in PROVINCES:
            err(f"province « {f['province']} » inconnue (code à 2 lettres : QC, ON, NB…)")
        if not re.fullmatch(r"\d{3} \d{3}-\d{4}", str(f["telephone"])):
            err(f"téléphone « {f['telephone']} » : format attendu 514 555-1234")
        if f["code_postal"] and not re.fullmatch(r"[A-Z]\d[A-Z] \d[A-Z]\d", str(f["code_postal"])):
            err(f"code postal « {f['code_postal']} » : format attendu G4R 1Y6")
        if f["site_web"] and not re.match(r"^https?://[^\s/]+\.[^\s]+$", f["site_web"]):
            err("site_web invalide")
        if f["email"] and not re.fullmatch(r"[^@\s]+@[^@\s]+\.[a-z]{2,}", f["email"], re.I):
            err("email invalide")
        if not str(f["source"]).startswith("http"):
            err("« source » doit être l'adresse de la page où les coordonnées ont été vérifiées")
        cats = f["categories"] if isinstance(f["categories"], list) else []
        if not 1 <= len(cats) <= 6:
            err("1 à 6 catégories")
        inconnues = [c for c in cats if normaliser(c) not in {normaliser(x) for x in CATEGORIES}]
        if inconnues:
            alertes.append(f"{nom} : catégorie(s) hors liste connue {inconnues} (le serveur ignorera celles qui n'existent pas)")
        if normaliser(f["lieu"]) not in {normaliser(x) for x in LIEUX}:
            alertes.append(f"{nom} : lieu « {f['lieu']} » hors liste connue (hors Québec, le serveur le remplace par « Autres provinces » ; au Québec, la fiche sera refusée s'il n'existe pas)")

        d = f["description_html"]
        texte = re.sub(r"<[^>]+>", " ", d)
        n_mots = len(mots(d))
        if not MOTS_MIN <= n_mots <= MOTS_MAX:
            err(f"description de {n_mots} mots (attendu {MOTS_MIN} à {MOTS_MAX})")
        n_p = len(re.findall(r"<p>", d))
        if not 2 <= n_p <= 3 or re.search(r"<(?!/?(p|strong)>)[^>]+>", d):
            err("description : 2 ou 3 paragraphes <p>, sans autre balise que <strong>")
        bas = " " + sans_accents(texte.lower()) + " "
        for m in MOTS_INTERDITS:
            if " " + sans_accents(m.lower()) in bas:
                err(f"mot interdit dans la description : « {m.strip()} »")
        if "!" in texte:
            err("point d'exclamation dans la description")
        if f["ville"] and sans_accents(f["ville"].lower()) not in bas:
            alertes.append(f"{nom} : la ville n'apparaît pas dans la description")

        # Unicité : aucune suite de 8 mots commune avec une autre fiche (gabarit répété).
        m8 = [w.lower() for w in mots(d)]
        mes8 = {" ".join(m8[i:i + 8]) for i in range(len(m8) - 7)}
        autres = anciennes + [(g["titre"], g["description_html"]) for q, g in fiches if q != p]
        for titre, autre in autres:
            a = [w.lower() for w in mots(autre)]
            commun = mes8 & {" ".join(a[i:i + 8]) for i in range(len(a) - 7)}
            if commun:
                err(f"phrase en commun avec « {titre} » : « {sorted(commun)[0]} … » — réécrivez")
                break
        debut = " ".join(mots(d)[:6]).lower()
        if debut in debuts:
            err(f"la description commence comme celle de « {debuts[debut]} » : variez l'entrée en matière")

        # Doublons : journal de la routine et fiches du jour.
        n = normaliser(f["titre"])
        c = chiffres_tel(f["telephone"])
        if n in noms_j:
            err(f"déjà envoyé le {noms_j[n]['date']} ({noms_j[n]['titre']})")
        if c and c in tels_j:
            err(f"téléphone déjà envoyé le {tels_j[c]['date']} ({tels_j[c]['titre']})")
        a = normaliser(f["adresse"])
        if len(a) >= 8 and a in adr_j:
            err(f"adresse déjà envoyée le {adr_j[a]['date']} ({adr_j[a]['titre']})")
        if n in vus_noms or (c and c in vus_tels) or (len(a) >= 8 and a in vus_adr):
            err(f"doublon avec la fiche du jour {vus_noms.get(n) or vus_tels.get(c) or vus_adr.get(a)}")
        vus_noms[n] = nom
        vus_adr[a] = nom
        if c:
            vus_tels[c] = nom

    if not silencieux or erreurs:
        print(f"Contrôle de {len(fiches)} fiche(s) : {len(erreurs)} erreur(s), {len(alertes)} alerte(s)")
        for e in erreurs:
            print("  ERREUR " + e)
        for a in alertes:
            print("  alerte " + a)
    return erreurs, fiches


def envoyer():
    erreurs, fiches = controler()
    if erreurs:
        print("\nRien n'est envoyé : corrigez les erreurs (ou supprimez la fiche fautive), puis relancez « envoyer ».")
        sys.exit(1)
    deja = {l["titre"] for l in lire_journal()}
    a_envoyer = [(p, f) for p, f in fiches if f["titre"] not in deja]
    if not a_envoyer:
        print("Toutes les fiches du jour sont déjà dans un ordre.")
        return
    if len(a_envoyer) > 20:
        print("Plus de 20 fiches : le serveur refusera l'ordre. Réduisez le nombre.")
        sys.exit(1)
    ORDRES.mkdir(parents=True, exist_ok=True)
    oid = f"{datetime.now():%Y%m%d-%H%M%S}-fiches-{len(a_envoyer)}"
    ordre = {"id": oid, "cree": f"{datetime.now():%Y-%m-%d %H:%M:%S}",
             "description": f"{len(a_envoyer)} nouvelles fiches",
             "fiches": [{k: f[k] for k in CHAMPS} for _, f in a_envoyer]}
    (ORDRES / f"{oid}.json").write_text(json.dumps(ordre, ensure_ascii=False, indent=1), encoding="utf-8")
    nouveau = not JOURNAL.exists()
    with JOURNAL.open("a", encoding="utf-8", newline="") as fj:
        w = csv.DictWriter(fj, fieldnames=COLONNES)
        if nouveau:
            w.writeheader()
        for _, f in a_envoyer:
            w.writerow({"date": date.today().isoformat(), "ordre": oid, "titre": f["titre"], "ville": f["ville"],
                        "province": f["province"], "telephone": f["telephone"], "site_web": f["site_web"],
                        "adresse": f["adresse"], "categories": " | ".join(f["categories"]), "lieu": f["lieu"]})
    with JOURNAL_ROUTINE.open("a", encoding="utf-8") as fr:
        fr.write(f"{datetime.now():%Y-%m-%d %H:%M} ordre {oid} : "
                 + ", ".join(f"{f['titre']} ({f['ville']})" for _, f in a_envoyer) + "\n")
    envoyees = dossier_du_jour() / "envoyees"
    envoyees.mkdir(exist_ok=True)
    for p, _ in a_envoyer:
        p.rename(envoyees / p.name)
    print(f"Ordre écrit : avocat-montreal/ordres/{oid}.json ({len(a_envoyer)} fiches)")
    print("Enregistrez-le maintenant : git add avocat-montreal && git commit -m \"Fiches du jour\" "
          "&& git push origin claude/avocat-montreal")
    print("Le serveur publiera les fiches dans les 15 minutes qui suivent l'envoi.")


if __name__ == "__main__":
    cmd = sys.argv[1] if len(sys.argv) > 1 else ""
    if cmd == "preparer":
        preparer()
    elif cmd == "verifier":
        verifier(sys.argv[2:])
    elif cmd == "controler":
        erreurs, _ = controler()
        sys.exit(1 if erreurs else 0)
    elif cmd == "envoyer":
        envoyer()
    else:
        print(__doc__)
        sys.exit(2)
