<?php
namespace App\Http\Controllers\Api;
use App\Http\Controllers\Controller;
use App\Models\Journal;
use App\Models\Vente;
use App\Models\Recouvrement;
use App\Models\Produit;
use Illuminate\Http\Request;

class ComptabiliteController extends Controller
{
    /**
     * Applique un filtre par agence sur une requête Journal.
     * Chef agence : force son agence.
     * Gérante : optionnel via ?agence_id=N ; sans valeur, aucun filtre.
     */
    private function appliquerFiltreAgence($query, Request $request)
    {
        $user = $request->user();
        if (!$user) return $query;

        $agenceId = null;
        if ($user->role === 'chef_agence' && $user->agence_id) {
            $agenceId = (int) $user->agence_id;
        } elseif ($user->role === 'gerante' && $request->filled('agence_id')) {
            $agenceId = (int) $request->agence_id;
        }

        if ($agenceId === null) return $query;

        $venteIds = \App\Models\Vente::where('agence_id', $agenceId)->pluck('id');
        $recIds = \App\Models\Recouvrement::where('agence_id', $agenceId)->pluck('id');
        $mvtIds = \App\Models\MouvementCaisse::where('agence_id', $agenceId)->pluck('id');

        return $query->where(function($q) use ($venteIds, $recIds, $mvtIds) {
            $q->whereIn('vente_id', $venteIds)
              ->orWhereIn('recouvrement_id', $recIds)
              ->orWhereIn('mouvement_caisse_id', $mvtIds);
        });
    }

    public function journal(Request $request)
    {
        $query = Journal::where('type_compta', 'principale')->orderByDesc('date_ecriture')->orderByDesc('id');
        $query = $this->appliquerFiltreAgence($query, $request);
        if ($request->compte) $query->where(function($q) use ($request) { $q->where('compte_debit', $request->compte)->orWhere('compte_credit', $request->compte); });
        if ($request->date_debut) $query->whereDate('date_ecriture', '>=', $request->date_debut);
        if ($request->date_fin) $query->whereDate('date_ecriture', '<=', $request->date_fin);

        $page = max(1, (int) ($request->page ?? 1));
        $parPage = max(1, min(100, (int) ($request->par_page ?? 50)));
        $total = $query->count();
        $ecritures = $query->skip(($page - 1) * $parPage)->take($parPage)->get();

        return response()->json([
            'donnees' => $ecritures,
            'page' => $page,
            'par_page' => $parPage,
            'total' => $total,
            'total_pages' => (int) ceil($total / $parPage),
        ]);
    }

    public function grandLivre(Request $request)
    {
        $query = Journal::where('type_compta', 'principale')->orderBy('compte_debit')->orderBy('date_ecriture');
        $query = $this->appliquerFiltreAgence($query, $request);
        $journals = $query->get();
        $comptes = [];
        foreach ($journals as $j) {
            $debit = $j->compte_debit;
            $credit = $j->compte_credit;
            if (!isset($comptes[$debit])) $comptes[$debit] = ['compte' => $debit, 'libelle' => $this->libelleCompte($debit), 'debit' => 0, 'credit' => 0];
            if (!isset($comptes[$credit])) $comptes[$credit] = ['compte' => $credit, 'libelle' => $this->libelleCompte($credit), 'debit' => 0, 'credit' => 0];
            $comptes[$debit]['debit'] += $j->montant;
            $comptes[$credit]['credit'] += $j->montant;
        }
        foreach ($comptes as &$c) { $c['solde'] = $c['debit'] - $c['credit']; }
        return response()->json(array_values($comptes));
    }

    public function balance(Request $request)
    {
        $qDebits = Journal::where('type_compta', 'principale')->selectRaw('compte_debit AS compte, SUM(montant) AS total');
        $qDebits = $this->appliquerFiltreAgence($qDebits, $request);
        $debits = $qDebits->groupBy('compte_debit')->pluck('total', 'compte');

        $qCredits = Journal::where('type_compta', 'principale')->selectRaw('compte_credit AS compte, SUM(montant) AS total');
        $qCredits = $this->appliquerFiltreAgence($qCredits, $request);
        $credits = $qCredits->groupBy('compte_credit')->pluck('total', 'compte');

        $totalDebit = $debits->sum();
        $totalCredit = $credits->sum();

        return response()->json([
            'total_debit' => $totalDebit,
            'total_credit' => $totalCredit,
            'equilibree' => abs($totalDebit - $totalCredit) < 0.01,
            'equilibre' => abs($totalDebit - $totalCredit) < 0.01,
            'comptes' => $this->grandLivre($request)->original ?? [],
        ]);
    }

    public function etatsFinanciers(Request $request)
    {
        $debut = $request->date_debut ?? now()->startOfMonth()->toDateString();
        $fin = $request->date_fin ?? now()->toDateString();

        $user = $request->user();
        $agenceId = null;
        if ($user && $user->role === 'chef_agence' && $user->agence_id) {
            $agenceId = (int) $user->agence_id;
        } elseif ($user && $user->role === 'gerante' && $request->filled('agence_id')) {
            $agenceId = (int) $request->agence_id;
        }

        // Chiffre d'affaires : ventes filtrées par agence si besoin
        $ventesQuery = Vente::actives()
            ->whereDate('date_debut', '>=', $debut)
            ->whereDate('date_debut', '<=', $fin);
        if ($agenceId !== null) {
            $ventesQuery->where('agence_id', $agenceId);
        }
        $chiffreAffaires = $ventesQuery->sum('montant_total');

        // Encaissements : recouvrements filtrés
        $recQuery = Recouvrement::where('statut', 'paye')
            ->whereDate('date_recouvrement', '>=', $debut)
            ->whereDate('date_recouvrement', '<=', $fin);
        if ($agenceId !== null) {
            $recQuery->where('agence_id', $agenceId);
        }
        $encaissements = $recQuery->sum('montant');

        // Charges : journal filtré par agence
        $chargesQuery = Journal::where('compte_debit', 'like', '601%')
            ->whereDate('date_ecriture', '>=', $debut)
            ->whereDate('date_ecriture', '<=', $fin);
        $chargesQuery = $this->appliquerFiltreAgence($chargesQuery, $request);
        $charges = $chargesQuery->sum('montant');

        // Valeur du stock : par agence si filtre, globale sinon
        if ($agenceId !== null) {
            $valeurStock = \DB::table('stocks_agences')
                ->join('produits', 'produits.id', '=', 'stocks_agences.produit_id')
                ->where('stocks_agences.agence_id', $agenceId)
                ->where('produits.actif', true)
                ->sum(\DB::raw('stocks_agences.quantite * produits.prix_achat'));
        } else {
            $valeurStock = Produit::where('actif', true)->get()->sum(fn($p) => $p->stock * $p->prix_achat);
        }

        $beneficeBrut = $chiffreAffaires - $charges;

        return response()->json([
            'compte_resultat' => [
                'chiffre_affaires' => $chiffreAffaires,
                'encaissements' => $encaissements,
                'charges' => $charges,
                'benefice_brut' => $beneficeBrut,
                'valeur_stock' => $valeurStock,
            ],
            'bilan_synthetique' => [
                'actif_total' => $valeurStock + $encaissements,
                'passif_total' => $chiffreAffaires - $encaissements,
            ],
        ]);
    }

    public function exportJournal(Request $request)
    {
        $journal = $this->journal($request);
        $ecritures = $journal->original['donnees'] ?? $journal->original ?? [];

        $filename = 'journal_comptable_' . now()->format('Ymd_His') . '.csv';
        $path = storage_path('app/public/' . $filename);

        $f = fopen($path, 'w');
        fputcsv($f, ['Date', 'Numéro', 'Compte débit', 'Compte crédit', 'Libellé', 'Montant', 'Référence']);
        foreach ($ecritures as $e) {
            fputcsv($f, [$e['date_ecriture'], $e['numero_ecriture'], $e['compte_debit'], $e['compte_credit'], $e['libelle'], $e['montant'], $e['reference']]);
        }
        fclose($f);

        return response()->download($path, $filename)->deleteFileAfterSend(true);
    }

    public function exportGrandLivre(Request $request)
    {
        $grandLivre = $this->grandLivre($request)->original ?? [];
        $filename = 'grand_livre_' . now()->format('Ymd_His') . '.csv';
        $path = storage_path('app/public/' . $filename);
        $f = fopen($path, 'w');
        fputcsv($f, ['Compte', 'Libellé', 'Débit', 'Crédit', 'Solde']);
        foreach ($grandLivre as $ligne) {
            fputcsv($f, [$ligne['compte'], $ligne['libelle'], $ligne['debit'], $ligne['credit'], $ligne['solde']]);
        }
        fclose($f);
        return response()->download($path, $filename)->deleteFileAfterSend(true);
    }

    public function exportEtatsFinanciers(Request $request)
    {
        $etats = $this->etatsFinanciers($request)->original ?? [];
        $filename = 'etats_financiers_' . now()->format('Ymd_His') . '.csv';
        $path = storage_path('app/public/' . $filename);
        $f = fopen($path, 'w');
        fputcsv($f, ['Indicateur', 'Valeur']);
        fputcsv($f, ['Chiffre d\'affaires', $etats['compte_resultat']['chiffre_affaires'] ?? 0]);
        fputcsv($f, ['Encaissements', $etats['compte_resultat']['encaissements'] ?? 0]);
        fputcsv($f, ['Charges', $etats['compte_resultat']['charges'] ?? 0]);
        fputcsv($f, ['Bénéfice brut', $etats['compte_resultat']['benefice_brut'] ?? 0]);
        fputcsv($f, ['Valeur stock', $etats['compte_resultat']['valeur_stock'] ?? 0]);
        fputcsv($f, ['Actif total', $etats['bilan_synthetique']['actif_total'] ?? 0]);
        fputcsv($f, ['Passif total', $etats['bilan_synthetique']['passif_total'] ?? 0]);
        fclose($f);
        return response()->download($path, $filename)->deleteFileAfterSend(true);
    }

    private function libelleCompte(string $compte): string { return match(substr($compte, 0, 3)) { '411' => 'Clients', '521' => 'Caisse', '701' => 'Ventes', '601' => 'Charges', default => 'Compte ' . $compte }; }
    public function secondaire(Request $request)
    {
        $query = Journal::where('type_compta', 'secondaire')->orderByDesc('date_ecriture')->orderByDesc('id');
        // filtres similaires au journal principal
        if ($request->compte) {
            $query->where(function($q) use ($request) {
                $q->where('compte_debit', $request->compte)->orWhere('compte_credit', $request->compte);
            });
        }
        if ($request->date_debut) $query->whereDate('date_ecriture', '>=', $request->date_debut);
        if ($request->date_fin) $query->whereDate('date_ecriture', '<=', $request->date_fin);

        $page = max(1, (int) ($request->page ?? 1));
        $parPage = max(1, min(100, (int) ($request->par_page ?? 50)));
        $total = $query->count();
        $ecritures = $query->skip(($page - 1) * $parPage)->take($parPage)->get();

        $grandLivre = $this->grandLivreSecondaire();
        $balance = $this->balanceSecondaire();

        return response()->json([
            'donnees' => $ecritures,
            'page' => $page,
            'par_page' => $parPage,
            'total' => $total,
            'total_pages' => (int) ceil($total / $parPage),
            'grand_livre' => $grandLivre,
            'balance' => $balance,
        ]);
    }

    public function consolidee(Request $request)
    {
        $comptes = [];

        // Agréger les débits
        $debits = Journal::selectRaw('compte_debit AS compte, SUM(montant) AS total')
            ->groupBy('compte_debit')
            ->pluck('total', 'compte');

        // Agréger les crédits
        $credits = Journal::selectRaw('compte_credit AS compte, SUM(montant) AS total')
            ->groupBy('compte_credit')
            ->pluck('total', 'compte');

        // Fusionner les comptes
        $codes = $debits->keys()->merge($credits->keys())->unique()->sort();

        foreach ($codes as $code) {
            $debit = (float) ($debits[$code] ?? 0);
            $credit = (float) ($credits[$code] ?? 0);
            $comptes[] = [
                'compte' => $code,
                'libelle' => $this->libelleCompte((string) $code),
                'debit' => $debit,
                'credit' => $credit,
                'solde' => $debit - $credit,
            ];
        }

        return response()->json([
            'comptes' => $comptes,
            'total_debit' => array_sum(array_column($comptes, 'debit')),
            'total_credit' => array_sum(array_column($comptes, 'credit')),
        ]);
    }

    private function grandLivreSecondaire(): array
    {
        $journals = Journal::where('type_compta', 'secondaire')->orderBy('compte_debit')->orderBy('date_ecriture')->get();
        $comptes = [];
        foreach ($journals as $j) {
            $debit = $j->compte_debit;
            $credit = $j->compte_credit;
            if (!isset($comptes[$debit])) $comptes[$debit] = ['compte' => $debit, 'libelle' => $this->libelleCompte($debit), 'debit' => 0, 'credit' => 0];
            if (!isset($comptes[$credit])) $comptes[$credit] = ['compte' => $credit, 'libelle' => $this->libelleCompte($credit), 'debit' => 0, 'credit' => 0];
            $comptes[$debit]['debit'] += $j->montant;
            $comptes[$credit]['credit'] += $j->montant;
        }
        foreach ($comptes as &$c) { $c['solde'] = $c['debit'] - $c['credit']; }
        return array_values($comptes);
    }

    private function balanceSecondaire(): array
    {
        $debits = Journal::where('type_compta', 'secondaire')
            ->selectRaw('compte_debit AS compte, SUM(montant) AS total')
            ->groupBy('compte_debit')->pluck('total', 'compte');
        $credits = Journal::where('type_compta', 'secondaire')
            ->selectRaw('compte_credit AS compte, SUM(montant) AS total')
            ->groupBy('compte_credit')->pluck('total', 'compte');

        $totalDebit = $debits->sum();
        $totalCredit = $credits->sum();

        return [
            'total_debit' => $totalDebit,
            'total_credit' => $totalCredit,
            'equilibree' => abs($totalDebit - $totalCredit) < 0.01,
        ];
    }

}
