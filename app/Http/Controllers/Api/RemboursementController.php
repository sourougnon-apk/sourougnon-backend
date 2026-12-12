<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DemandeRemboursement;
use App\Models\Vente;
use App\Services\ComptabiliteService;
use App\Services\ScoreSolvabiliteService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class RemboursementController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $query = DemandeRemboursement::with(['vente.debiteur', 'demandeur:id,nom,prenom', 'validateur:id,nom,prenom']);

        // Chef : ne voit que ses propres demandes. Gerante : voit tout.
        if ($user && $user->role === 'chef_agence') {
            $query->where('demandeur_id', $user->id);
        }

        $demandes = $query->orderByDesc('created_at')->get();

        return response()->json($demandes);
    }

    public function store(Request $request)
    {
        $request->validate([
            'vente_id' => 'required|exists:ventes,uuid',
        ]);

        $vente = Vente::where('uuid', $request->vente_id)->firstOrFail();

        if ($vente->montantCreditPaye() <= 0) { abort(422, 'Aucun paiement à rembourser.'); }
        if ($vente->statut !== 'en_cours') {
            abort(422, 'Vente non éligible au remboursement.');
        }

        if ($vente->demandeRemboursement()->whereIn('statut', ['en_attente','validee'])->exists()) {
            abort(422, 'Une demande est déjà en cours ou validée pour cette vente.');
        }

        $demande = DemandeRemboursement::create([
            'uuid' => Str::uuid(),
            'vente_id' => $vente->id,
            'demandeur_id' => $request->user()->id,
            'montant_credit_paye' => $vente->montantCreditPaye(),
            'montant_rembourse' => round($vente->montantCreditPaye() * 0.5, 2),
            'montant_epargne_rembourse' => round($vente->montantEpargnePaye() * 0.5, 2),
            'statut' => 'en_attente',
            'motif_demande' => $request->input('motif'),
        ]);

        return response()->json([
            'success' => true,
            'demande' => $demande,
        ]);
    }

    public function valider(Request $request, string $uuid)
    {
        $demande = null;

        DB::transaction(function () use ($uuid, $request, &$demande) {
            $demande = DemandeRemboursement::where('uuid', $uuid)->lockForUpdate()->firstOrFail();

            if ($demande->statut !== 'en_attente') {
                abort(422, 'Demande déjà traitée.');
            }

            $vente = $demande->vente()->lockForUpdate()->first();

            // 1. Restitution stock + traçage
            foreach ($vente->venteProduits as $vp) {
                if ($vp->produit) {
                    $avant = (int) $vp->produit->stock;
                    $vp->produit->increment('stock', $vp->quantite);
                    \App\Models\MouvementStock::create([
                        'uuid' => Str::uuid(),
                        'produit_id' => $vp->produit_id,
                        'user_id' => $request->user()->id,
                        'type' => 'retour',
                        'action' => 'remboursement',
                        'quantite' => $vp->quantite,
                        'prix_unitaire' => $vp->prix_unitaire,
                        'stock_avant' => $avant,
                        'stock_apres' => $avant + $vp->quantite,
                        'motif' => 'Remboursement vente #' . substr($vente->uuid, 0, 8),
                        'created_at' => now(),
                    ]);
                }
            }

            // 2. Échéances restantes annulées
            $vente->echeances()
                ->whereIn('statut', ['en_attente', 'en_retard'])
                ->update(['statut' => 'annule', 'jours_retard' => 0]);

            // 3. Recouvrements marqués remboursés
            $vente->recouvrements()
                ->where('statut', 'paye')
                ->update(['statut' => 'rembourse']);

            // 4. Comptabilité
            ComptabiliteService::contrepasserVente($vente, $request->user()->id);
            ComptabiliteService::ecrireRemboursement($vente, $demande, $request->user()->id);

            // 4.5. Restitution automatique des épargnes (50% rendu, statut consommé)
            $caisseAgent = \App\Services\CaisseService::getCaisseActive($vente->agent_id, 'jour');
            $epargneRestituee = false;
            foreach ($vente->epargnes()->whereIn('statut', ['collecte','a_restituer','en_restitution'])->get() as $epargne) {
                $montantRendu = round((float) $epargne->montant * 0.5, 2);
                if ($montantRendu > 0) {
                    $mvt = \App\Models\MouvementCaisse::create([
                        'uuid' => Str::uuid(),
                        'caisse_id' => $caisseAgent->id,
                        'user_id' => $vente->agent_id,
                        'type' => 'restitution_epargne',
                        'montant' => $montantRendu,
                        'reference' => 'REST-' . substr($epargne->uuid, 0, 8),
                        'motif' => 'Restitution 50% épargne (remboursement) - ' . ($vente->debiteur->nom ?? 'client'),
                        'date_mouvement' => now(),
                        'statut_validation' => 'en_attente',
                    ]);
                    $epargne->update([
                        'statut' => 'recuperee',
                        'recuperee_par' => auth()->id(),
                        'date_recuperation' => now(),
                        'mouvement_caisse_id' => $mvt->id,
                    ]);
                    $epargneRestituee = true;
                } else {
                    $epargne->update(['statut' => 'recuperee', 'date_recuperation' => now()]);
                }
            }
            if ($epargneRestituee) {
                \App\Services\CaisseService::recalculer($caisseAgent);
            }

            // 5. Vente annulée
            $vente->update([
                'statut' => 'annule',
                'motif_annulation' => 'incapacite_paiement',
            ]);

            $demande->update([
                'statut' => 'validee',
                'validateur_id' => $request->user()->id,
                'date_validation' => now(),
                'motif_validation' => $request->input('motif_validation') ?? $request->input('commentaire'),
            ]);

            \App\Services\NotificationService::notifierRemboursement($demande, 'validee');
        });

        if ($demande->vente->debiteur) {
            app(ScoreSolvabiliteService::class)->calculer($demande->vente->debiteur);
        }

        return response()->json(['success' => true, 'message' => 'Remboursement validé.']);
    }

    public function rejeter(Request $request, string $uuid)
    {
        $demande = DemandeRemboursement::where('uuid', $uuid)->firstOrFail();

        if ($demande->statut !== 'en_attente') {
            abort(422, 'Demande déjà traitée.');
        }

        $demande->update([
            'statut' => 'rejetee',
            'validateur_id' => $request->user()->id,
            'date_validation' => now(),
            'motif_validation' => $request->input('motif_validation') ?? $request->input('commentaire'),
        ]);

        return response()->json(['success' => true, 'message' => 'Demande rejetée.']);
    }
}
