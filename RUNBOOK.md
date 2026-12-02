# Runbook — sourougnon-backend

Commandes à lancer depuis `~/sourougnon-backend`.

## Deploiement
    git pull origin master
    composer install --no-dev --optimize-autoloader
    php artisan migrate --force
    php artisan optimize:clear
    php artisan config:cache

## Verification quotidienne
    tail -50 storage/logs/laravel.log
    php artisan tinker --execute="echo App\Models\Recouvrement::whereDate('date_recouvrement', now()->toDateString())->sum('montant') . ' F collectes aujourd hui' . PHP_EOL;"

## Penalites non traitees (> 24h)
    php artisan tinker --execute="echo App\Models\Penalite::where('statut','en_attente')->where('date_appliquee','<',now()->subDay()->toDateString())->count() . ' penalites en retard' . PHP_EOL;"

## Recalcul manuel d une caisse
    php artisan tinker --execute="$c = App\Models\Caisse::where('statut','ouverte')->first(); if($c) App\Services\CaisseService::recalculer($c);"

## Sauvegarde
Dump MySQL quotidien a planifier depuis la console Alwaysdata.
Emplacement recommande : ~/backups/
Restauration testee une fois par trimestre.

## Notes
- QUEUE_CONNECTION=sync : pas de worker, pas de failed_jobs. Les jobs tournent en synchrone.
- Cache-busting frontend : incrementer ?v=YYYYMMDDX dans les 2 index.html apres chaque deploiement JS.
- Apres un patch financier : re-tester la cloture de vente avec penalite impayee.

## Dette technique
Voir KNOWN-ISSUES.md.
