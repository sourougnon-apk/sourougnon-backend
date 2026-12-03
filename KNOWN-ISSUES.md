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
