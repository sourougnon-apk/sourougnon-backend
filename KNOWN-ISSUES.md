# Dettes techniques — sourougnon-backend

> Dernière mise à jour : 2026-12-02
> Ces points sont **connus, tracés et reportés**. Ils n'empêchent pas l'exploitation
> mais doivent être traités dans les prochaines itérations.

## Priorité 1 — Financier

### 1.1 Rattachement recouvrement → échéance
**Impact** : sur les paiements groupés (plusieurs échéances en une collecte),
les pénalités peuvent être approximatives.
**Cause** : `recouvrements` porte `vente_id` mais pas `echeance_id`. La méthode
`PenaliteService::genererPenalitesRetardPaye()` est **volontairement désactivée**
(voir commentaire l.32 du service).
**Correctif** : ajouter une table pivot `recouvrement_echeance` + imputation FIFO
sur les échéances les plus anciennes.
**Effort estimé** : 2 à 3 h.

### 1.2 CVE framework (composer audit)
**Impact** : `composer audit` signale une vulnérabilité critique (rapportée le
2026-08-30, CVE affectant les versions de framework < 8.1.6 ou équivalent).
**Correctif** : `composer update` ciblé sur le paquet concerné, tests de
non-régression, puis `composer audit` pour vérifier.
**Effort estimé** : 15 min + tests.

## Priorité 2 — Sécurité

### 2.1 Tests automatisés absents
**Impact** : aucune couverture (`tests/` vide ou inexistant). Toute régression
est détectée en production.
**Correctif** : créer `tests/Feature/` et couvrir au minimum :
- Un agent ne peut pas collecter < minimum configuré (vente)
- Un `sync_uuid` dupliqué ne crée pas deux recouvrements
- Un chef ne voit que les recouvrements de son agence
- Un client à pénalité impayée ne récupère pas la totalité de son épargne
**Effort estimé** : 3 à 4 h pour une couverture minimale.

### 2.2 Rate limiting sur l'API Android
**Impact** : non détecté dans le code (à confirmer). Une app compromise pourrait
saturer l'API.
**Correctif** : `->middleware('throttle:60,1')` sur les routes `agent-space/*`.
**Effort estimé** : 10 min.

## Priorité 3 — Confort d'usage

### 3.1 Historique des imports
**Impact** : la Gérante peut annuler uniquement le dernier import (via la modale
de succès). Pas d'historique consultable.
**Correctif** : page "Historique des imports" listant les `import_batch_id` avec
nombre de clients, date, utilisateur, et bouton "Annuler" par lot.
**Effort estimé** : 2 h.

### 3.2 Bouton d'annulation persistant
**Impact** : si la Gérante ferme la modale post-import, elle perd le `batch_id`
et ne peut plus annuler.
**Correctif** : ajouter un bouton "Annuler le dernier import" en haut de la page
"Base Clients", qui lit le dernier batch via `GET /debiteurs/dernier-import`.
**Effort estimé** : 45 min.

## Priorité 2 — Sécurité (suite)

### 2.3 Suppression accessible via API directe
**Impact** : `DELETE /agents/{uuid}` et `DELETE /debiteurs/{uuid}` sont accessibles à `chef_agence` et `gerante` (apiResource dans le groupe role:chef_agence,gerante, ligne 78-163 de routes/api.php). L'UI Gérante n'expose pas ces boutons, mais l'API l'autorise si appel direct via DevTools.
**Risque** : faible (nécessite DevTools + intention malveillante).
**Correctif** : Policies Laravel (`DebiteurPolicy`, `AgentPolicy`) limitant `delete` au role approprié. Effort : 1-2 h.

### 2.4 Pages Statistiques et Rapports retirees du menu Chef
**Impact** : le Chef n'a plus acces aux vues Statistiques et Rapports (routes `/statistiques`, `/rapports/*` reste dans le groupe `role:gerante` seul). Il garde son Dashboard (`/chef-agence/dashboard`) qui affiche deja ses KPIs, agents et alertes.
**Cause** : les routes et leurs sous-methodes ne filtrent pas par agence. Les exposer au Chef necessiterait de propager `$agenceId` dans ~10 methodes de `StatistiquesController` + 3 de `RapportController`.
**Correctif** : ajouter un parametre `$agenceId` dans les methodes concernees, deplacer les routes dans `role:chef_agence,gerante`, puis re-ajouter les items de menu. Effort : 1-2 h.
**Note secondaire** : `/recherche` (recherche globale) est aussi dans `role:gerante` seul — si le Chef utilise la barre de recherche, il recevra un 403. A traiter en meme temps.

### 2.4 Pages Statistiques et Rapports cote Chef
**Statut** : Statistiques retiree du menu Chef. Rapports partiellement fonctionnel (Ventes + Paiements filtres par agence). Onglet "Resume" retire.
**Impact** : le Chef n'a plus acces au resume global (routes `/rapports/resume` et `/rapports/resume-pdf` restent en `role:gerante` seul). Il garde son Dashboard (`/chef-agence/dashboard`) pour les KPIs, et ses rapports detailles Ventes + Paiements filtres sur son agence.
**Correctif futur** : pour reactiver l'onglet Resume cote Chef, propager `$agenceId` dans les 8 requetes agregees de `RapportController::resume()`. Effort : 30 min.
**Note secondaire** : `/recherche` (recherche globale) reste dans `role:gerante` seul. Si le Chef utilise la barre de recherche globale, il recevra un 403. A traiter en meme temps.

### 2.5 Scan des appels orphelins
**Contexte** : le bug `renderPanier()` → `renderPanierUI()` a révélé qu'il peut y avoir d'autres appels de fonctions renommées sans mise à jour.
**Correctif** : un script d'analyse statique qui filtre les méthodes DOM, constructeurs natifs, et clés JS pour ne garder que les appels de fonctions applicatives orphelines. Effort : 30-45 min.
**Risque si non traité** : un autre bouton peut planter silencieusement (ReferenceError en console, sans action utilisateur).

## Priorité 1 — Bugs latents à corriger

### 1.3 `contrepasserVente` absente → remboursements cassés
**Impact** : `RemboursementController::valider` appelle `ComptabiliteService::contrepasserVente()` qui n'existe pas. Toute validation de remboursement → 500. Les étapes 2-3 (échéances annulées, recouvrements remboursés) sont déjà exécutées avant le crash → état incohérent.
**État actuel** : 0 demande en attente, donc rien de cassé.
**Correctif** : créer `contrepasserVente` (écriture inverse de `ecrireVenteCredit` + recouvrements), envelopper les 5 étapes de `RemboursementController::valider` dans `DB::transaction`, idempotence par référence `CONTR-{vente_id}`.
**Effort** : 30 min.

### 1.4 `VenteController::store` — route orpheline et incomplète
**Impact** : `POST /api/ventes` est ouvert à `chef_agence,gerante` mais aucun écran ne l'utilise. Le code crée un recouvrement auto pour les ventes comptant sans appeler `ComptabiliteService` ni `CaisseService`. Les 7 ventes comptant historiques (agent=gérante, created_by=NULL, client_comptant_id 17-23) viennent probablement d'une version antérieure de ce code.
**Correctif** : soit supprimer la route, soit la sécuriser entièrement (ajouter appels compta + caisse + transaction). Effort : 30 min.
**Priorité** : basse (aucun impact tant qu'aucun écran ne l'appelle).

### 1.5 Écritures comptables historiques sans ventilation TVA
**Impact** : toutes les écritures de vente **antérieures au 8/12/2026** ont `montant_ht`, `montant_tva`, `montant_ttc` à NULL malgré `taux_tva=18.00`. Le `Journal.fillable` ne contenait pas ces champs.
**Correctif** : script de rattrapage après sauvegarde — pour chaque écriture 411000/701000 avec `montant_ht IS NULL`, calculer `ht = montant / 1.18`, `tva = montant - ht`, `ttc = montant`, puis UPDATE. Idempotent.
**Effort** : 15 min + sauvegarde. À faire dans le cadre de D2 (rattrapage historique).

### 1.6 Paiements partiels non comptabilisés — ✅ RÉSOLU (14/12/2026, commit 6351692)
**Impact** : `ecrireRecouvrement` ignore les recouvrements `statut='partiel'` (early return `if ($recouvrement->statut !== 'paye')`). Un paiement partiel crée un mouvement caisse mais **aucune écriture journal**. Le chiffre d'affaires (411000/701000) et la caisse (521000) divergent sur les partiels.
**Origine** : comportement hérité, présent aussi dans `AgentSpaceController::encaisser` (Android).
**Décision** : à trancher avec le comptable — un paiement partiel est un encaissement réel, il devrait générer une écriture `521000/411000` pour le montant reçu.
**Correctif possible** : `if (!in_array($recouvrement->statut, ['paye','partiel'])) return;` dans `ecrireRecouvrement`, puis rattrapage historique des partiels existants.
**Effort** : 5 min patch + 15 min rattrapage.

### 1.7 Modèles sans `$fillable` complet (leçon D4-a)
**Impact** : `Caisse::$fillable` n'incluait pas `agence_id`, `type_caisse`, `caisse_parente_id`. Résultat : `Caisse::create(['agence_id' => X])` ignorait silencieusement le champ, créant des caisses avec `agence_id=NULL`. 30/43 caisses historiques étaient dans cet état.
**Leçon** : tout ajout de colonne à une table doit systématiquement vérifier que le `$fillable` du modèle correspondant est à jour. Sinon les `create()` / `update()` de masse échouent silencieusement.
**Vérification systématique** : `grep "protected \$fillable" app/Models/*.php` doit correspondre aux `SHOW COLUMNS` de chaque table.
**Correctif appliqué** : `Caisse::$fillable` corrigé (commit D4-a).

### 1.8 Recalcul global des caisses (D4-c accidentel)
**Contexte** : lors du diagnostic D4-c, la méthode `recalculer()` a été appelée via `clone` sur chaque caisse. Or `recalculer()` sauvegarde (`$caisse->save()`), donc le `clone` en Eloquent conservant l'ID a modifié les vraies lignes. Les 43 caisses ont donc été recalculées et persistées.
**Impact** : 18 caisses modifiées (delta global +223 930,23 FCFA). Les valeurs sont celles du nouveau multi-rôles, cohérentes avec les totaux consolidés (Mensah 220 050, Chef 100 500, Gérante 196 000 — tous stables).
**Backup disponible** : `/home/sourougnon/backups/caisses_20261208_200358.json`
**Leçon** : pour un diagnostic, ne jamais appeler une méthode qui contient `save()`. Utiliser une copie indépendante (`$copie = $caisse->replicate(); $copie->id = null;`) ou une méthode dédiée `calculerSansSauvegarder()`.

### 1.9 Caisse 14 : remise valide sans `remise_id`
**Impact** : caisse 14 (Mensah, 2026-08-24) contient 1 mouvement `remise valide 5000` avec `remise_id=NULL`. La caisse 15 (Chef, même date) contient 1 mouvement `versement valide 5000` avec même référence `REMISE-NJG6HRCL`, également `remise_id=NULL`.
**Effet** : la remise a été validée côté chef (`versement valide`) mais le lien `remise_id` n'a pas été propagé côté agent.
**Correctif** : à investiguer — soit bug historique dans `validerRemise` (avant 4b08d8f), soit remise créée manuellement hors flux normal. Effort : 15 min + test.
**Priorité** : basse (données historiques figées).

### 1.10 Caisses négatives (comportement attendu)
**Impact** : caisse 14 (-5 000), caisse 36 (-17 000) — toutes deux pour Mensah. Représentent une remise déclarée un jour où l'agent n'a pas encaissé sur la même caisse journalière.
**Comportement** : **attendu** par la règle D4 (caisse agent reflète le terrain). Le négatif signifie « l'agent doit au système ce jour-là ». Compensé par d'autres caisses de l'agent (Mensah total consolidé 220 050 stable).
**Aucune action** — documenter comme fonctionnel.

### 1.11 Ventes terminées avec épargnes en 'collecte'
**Impact** : certaines ventes `statut='termine'` conservent des épargnes en `statut='collecte'` au lieu de `a_restituer`. Exemple : vente `7ea546c4`, 21 épargnes (5 000 FCFA) toujours en `collecte`.
**Cause probable** : la vente a été passée à `termine` par une voie qui ne déclenchait pas la bascule des épargnes (ancien code, avant l'ajout de la logique dans `mettreAJourStatutGlobal`).
**Correctif** : audit des ventes terminées avec épargnes en `collecte`. Pour chaque vente concernée, décider si les épargnes ont été rendues (hors système ?) ou non. Ne rien modifier sans validation métier.
**Priorité** : basse (comptabilité impactée, mais aucune donnée cassée).

### 1.12 Écritures comptables historiques épargne (422000)
**Impact** : 16 écritures `521000/422000` (4 800 FCFA) existent dans `journals`, générées avant la décision métier « épargne hors comptabilité ».
**Décision** : ne pas contre-passer maintenant (base bientôt purgée pour nouveaux tests).
**Si la base devait survivre** : script `UPDATE journals SET ...` après sauvegarde, pour chaque écriture `521000/422000` → écriture inverse `422000/521000` idempotente.
**Priorité** : basse (données figées, aucun flux actif).

### 1.13 Épargnes sans statut (-1000 × 2, 25/08)
**Impact** : 2 épargnes avec `statut=''` (chaîne vide) au lieu de `defalquee`/`collecte` (montant -1000).
**Cause** : probable défalcation historique créée avant que l'enum statut soit posée.
**Décision** : laisser tel quel (base bientôt purgée).
**Priorité** : basse.

### 1.14 Trait `BelongsToAgence` — fallback imparfait en multi-agences
**Impact** : le trait pose `agence_id` sur `creating` à partir de `agent_id`/`user_id`, puis de l'utilisateur authentifié. En multi-agences :
- `Recouvrement` prend `agent_id` avant `vente.agence_id` → incohérence si un agent d'agence 2 encaisse une vente d'agence 1.
- `MouvementCaisse` ignore `recouvrement_id` et `caisse_id` → un mouvement lié à un recouvrement d'agence 2 créé par un user d'agence 1 prend l'agence 1.
**Comportement actuel** : sans impact (1 seule agence, tout = 1). Deviendra visible dès la 2ᵉ agence.
**Correctif** : ordre de fallback `vente.agence_id` > `agent_id` pour `Recouvrement` ; ajouter `recouvrement.agence_id` puis `caisse.agence_id` pour `MouvementCaisse`. Effort ~30 min.
**Priorité** : moyenne (à faire avant la 2ᵉ agence).

### 1.15 `/dashboard` accessible à `chef_agence` sans filtre agence
**Impact** : `DashboardController::index()` n'a pas de `Request`, donc ne lit pas `?agence_id=`. Un chef qui appelle `GET /api/dashboard` voit toutes les agences (route dans `role:chef_agence,gerante`).
**Correctif** : ajouter `index(Request $request)` + `resolveAgence`, ou restreindre la route à `role:gerante`. Effort ~30 min.
**Priorité** : moyenne (fuite inter-agences potentielle).

### 1.16 Doublon de route `validerRemise`
**Impact** : `routes/api.php` lignes 146-147 — deux routes identiques `POST /caisse/remise/{reference}/valider → CaisseController@validerRemise`. Sans effet fonctionnel (la 2ᵉ écrase la 1ʳᵉ), mais signe d'un collage accidentel.
**Correctif** : supprimer une ligne. Effort : 1 min.
**Priorité** : basse (nettoyage).

### 1.17 `resolveAgence` dupliqué dans les contrôleurs
**Impact** : `ComptabiliteController`, `DashboardGroupeController`, `StatistiquesController` (et `DashboardController` à venir) contiennent chacun une méthode `resolveAgence(Request)` privée identique ou quasi-identique.
**Correctif** : extraire dans un trait `App\Http\Controllers\Concerns\FiltreAgence`. Effort ~20 min.
**Priorité** : basse (dette de duplication).

### 1.18 `RapportController` et `CaisseController` — pas de filtre gérante
**Impact** : les deux contrôleurs sont hors de `estEndpointAgence` (retirés au commit `09e6aa7`) parce qu'ils ne lisent pas `$request->agence_id` pour la gérante. `RapportController` filtre seulement pour le chef (lignes 20-21, 63-64). `CaisseController` ne filtre pas du tout pour la gérante.
**Correctif** : ajouter `resolveAgence` + filtre `agence_id` dans `RapportController::ventes`, `recouvrements` et dans `CaisseController::index`, `historique`, `mouvementsRecents`, `consolidee`. Effort ~1 h.
**Priorité** : moyenne (la gérante ne peut pas filtrer ses rapports/caisses par agence).

### 1.19 `Caisse` n'utilise pas `BelongsToAgence`
**Impact** : le modèle `Caisse` a une colonne `agence_id` (et `$fillable` corrigé en D4-a), mais n'utilise pas le trait `BelongsToAgence`. Les sites de création de `Caisse` doivent poser `agence_id` explicitement, sinon NULL.
**Correctif** : ajouter `use \App\Models\Concerns\BelongsToAgence;` à `Caisse`, ou vérifier que chaque site de création passe `agence_id`. Effort ~15 min.
**Priorité** : basse (à vérifier avec 2ᵉ agence).

### 1.20 Fiche Employe : hook `User::created` — promotion chef non gérée
**Impact** : le hook `User::created` crée une fiche `Employe` pour `agent` et `chef_agence`. Mais `ParametreController::storeAgence` (ligne 41) **promeut** un User existant en `chef_agence` via `update()` — le hook `created` ne voit pas ce cas. Le poste Employe reste `Agent de terrain` après promotion.
**Décision** : ne pas automatiser la mise à jour du poste. La gérante peut corriger via « Modifier employé » dans RH.
**Alternative future** : hook `updated` qui met `Employe.poste = "Chef d'agence"` si `role` passe à `chef_agence`.
**Priorité** : basse (le poste est déclaratif).

### 1.21 `date_embauche` = date de création du compte, pas vraie date d'embauche
**Impact** : le hook pose `date_embauche = now()`. Un User créé après une embauche réelle (import, saisie tardive) aura une date incorrecte → paie calculée sur mauvaise période.
**Décision** : accepter pour l'instant. La gérante ajuste via « Modifier employé ».
**Priorité** : basse.

### 1.22 `POST /rh/employes` reste API orpheline
**Impact** : endpoint sans UI (pas de bouton « Ajouter employé » dans RH). Le hook `User::created` crée automatiquement les fiches, donc l'endpoint est redondant pour le flux normal.
**Décision** : garder (utile en maintenance : créer une fiche pour un User existant sans fiche, ou modifier manuellement).
**Priorité** : basse (documentation).

### 1.23 Import Excel d'agents — n'existe pas encore
**Impact** : seul `ClientsImport` (débiteurs) existe. La question sur les fiches Employe pour les agents importés via Excel portera sur un futur feature.
**Prévoyance** : le hook `User::created` couvrira automatiquement les fiches Employe le jour où l'import sera créé (pas besoin d'y penser dans l'import).
**Priorité** : information.

### 1.24 Filtre agence gérante : limité à 3 pages sur 18
**Impact** : le sélecteur d'agence n'a d'effet que sur Dashboard, Comptabilité et Statistiques. Il est masqué sur les 15 autres pages (`#agence-globale-wrapper` + toggle dans `loadPage()`).
**StockController / DebiteurController** : `agence_id` n'est lu que dans `entree()` / `store()` (écritures), pas dans `index()`.
**Pour étendre** : patcher les `index()` de Stock, Debiteur, Vente, Caisse et Rapport (~2-4 h). Priorité basse (une seule agence active).

### 1.25 Balance front : format objet (RÉSOLU)
`data.forEach` sur un objet + absence de `.catch()` laissaient « Chargement… » à l'écran. Corrigé : `.then()` adapté, `.catch()`, affichage de `equilibree`.

### 1.26 RH : prompt() natifs (RÉSOLU)
Les deux `prompt()` (Présences et `rhCalculerSalaires`) sont remplacés par `rhPromptPeriode()` (modale Tailwind, `<input type="month">`).

### 1.27 User sans relation `agence()` (OUVERT)
**Impact** : `User` a une colonne `agence_id` mais pas de relation `belongsTo(Agence::class)`. Tout code qui fait `$user->agence` lève `RelationNotFoundException`. Cas avéré : `RessourcesHumainesController::fichePaie()` (corrigé en lisant `agence_id` + `Agence::find()`).
**Correctif complet** : ajouter `public function agence() { return $this->belongsTo(Agence::class); }` dans `User.php`.
**Priorité** : basse (correctif ponctuel suffit ; la relation est une amélioration de cohérence).

### 1.28 Fiche de paie : 4 points cosmétiques (OUVERT)
**En-tête vide** (Téléphone/Email/RCCM) : champs `agences` non renseignés → remplir via `Paramètres → Agences`.
**Montants à 0** : `TestModif Test` n'a pas de `salaire_base` configuré → config RH à renseigner.
**Jours ouvrables 25 vs 26** : `fichePaieParEmploye()` crée avec 26, le calcul mensuel met 25 → harmoniser.
**« - 0 FCFA » en rouge** : la vue applique `-` même quand le montant est 0 → conditionnel.
**Priorité** : basse (fonctionnel en l'état).

### 1.29 Fiche de paie : test avec vrai salaire non effectué (OUVERT)
À valider avec un employé dont `salaire_base > 0` + une retenue : brut = base × jours, net = brut - retenues.
