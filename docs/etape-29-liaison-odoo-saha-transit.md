# Étape 29 — Liaison SILARIS ↔ Odoo SAHA TRANSIT

**Statut :** plan validé par Rahim le 15/12/2026, complété le 16/12/2026 (hébergement Odoo.sh acquis) — lot 1 en revue, lot 0 côté SAHA · **Relevé Odoo :** vérifié en lecture seule le 15/12/2026 · **Bascule :** 1er janvier 2027 · **Prérequis :** Étape 20 (intégration Odoo générique)

> Version 2. Remplace le cadrage initial du 15/12/2026 (copie conservée hors dépôt). Les décisions ci-dessous ont été prises par Rahim le 15/12/2026.

---

## 1. Principe

Odoo reste la comptabilité de SAHA : tiers, factures, FNE, paiements, paie. SILARIS devient l'outil des opérations : dossiers, étapes, cotations, demandes d'achat. Chaque information a **un seul maître** ; l'autre outil la reçoit.

| Information | Maître | Sens de la liaison |
|---|---|---|
| Clients, prospects, fournisseurs (y compris compagnies maritimes) | Odoo | Odoo → SILARIS |
| Dossiers de transit (compte analytique Odoo) | SILARIS | SILARIS → Odoo |
| Étapes et relances des dossiers | SILARIS | SILARIS → Odoo |
| Cotations | SILARIS | SILARIS → devis dans Ventes Odoo |
| Demandes d'achat (débours) | SILARIS | SILARIS → bon de commande dans Achats Odoo |
| Factures clients, numéro, FNE | Odoo | Odoo → SILARIS (lecture) |
| Factures fournisseurs, paiements, caisse, banque | Odoo | Odoo → SILARIS (lecture) |
| RH, paie, présences, congés | Odoo | hors liaison |

## 2. Relevé de l'Odoo SAHA (15/12/2026)

- **Instance** : `saha-transit.odoo.com`, Odoo 19 Enterprise en ligne, **en cours de transfert vers Odoo.sh** (abonnement Odoo.sh acquis le 16/12/2026 : le connecteur FNE DGI est un module Python, impossible à installer sur Odoo en ligne). Après transfert, l'adresse de la base change et la copie de test devient une branche de staging Odoo.sh. Société SAHA TRANSIT SARL, plan SYSCOHADA officiel (`l10n_syscohada`), XOF. Aucune taxe active (régime TEE).
- **Modules** : comptabilité complète (rapports, relances, immobilisations, budgets, lecture automatique des factures fournisseurs, Documents), Ventes et Achats installés mais quasi inutilisés (1 devis, 1 commande), RH complète (paie, présences, congés, 11 employés). Studio non installé ; les champs sur mesure et automatisations passent par le menu technique.
- **Dossier = compte analytique.** 203 dossiers typés : 121 EXP maritime export, 37 IMP maritime import, 41 TER terrestre (typés import), quelques IMP aérien et terrestre, IMM et VEH isolés. Derniers numéros : IMP2026058, EXP2026086, TER2026064. Plans : 5 maritime, 7 aérien, 9 terrestre, 10 divers.
- **Champs dossier** : référence BL/booking (verrouillée), BL définitif, type import/export, étape (ouvert, douane, livré, facturé, soldé) et sa date, navire, compagnie, date d'arrivée, date du BAE, n° de déclaration, conteneurs (modèle `x_saha_conteneur` : numéro, plomb, type) et documents (`x_saha_document`), tous deux vides ; synthèse calculée chaque nuit (produits, charges, marge, restes client et fournisseur).
- **Étapes** : renseignées sur 3 dossiers sur 203. Le suivi par étape n'est pas tenu dans Odoo.
- **Factures clients** : 226 en 2026, 203 rattachées à un dossier. Numérotation Odoo `FAC N°23 316 E0100/000456`, avoirs `RFVTE/2026/…`. Lignes sans article : débours en 4711xx, honoraires en 706100, analytique du dossier à 100 %.
- **Achats** : 1 131 pièces fournisseurs en 2026, 879 rattachées à un dossier. **Caisse** : 1 182 sorties de débours en 2026 (≈ 88 M FCFA), 1 160 rattachées à un dossier, presque toutes sans fournisseur (SYDAM, commissions de facilitation…). Aucun paiement Odoo saisi : le lettrage passe par les relevés (9 banques, Wave, caisse).
- **Tiers** : 159 clients et fournisseurs, nom préfixé d'un code à 3 chiffres (max 096), 13 à la fois clients et fournisseurs ; fiches quasi vides (2 e-mails sur 62 clients, aucun NCC client).
- **Automatisations** :
  - action 837 sur les dossiers : nom unique, référence BL normalisée et verrouillée sauf pour les utilisateurs 2 (Rahim) et 8 (gérante) ;
  - action 838 sur les factures, **à la validation seulement** : rattache le dossier depuis l'analytique, refuse depuis le 01/12/2026 une facture client sans dossier ou sans BL ;
  - tâches quotidiennes : relance par étape (créateur du dossier + administrateurs, 5 jours ouvrés), synthèse chiffrée, suivi des avances sur salaire.
- **FNE** : aucun module FNE disponible sur l'instance, même non installé. Certification faite aujourd'hui à la main sur la plateforme FNE.
- **API** : l'accès API est autorisé par l'abonnement (confirmé par Rahim). L'ancienne API `/jsonrpc` utilisée par SILARIS est retirée d'Odoo en ligne à la version 21.1 (hiver 2027) ; la nouvelle API JSON-2 (`/json/2/…`, clé API en en-tête) répond sur l'instance. Sur Odoo.sh 19.0 les deux API sont disponibles ; SILARIS reste sur JSON-2. L'adresse Odoo du tenant SAHA sera celle du projet Odoo.sh (`https://<projet>.odoo.com` ou domaine propre), à saisir dans Paramètres › Odoo après le transfert.

## 3. Décisions (15/12/2026)

| # | Décision |
|---|---|
| D1 | SILARIS crée les dossiers et les déverse dans Odoo. Création manuelle de dossiers bloquée dans Odoo après la bascule. |
| D2 | Clients, prospects et fournisseurs se créent dans Odoo et descendent dans SILARIS. Les prospects sont créés dans Odoo avant d'être cotés. |
| D3 | Les cotations SILARIS deviennent des devis dans Ventes Odoo ; le devis est confirmé automatiquement quand le client accepte. |
| D4 | Les demandes d'achat SILARIS deviennent des bons de commande Odoo, validés par la gérante et le responsable financier. |
| D5 | La certification FNE est branchée entre la plateforme FNE et Odoo par SAHA ; SILARIS n'intervient pas (module FNE SILARIS désactivé pour SAHA). |
| D6 | Le compte technique SILARIS peut corriger la référence BL dans Odoo. |
| D7 | Les 203 dossiers existants sont repris une fois dans SILARIS. |
| D8 | SILARIS reprend les relances par étape ; la relance Odoo est coupée à la bascule. |
| D9 | Bascule le 1er janvier 2027. |
| D12 | **(16/12/2026)** La base Odoo est transférée d'Odoo en ligne vers **Odoo.sh** avant la bascule, pour y installer le connecteur FNE (D5). Le transfert précède le lot 0 : utilisateur technique, clé API, étiquettes et automatisations sont créés une seule fois, sur Odoo.sh. La base en ligne est supprimée après transfert (une seule base vivante). |
| D13 | **(17/12/2026)** **Contrôle de crédit client.** Odoo est la source de vérité du crédit : module `saha_credit_control` (dépôt saha-odoo) — limite de crédit par client (défaut 0 = bloqué), encours = solde dû + factures brouillon + débours engagés sur dossiers non facturés, blocage à la création/validation de facture client, facture fournisseur sur dossier, ouverture de dossier, devis ; dérogation (montant, échéance, motif) réservée à la gérante, tracée, expirant seule (30 jours par défaut). **SILARIS appelle `res.partner.saha_check_credit(ids, montant, opération)` avant de créer un dossier** et affiche le message d'Odoo si `ok = false` ; si Odoo est injoignable, la création est refusée (« contrôle de crédit indisponible »). La contrainte Odoo revérifie à la poussée du dossier (double sécurité). Transfert réalisé le 16/12 (odoo.sahatransit.com) ; limites initiales posées le 17/12 sur 16 clients actifs, à arbitrer avec la gérante ; lettrage des règlements clients à faire avant activation du blocage. |
| D10 | Débours payés en caisse : l'agent fait une demande de décaissement dans SILARIS sur le dossier ; une fois validée par **la gérante**, SILARIS prépare l'écriture de caisse en brouillon dans Odoo et la caissière la valide au paiement. Au-delà de **500 000 FCFA** par demande, le débours passe obligatoirement par un bon de commande (D4). En 2026, ce plafond aurait laissé 98 % des sorties de caisse sur débours (84 % du montant) dans le circuit de caisse. |
| D11 | Les débours estimés figurent sur le devis tels que cotés ; le devis n'est jamais modifié. À la facturation, chaque ligne de débours reste ajustable avant validation de la facture. |
| D14 | **(18/12/2026)** **La facturation sort de SILARIS.** Factures, avoirs, règlements, recouvrement, FNE et chiffre d'affaires se tiennent dans Odoo seul ; SILARIS retire son module de facturation, ses rapports de marge et ses indicateurs de CA. L'opérationnel n'a pas accès au CA ni à la marge dans SILARIS. Deux contrôles d'exploitation restent et lisent Odoo sur le compte analytique du dossier (`x_nb_factures`, `x_reste_client`) : la clôture du dossier (fait `invoice_issued`) et la remise des colis contre règlement ; Odoo injoignable → refus explicite, pas de liaison → pas de contrôle. Les tables `invoices`, `payments`, `tax_rates` sont conservées jusqu'après la bascule puis purgées. Le module Dépenses devient **Demandes d'achat** : l'agent soumet (dossier, fournisseur Odoo, nature, montant, pièces PDF obligatoires), la demande devient un bon de commande Odoo validé en deux temps (D4) ; l'état et, en cas de refus, le **motif obligatoire** saisi dans Odoo redescendent dans SILARIS et sont notifiés à l'agent. Avancé au temps 1. |
| D15 | **(18/12/2026)** **Garde-fou des demandes d'achat.** Chaque ligne de demande d'achat se rattache à une ligne de la cotation acceptée du dossier ; son montant HT, cumulé avec les demandes déjà soumises ou validées sur la même ligne, ne peut pas dépasser le coût coté de la ligne (`quantité × buy_price`). Dépassement → refus avec le reste disponible ; une ligne sans coût coté n'accepte pas de demande. La liste des cotations n'affiche que le montant de la cotation (ni vente détaillée, ni marge). **(19/12/2026)** Dossier repris d'Odoo, sans cotation SILARIS : la demande porte la **nature du débours** choisie au catalogue des prestations (même code que la ligne cotée, donc même article Odoo), montant libre ; mêmes pièces, même circuit. Un dossier coté refuse toujours une nature hors cotation. |
| D16 | **(18/12/2026)** **Frais imprévus (surestaries, détention, immobilisation camion… : débours refacturés) : la cotation s'actualise, pas de dépense hors cotation.** La cotation acceptée du dossier reçoit un **avenant** dans SILARIS : nouvelles lignes avec libellé, prix de vente et coût, qui suivent la validation de la cotation et ouvrent le budget des demandes d'achat (D15). Les lignes existantes ne changent pas (complète D11). Côté Odoo (temps 2, D3) : les lignes s'ajoutent au devis déjà déversé tant qu'il n'est pas facturé ; sinon, nouveau devis sur le même dossier (même compte analytique). Prérequis : un dossier peut porter plusieurs cotations acceptées. |
| D17 | **(19/12/2026)** **Clore un dossier dans SILARIS = opérations terrain terminées.** Le transit clôture quand plus rien ne peut tomber : ni surestaries, ni détention, ni immobilisation. Conséquences : la clôture n'exige plus de facture (seule la livraison confirmée reste requise) ; un dossier clos refuse toute demande d'achat, tout avenant de cotation et tout booking (`shipment.closed`) ; la clôture passe le compte analytique Odoo à l'étape **« livré »**, qui signifie pour la comptabilité « clos dans SILARIS, à facturer » — Odoo passe ensuite seul à facturé puis soldé. La livraison et l'étape de clôture du workflow laissent Odoo à « douane ». Remplace sur ce point le contrôle de clôture décrit en D14. |

Aucune question ouverte.
## 4. Temps 1 — en service au 1er janvier 2027

Objectif : tiers et dossiers synchronisés. Facturation, achats et caisse continuent dans Odoo comme aujourd'hui ; depuis le 18/12 (D14), SILARIS n'a plus de module de facturation ni de rapports de marge, et les demandes d'achat → bons de commande Odoo sont avancées au temps 1 (lot 4 bis).

### Lot 0 — Transfert vers Odoo.sh et prérequis Odoo (SAHA / Rahim)
0. **Transfert Odoo en ligne → Odoo.sh (D12)**, à faire en premier et en une fois :
   - dépôt GitHub privé `saha-odoo` (branches `main` = production, `staging`) ; il recevra le connecteur FNE et, plus tard, un module `saha_transit` reprenant les champs `x_` et les actions 837/838 (section 7) ;
   - projet Odoo.sh en **19.0**, dépôt lié, code d'abonnement Enterprise + Odoo.sh ; 1 worker de production, 1 staging ;
   - un soir après la fermeture : gel des saisies, téléchargement de la base depuis `odoo.com/my/databases` (roue dentée › Télécharger, archive avec filestore ; si trop volumineuse, demande à l'assistance Odoo), import dans la branche de production Odoo.sh (Paramètres du projet › Importer une base). Champs sur mesure, automatisations, utilisateurs, tâches planifiées et documents sont dans la base et sont conservés ;
   - après import : vérifier serveurs de mail sortant/entrant, tâches planifiées (relance par étape, synthèse nocturne, avances sur salaire), modules IAP (lecture des factures fournisseurs), puis neutraliser et supprimer la base en ligne ;
   - nouvelle adresse communiquée à l'équipe ; mise à jour de Paramètres › Odoo dans SILARIS et des extractions du rapprochement FNE ;
   - connecteur FNE installé et paramétré sur `staging` d'abord (NCC 2200989R, point de vente, établissement, clé DGI de test), une facture certifiée en test, puis déploiement en production (hors périmètre SILARIS, D5).
1. **Copie de test** = branche `staging` Odoo.sh, rafraîchie depuis la production à la demande ; toute la recette s'y fait, jamais en production.
2. Créer l'utilisateur technique `silaris-sync` (droits Comptabilité, Ventes, Achats, Analytique, pas administrateur) et sa **clé API**. Rahim saisit la clé lui-même dans **Paramètres › Odoo** de SILARIS ; elle ne transite ni par le dépôt ni par une conversation. Odoo en ligne limite une clé à **trois mois** ; sur Odoo.sh la durée se choisit à la création (prendre un an et noter l'échéance).
3. Créer trois étiquettes de contact : **Client**, **Prospect**, **Fournisseur**, posées à la création de chaque fiche. Une fiche neuve n'a pas encore de rang client ou fournisseur dans Odoo : l'étiquette dit à SILARIS ce qu'elle est.
4. Sur la copie de test puis en production, avec accord explicite à chaque modification :
   - action 837 : ajouter l'utilisateur technique aux administrateurs (D6) ; refuser à partir du 01/01/2027 la création d'un dossier par un autre utilisateur que le compte technique (D1) ;
   - automatisation « webhook » sur `res.partner` (création, modification) vers l'adresse SILARIS, avec jeton secret ;
   - désactivation de la relance par étape le 01/01/2027 (D8).

### Lot 1 — Socle technique SILARIS
- Nouveau client Odoo sur l'**API JSON-2** (clé API en en-tête), Odoo 19 et suivants. L'ancien client `/jsonrpc` est retiré. Seules les lectures sont retentées : une création rejouée après un délai dépassé ferait un doublon.
- Adresse Odoo limitée aux domaines `https://*.odoo.com`, et redirections jamais suivies : n'importe qui peut ouvrir une base `*.odoo.com` et y poser une redirection vers une adresse interne (corrige le risque SSRF M3 relevé à la revue de sécurité).
- Domaine propre admis par configuration (`ODOO_EXTRA_HOSTS`, par défaut `odoo.sahatransit.com`, domaine de la base Odoo.sh de SAHA). Son DNS est tenu par SAHA et non par Odoo : il est résolu, refusé s'il mène à une adresse interne, et l'adresse vérifiée est imposée à l'appel. Le nom de base à saisir est celui de la production Odoo.sh (tableau de bord du projet), pas `saha-transit`.
- Écran **Paramètres › Odoo** : état de la liaison et saisie de l'adresse, de la base, de l'utilisateur et de la clé, testée avant enregistrement. La clé n'est jamais réaffichée.
- Tâche d'envoi des tiers vers Odoo supprimée (jamais branchée, contraire à D2).
- Les paramètres du tenant SAHA (`odoo_connections.entity_config` : plans analytiques par mode, correspondance des étapes, étiquettes) arrivent avec les lots 2 et 3 qui les lisent.

### Lot 2 — Tiers Odoo → SILARIS
- Point d'entrée webhook : SILARIS vérifie le jeton, **ignore le contenu reçu** et relit la fiche par l'API. Rattrapage horaire par le `odoo:sync` existant.
- Règles : code = 3 chiffres en tête du nom, nom = reste ; NCC = `vat` ; rôle d'après l'étiquette (repli sur les rangs client/fournisseur pour la reprise) ; fiche archivée dans Odoo = inactive dans SILARIS.
- Dans SILARIS, pour SAHA, code, nom, NCC et adresse deviennent non modifiables, et la création de tiers est fermée. SILARIS garde ses données opérationnelles : contacts de notification, comptes portail, type de fournisseur, code compagnie pour le suivi conteneurs.
- Les 13 tiers clients et fournisseurs à la fois : un tiers SILARIS unique utilisable dans les deux rôles (évolution du modèle CRM, sans décision métier).
- **Réalisé** (PR lot 2) :
  - interrupteur « Les fiches tiers viennent d'Odoo » dans Paramètres › Odoo, **à activer une fois les tiers repris (lot 4)** ; avant, rien ne descend et le CRM reste ouvert ;
  - adresse du webhook créée dans le même écran (`/api/v1/webhooks/odoo/<jeton>`, affichée une fois) ; Odoo ne pose pas d'en-tête, le secret est dans l'adresse ; corps ignoré sauf `_id`, fiche relue ; rattrapage horaire sur `write_date` ;
  - fiches de tête seulement (`parent_id` vide), archivées comprises ; sans étiquette ni rang : ignorées (salariés, contacts) ;
  - nom sans code à 3 chiffres (prospect) : code provisoire `ODOO-<id>`, remplacé dès que le nom Odoo porte son code ; code déjà pris par une autre fiche : fiche écartée et signalée (journal Odoo, statut « conflit ») ;
  - client aussi fournisseur : `also_supplier`, la fiche figure dans les listes de fournisseurs ; fournisseur venu d'Odoo : catégorie (armateur, transporteur…) à compléter dans SILARIS ;
  - archivée dans Odoo : `archived_at`, hors des listes de choix, historique intact ;
  - verrous SILARIS : création, suppression et conversion prospect → client refusées ; rôle, nom et NCC non modifiables ; personne morale ou physique reste tenue dans SILARIS.

### Lot 3 — Dossiers SILARIS → Odoo
- **Numérotation** : format `{DIRECTION}{YEAR}{SEQ:3}` ; maritime et aérien → IMP/EXP selon le sens ; **terrestre → TER** quel que soit le sens (évolution de `SequenceReferenceGenerator`, paramètre tenant). Séries 2027 à 001.
- **Création** à l'ouverture du dossier (`ShipmentCreated`) : compte analytique avec numéro, client, plan, type, compagnie, navire, libellé résumé.
- **Mises à jour** (`WorkflowStepAdvanced`, BL/booking, déclaration, BAE, conteneurs, `ShipmentClosed`) : référence BL, BL définitif, étape et date d'étape, déclaration, date BAE, conteneurs et plombs dans `x_saha_conteneur`.
- Idempotence par `odoo_entity_maps` (type `shipment`) ; refus Odoo (doublon de numéro, BL verrouillé) → file d'erreurs avec message lisible.
- **Réalisé** (PR lot 3) :
  - interrupteur « Les dossiers partent dans Odoo » dans Paramètres › Odoo, **à activer avec celui des tiers, après la reprise (lot 4)**. La date d'activation est retenue : un dossier ouvert avant n'est jamais créé dans Odoo, la reprise le relie ;
  - numérotation : format `{DIRECTION}{YEAR}{SEQ:3}` proposé dans Paramètres › Société, et « Code des dossiers terrestres » (TER), série propre ; la série repart à 001 chaque année ;
  - contrôle de crédit (D13) avant toute ouverture, depuis le formulaire de dossier comme depuis l'acceptation d'une cotation : `saha_check_credit` avec le total de la cotation en FCFA (0 sans cotation), délai 5 s ; refus → message d'Odoo affiché tel quel, la cotation reste « envoyée » ; Odoo injoignable ou client sans fiche Odoo → pas de dossier. Chaque contrôle est tracé dans `odoo_sync_logs` (type `credit`). « Revérifier » = renvoyer le formulaire après la dérogation ;
  - envoi du dossier (file `odoo`) à l'ouverture, à chaque étape, à la clôture, à chaque enregistrement de booking, BL, LTA ou conteneur, et rattrapage horaire dans `odoo:sync` (dossiers ouverts ou clos depuis moins de 30 jours dont la version envoyée a changé) ;
  - champs : nom, client, plan (5/7/9/10), type import/export, `x_ref_transport` (import : BL master, sinon house, sinon booking ; export : booking), `x_bl_definitif` (export), navire, compagnie, date d'arrivée (réelle, sinon estimée), étape et date d'étape, conteneurs (numéro, plomb, type lu dans la sélection Odoo) ;
  - mise à jour : SILARIS relit le compte et n'écrit que les écarts ; un champ vide côté SILARIS n'efface rien ; l'étape n'avance que vers l'avant (« facture » posée dans Odoo reste) ; conteneurs ajoutés ou complétés, jamais retirés ; un compte de même nom déjà présent est repris au lieu d'être recréé ;
  - correspondance des étapes : `customs`, `delivery` et `closure` → douane, **clôture du dossier → livré** (D17 : « livré » dans Odoo signifie « clos dans SILARIS, à facturer »), autres → ouvert (`entity_config.step_map` pour l'adapter) ; jusqu'au 19/12, la livraison valait « livré » et la clôture « soldé » ;
  - **non repris dans ce lot** : n° de déclaration et date de BAE (SILARIS ne les saisit pas encore ; ils restent saisis dans Odoo et ne sont jamais écrasés), « libellé résumé ». La compagnie est reliée par nom exact entre le référentiel des transporteurs et un fournisseur relié à Odoo ; sinon le champ reste vide.

### Lot 4 — Reprise
- Commande d'import en **simulation** d'abord, avec rapport d'anomalies : tiers sans code (ex. « CMA CGM », « KEKOURA DIALLO »), doublons, dossiers sans client.
- Ordre : tiers (159), puis dossiers (203) reliés à leur fiche Odoo sans re-création.
- Statut des dossiers repris : l'étape Odoo étant vide, un dossier est repris **clos** s'il a au moins une facture et plus de reste à encaisser, **ouvert** sinon. Règle à confirmer sur le rapport de simulation.
- **Réalisé** (PR lot 4) : commande `php artisan odoo:reprise <tenant> --agent=<e-mail>` (Shell Render), **simulation sans `--apply`**, rien n'est jamais écrit dans Odoo, rejouable (le 31/12, elle ne prend que ce qui manque) :
  - tiers : toutes les fiches de tête, mêmes règles que le lot 2 ; un tiers saisi dans SILARIS avant la liaison est relié par son code, sinon par son nom exact normalisé, et prend le code Odoo ; rapport : à créer, déjà reliés, reliés à un tiers existant, ignorés (ni client ni fournisseur), conflits de code (doublons Odoo), fiches sans code (code provisoire `ODOO-<id>`), tiers SILARIS qu'aucune fiche Odoo ne reprend ;
  - module Odoo `saha_partner` (staging, puis production) : le code quitte le nom pour `saha_code_client`, `saha_code_fournisseur`, `saha_code_salarie`. SILARIS détecte ces champs à chaque passage (`fields_get`) : présents, le numéro vient du champ de la série du rôle (client → série clients, fournisseur pur → série fournisseurs, prospect sans code → provisoire), un salarié (code E01… sans code client) est ignoré même avec un rang client, et un préfixe résiduel à trois chiffres sert de numéro aux fiches archivées (que le module ne renomme pas) puis est retiré du nom ; absents, le numéro reste lu en tête du nom. **Les deux séries se recoupent** (client 016 ≠ fournisseur 016) : SILARIS les sépare par son préfixe, `CLI-016` / `FOU-016`, trois chiffres gardés pour ne pas se confondre avec les `CLI-0001` créés dans SILARIS (décision du 18/12) ;
  - dossiers : comptes analytiques typés (`x_type_dossier`), archivés compris ; mode d'après le plan (maritime → FCL), sens d'après le type, client par sa fiche reliée, agent = créateur Odoo retrouvé par e-mail ou identifiant de connexion, sinon `--agent` ; agence unique ou `--branch` ;
  - clôture : **clos** si étape « soldé », ou au moins une facture et reste à encaisser nul (`x_nb_factures`, `x_reste_client`), à la date de la dernière facture client validée ; **ouvert** sinon, à la première étape du workflow. Le rapport liste les dossiers qui resteraient ouverts, avec factures et reste à encaisser, pour valider la règle ;
  - Odoo ne connaît ni l'incoterm ni l'autre extrémité du trajet : CIF à l'import, FOB à l'export, port de l'agence d'un côté, vide de l'autre ; référence BL/booking et navire en note du dossier ; date d'arrivée reprise ; une ligne « Dossier repris d'Odoo » à la chronologie ;
  - lien `odoo_entity_maps` posé avec l'empreinte de la version d'Odoo : rien ne repart vers Odoo tant que le dossier ne change pas dans SILARIS ;
  - écartés et signalés : dossier sans client, client non repris (conflit, fiche ignorée), plan inconnu ; dossiers ouverts dans SILARIS absents d'Odoo (ils n'y partiront pas) ;
  - **numérotation (décision du 18/12)** : la nomenclature Odoo de SAHA devient la référence unique, le même numéro des deux côtés : `IMP` / `EXP` / `TER` + année sur 4 chiffres + séquence sur 3 chiffres, sans séparateur (IMP2026058, EXP2026086, TER2026064). Dans SILARIS, Paramètres › Société : format `{DIRECTION}{YEAR}{SEQ:3}`, code des dossiers terrestres `TER` ; l'aérien suit le sens comme le maritime, chaque série (préfixe, année) a son compteur, remis à 001 au changement d'année. Un dossier repris garde son numéro Odoo tel quel ; après la reprise, chaque compteur repart au plus grand numéro pris dans Odoo pour sa série et son année, repris ou non. Les comptes hors nomenclature (VEH2025…, IMM2025…, DIV2025001, « CAUTION … », « 10 DIR GENERALE », « ANALYTIQUE EN ATTENTE », « DOSSIER VL PROCUREUR », anciens IMP/M/CCA/2025/017) ne sont pas des dossiers de transit : écartés et comptés dans le rapport ; un vrai dossier mal nommé se renomme dans Odoo (`scripts/reprise.py : normaliser_dossier`) avant la reprise. Deux comptes Odoo de même nom : le second est signalé en conflit, à renommer dans Odoo ;
  - `--apply` fixe la date de mise en service des dossiers à la reprise : un dossier ouvert dans SILARIS ensuite partira dans Odoo dès l'activation des interrupteurs, à faire juste après dans Paramètres › Odoo.
  - **remise à blanc** (décision du 18/12, livrée) : `php artisan silaris:tenant:purge <slug>` (simulation sans `--apply`) et Paramètres › Odoo › « Remise à blanc avant la reprise » (Simuler / Purger, slug à taper). Efface les données saisies (tables du tenant hors structure, lues dans le schéma ; fichiers du stockage ; index de recherche), garde utilisateurs, rôles, paramètres, liaison Odoo (interrupteurs coupés, date de mise en service oubliée), workflows, grilles générales. À faire avant la reprise réelle.
  - sans accès au Shell Render : Paramètres › Odoo › « Reprise des tiers et dossiers Odoo », boutons **Simuler** et **Lancer la reprise** (droit `odoo.configure`). La même commande tourne dans le worker (file `odoo`, une seule tentative, 85 s au plus sous le `retry_after` de 90 s) ; le rapport s'affiche dans l'écran et reste consultable 30 jours. Agent par défaut : la personne qui lance, sauf e-mail saisi.

### Lot 4 bis — Retrait de la facturation et demandes d'achat (D14, 18–22/12)
- PR 1 : retrait du module Facturation (écrans, API, permissions `invoices.*`/`payments.*`/`reports.*`, jobs Odoo factures/taxes/paiements, FNE, rapports de marge, KPI CA) ; clôture et remise des colis lisent Odoo (`x_nb_factures`, `x_reste_client`).
- PR 2 (livrée le 18/12) : module **Demandes d'achat** (`purchase_requests`) : dossier, fournisseur Odoo obligatoire, **ligne de cotation** (D15 : montant HT ≤ coût coté restant sur la ligne, calcul sur les demandes non refusées ; D16 : **avenant de cotation** pour les frais imprévus refacturés : surestaries, détention, immobilisation camion), libellé, montant HT, devise, note, pièces PDF 1..n ; états brouillon → soumise → en approbation → validée (n° BC Odoo) → refusée (motif). L'agent modifie/supprime en brouillon seulement. La nature du débours est celle de la ligne cotée visée.
- PR 2 bis (livrée le 18/12) : **avenant de cotation** (D16) — nouvelle cotation rattachée à la cotation acceptée du dossier (`quotes.parent_quote_id`, `quotes.shipment_id`), en-tête repris, lignes seules saisies, même circuit (validation interne → envoi → acceptation client), n'ouvre jamais de dossier ; acceptée, ses lignes ouvrent le budget des demandes d'achat (D15) aux côtés de la cotation d'origine. Déversement Odoo de l'avenant (même cotation ou nouvelle) : PR 3.
- PR 3 (livrée le 18/12) : pont Achats Odoo : « Soumettre » crée le `purchase.order` (fournisseur, une ligne sur **l'article de la nature du débours** : référence Odoo = code SILARIS de la ligne cotée (`SURESTARIES`, `ACCONAGE`…), repli `DEBOURS` — `entity_config.purchase_product_code` pour en changer —, analytique du dossier, origine = référence, note) et joint les PDF (`ir.attachment`) ; état relu par le webhook (`_model = purchase.order`) et par `odoo:sync` (toutes les demandes ouvertes, envois perdus relancés) : brouillon/envoyé → soumise, à approuver → en approbation, confirmé → validée (n° de BC), annulé → refusée avec `saha_motif_refus` ; interrupteur `purchases_to_odoo` (Paramètres › Odoo, `PUT /odoo/purchases`) ; soumission refusée tant que le dossier n'a pas son compte analytique Odoo ; e-mail à l'agent demandeur (`purchase_approved` / `purchase_refused`, modèles surchargeables).
- PR 4 (19/12) : **demandes d'achat sur les dossiers repris**, sans cotation SILARIS (D15 complété) : nature choisie au catalogue des prestations (`purchase_requests.service_code`, `quote_line_id` devenu nullable, l'un ou l'autre), montant libre, mêmes pièces, même bon de commande Odoo (article de la nature). Un dossier coté refuse une nature hors cotation (`purchase_requests.line_required`) : l'avenant reste la voie. Formulaire : champ « Nature du débours » (catalogue) à la place de la ligne cotée quand le dossier n'a pas de cotation.
- **Validation de bout en bout, 19/12** (SILARIS prod reliée à Odoo **staging**, règle « tout sur staging avant main ») : dossier `SAHA-IMP-2026-0063` → compte analytique #320 ; demande d'achat (acconage, 120 000 XOF, 1 PDF) → bon `P00009` sur l'article `[ACCONAGE]`, analytique 320, pièce jointe ; refus dans Odoo avec motif → relu par le webhook en 1 s : « Refusée · Test du pont Achats » dans SILARIS. PR 4 testée de même depuis SILARIS local : `TAL-2026-00129` sans cotation → `P00007` (acconage) et `P00008` (droits et taxes), état « à approuver » relu par `odoo:sync`. Constat : le cron Render `silaris-scheduler` n'est pas redéployé par la CI (secret `RENDER_DEPLOY_HOOK_SCHEDULER` absent) ; la relance horaire des envois perdus n'est pas garantie en prod tant qu'il n'est pas posé.
- Odoo (dépôt saha-odoo, livré le 18/12 en local, à déployer staging puis prod) : module `saha_achats` 19.0.1.1.0 (étend la double approbation déjà en place, pas de module `saha_purchase` séparé) — champ « Motif de refus » obligatoire avant annulation d'un BC brouillon / envoyé / à approuver (sauf contexte `saha_skip_double_approbation`), remis à blanc au retour en brouillon ; articles d'achat **par nature de débours** (1.2.0, décision du 19/12) : un article par compte `4711xx` du plan SAHA, référence = code du catalogue de prestations SILARIS, compte de charge posé à la création et jamais écrasé ensuite ; `DEBOURS` « Débours dossier » = repli sur `471160` autres frais ; automatisation Odoo à poser à la main : purchase.order, « état » modifié → webhook SILARIS (adresse de Paramètres › Odoo).

### Lot 5 — Relances SILARIS
- Tâche quotidienne : dossier resté 5 jours ouvrés à la même étape → notification à l'agent du dossier, administrateurs en copie. Délai paramétrable.

### Lot 6 — Supervision, recette, bascule
- Échéance de la clé API saisie avec la clé ; rappel aux administrateurs 15 jours avant, puis alerte si la liaison tombe.
- Écran « Liaison Odoo » : santé, erreurs en attente, derniers échanges (l'API `/v1/odoo/status` existe).
- Recette complète sur la copie de test : création de client dans Odoo → visible dans SILARIS ; dossier ouvert dans SILARIS → compte analytique dans Odoo → facture Odoo validée sur ce dossier.
- Bascule le 31/12 : import final, activation des automatisations Odoo, blocage des dossiers manuels au 01/01.

| Lot | Charge |
|---|---|
| 0 | ½ j avec Rahim + délai Odoo pour la copie |
| 1 | 1,5 j |
| 2 | 2 j |
| 3 | 2 j |
| 4 | 1,5 j |
| 5 | ½ j |
| 6 | 1 j + recette SAHA |
| **Total** | **≈ 9 jours** |

Le calendrier tient si le transfert Odoo.sh est terminé et la clé API disponible avant le 22/12 (le transfert prend une soirée, le projet Odoo.sh se crée en une heure). Sinon, repli : le temps 1 démarre mi-janvier avec la reprise des dossiers ouverts.

### Ajout 17/12 — contrôle de crédit (D13)
- SILARIS : dans le service de création de dossier, appel `OdooClient::checkCredit(partnerOdooId, montantEstime, 'ouverture du dossier …')` → si `!ok`, exception métier affichée telle quelle ; journaliser dans `odoo_sync_logs`. Timeout 5 s, pas de création si erreur réseau. Bouton « Revérifier » après dérogation.
- Odoo : déployer `saha_credit_control` sur staging, tests (CIS Catering limite basse → blocage ; dérogation gérante → déblocage ; expiration), puis main. Ajouter Mme Diallo au groupe « Crédit client : accorder une dérogation ».

## 5. Temps 2 — janvier 2027

- **Catalogue d'articles Odoo** (prérequis) : devis et bons de commande exigent un article par ligne. Les 122 articles actuels sont des libellés de dépenses. Nouveau catalogue : honoraires (706100) et un article par nature de débours (sous-comptes 4711xx), chacun relié à un code de service SILARIS.
- **Cotation → devis** : à l'envoi de la cotation, devis Odoo sur la fiche client ou prospect. Avenant (D16) : lignes ajoutées au devis déversé s'il n'est pas facturé, sinon nouveau devis sur le même dossier ; plusieurs cotations acceptées par dossier. À l'acceptation (D3) : SILARIS ouvre le dossier, le déverse, pose l'analytique du dossier sur chaque ligne du devis et le confirme.
- **Demande d'achat → bon de commande** : demande de prix Odoo avec fournisseur, article, montant et analytique du dossier. Validation native Odoo en deux temps : le responsable financier confirme, la gérante approuve (D4). SILARIS récupère le statut (validée, refusée) pour l'agent. Le module Dépenses SILARIS porte ces demandes : ses statuts enregistrée → validée → payée correspondent au circuit.
- **Demande de décaissement (D10)** : sous le plafond, demande sur le dossier dans SILARIS, validation par la gérante dans SILARIS, puis écriture de caisse en brouillon dans le journal CAISSE d'Odoo (compte 4711xx de la nature du débours, analytique du dossier) ; la caissière la valide en payant et SILARIS récupère le statut. Au-delà du plafond, SILARIS refuse la demande de caisse et propose une demande d'achat.
- **Remontées vers SILARIS** : numéro de facture Odoo, numéro FNE (champ défini par le connecteur FNE de SAHA), statut de paiement, reste dû, synthèse par dossier (produits, charges, marge).
- **Facturation (D11)** : la facture est créée en brouillon dans Odoo depuis la commande client, donc aux montants du devis. La comptable ajuste chaque ligne de débours avant de la valider : un brouillon Odoo est modifiable nativement, et l'action 838 ne contrôle qu'à la validation. Le réel du dossier se lit dans Odoo, sur les écritures analytiques du dossier (factures fournisseurs et sorties de caisse). Aucun développement pour l'ajustement.
- **À tester sur la copie** : la reprise automatique des factures fournisseurs sur la commande client (« refacturer au coût »), qui pré-remplirait la facture au coût réel, toujours ajustable. Sous Odoo 19 sans le module Projet, son déclenchement n'est pas garanti ; à défaut, l'ajustement manuel ci-dessus suffit.
- Charge estimée : ≈ 12 jours avec les demandes de décaissement.

## 6. Correspondances

| SILARIS | Odoo SAHA | Règle |
|---|---|---|
| `parties.code` / `name` | `res.partner.name`, puis champs `saha_code_*` | `"097 NOM"` → code CLI-097 (FOU-097 pour un fournisseur pur), nom NOM |
| `parties.ncc` | `res.partner.vat` | NCC ; `tax_id` porte le RCCM et reste tenu dans SILARIS |
| `parties.type` | étiquette Client / Prospect / Fournisseur | repli sur `customer_rank` / `supplier_rank` à la reprise |
| `shipments.reference` | `account.analytic.account.name` | unique (837) |
| `shipments.mode` | `plan_id` | maritime 5, aérien 7, terrestre 9, autre 10 |
| `shipments.direction` | `x_type_dossier` | import / export (TER typés import) |
| `shipments.client_id` | `partner_id` | via `odoo_entity_maps` |
| `bookings.booking_number`, `bills_of_lading.number` | `x_ref_transport` | booking puis BL ; export : `x_bl_definitif` |
| `bookings.carrier_id` | `x_compagnie_id` | compagnie = fournisseur Odoo |
| étape de workflow | `x_etape`, `x_date_etape` | table par tenant : étapes SILARIS → ouvert / douane / livré ; clôture → soldé |
| déclaration en douane | `x_num_declaration`, `x_date_bae` | |
| `container_assignments` | `x_saha_conteneur` | numéro, plomb (`seal_number`), type (`size_type`) |

## 7. Risques

- **Champs et automatisations Odoo modifiables par l'interface** : un renommage casse la liaison. Geler les champs `x_`, les actions 837/838 et les étiquettes ; tout changement passe par Rahim.
- **Odoo.sh** : les mises à jour ne sont plus automatiques ; un responsable des déploiements (Rahim) les applique après test de non-régression de la liaison sur `staging`. Deux bases vivantes (en ligne + Odoo.sh) seraient le pire scénario : supprimer la base en ligne dès que le transfert est validé.
- **Transfert** : changement d'adresse de la base (favoris, serveurs de mail, SILARIS), quelques heures d'indisponibilité, période de fêtes ; à faire cette semaine.
- **Calendrier** : 11 jours ouvrés avant la bascule, période de fêtes.
- **Transition** : tout dossier créé à la main dans Odoo entre la reprise et le 01/01 doit être repris avant le blocage.
- **Clé API limitée à trois mois** par Odoo : sans renouvellement, la liaison s'arrête. Rappel prévu au lot 6.
- **Webhook** : jeton secret par tenant, contenu ignoré et relu par l'API, limitation de débit.

## 8. Hors périmètre

FNE (D5) et son connecteur sur Odoo.sh, transfert Odoo.sh lui-même (opération SAHA, suivie par Rahim), RH et paie, saisie des factures fournisseurs, trésorerie et rapprochements bancaires, module Projet.

---

*Fin du plan. Prochaine étape : transfert Odoo.sh puis lot 0 côté SAHA (staging, utilisateur technique, clé API), puis lot 2.*
