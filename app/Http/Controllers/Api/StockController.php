<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MouvementStock;
use App\Models\Produit;
use App\Models\StockAgence;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class StockController extends Controller
{
    public function index()
    {
        $produits = Produit::where('actif', true)->get();
        $nbProduits = $produits->count();
        
        // Calcul basé sur les produits actifs (source de vérité unique)
        $valeurAchat = $produits->sum(function($p) { 
            return ($p->stock ?? 0) * ($p->prix_achat ?? 0); 
        });
        
        $valeurVente = $produits->sum(function($p) { 
            return ($p->stock ?? 0) * ($p->prix_vente ?? 0); 
        });
        
        $caAttendu = $valeurVente - $valeurAchat;

        return response()->json([
            'nb_produits' => $nbProduits,
            'valeur_totale_achat' => $valeurAchat,
            'valeur_totale_vente' => $valeurVente,
            'ca_attendu' => $caAttendu,
            'produits' => $produits
        ]);
    }

    public function mouvements()
    {
        $mouvements = MouvementStock::with(['produit', 'user'])->latest()->get();
        return response()->json($mouvements);
    }

    public function entree(Request $request)
    {
        // SÉCURITÉ : Seule la gérante peut approvisionner les stocks des agences
        if ($request->user()->role !== 'gerante') {
            return response()->json(['error' => 'Seule la gérante peut approvisionner les stocks.'], 403);
        }

        $request->validate([
            'produit_id' => 'required|exists:produits,uuid',
            'quantite' => 'required|integer|min:1',
            'prix_achat' => 'nullable|numeric|min:0',
            'fournisseur' => 'nullable|string',
            'reference' => 'nullable|string',
            'agence_id' => 'required|exists:agences,id', // Obligatoire pour la gérante
        ]);

        $produit = Produit::where('uuid', $request->produit_id)->firstOrFail();
        
        \Illuminate\Support\Facades\DB::transaction(function() use ($request, $produit) {
            $agenceId = $request->agence_id;
            
            $stockAgence = StockAgence::firstOrCreate(
                ['agence_id' => $agenceId, 'produit_id' => $produit->id],
                ['quantite' => 0, 'seuil_alerte' => $produit->seuil_alerte ?? 5]
            );

            $stockAvant = $stockAgence->quantite;
            $stockAgence->increment('quantite', $request->quantite);
            $stockApres = $stockAgence->quantite;

            // Le stock global est synchronisé automatiquement par l'Observer,
            // mais on garde la trace du mouvement
            \App\Models\MouvementStock::create([
                'uuid' => \Illuminate\Support\Str::uuid(),
                'produit_id' => $produit->id,
                'user_id' => $request->user()->id,
                'agence_id' => $agenceId,
                'type' => 'entree',
                'action' => 'creation',
                'quantite' => $request->quantite,
                'prix_unitaire' => $request->prix_achat ?? $produit->prix_achat,
                'fournisseur' => $request->fournisseur,
                'reference' => $request->reference,
                'stock_avant' => $stockAvant,
                'stock_apres' => $stockApres,
                'date_mouvement' => now(),
            ]);
        });

        return response()->json(['success' => true, 'message' => 'Stock alloué avec succès à l agence.']);
    }

    public function sortie(Request $request)
    {
        $request->validate([
            'produit_id' => 'required|exists:produits,uuid',
            'quantite' => 'required|integer|min:1',
            'type' => 'required|in:perte,retour',
            'motif' => 'required|string|min:3|max:500',
        ]);

        $user = $request->user();
        if (!$user->agence_id) {
            return response()->json(['error' => "Votre compte n'est rattaché à aucune agence."], 422);
        }

        $produit = Produit::where('uuid', $request->produit_id)->firstOrFail();
        $quantite = (int) $request->quantite;

        return \Illuminate\Support\Facades\DB::transaction(function () use ($user, $produit, $quantite, $request) {
            $ligne = StockAgence::where('agence_id', $user->agence_id)
                ->where('produit_id', $produit->id)
                ->lockForUpdate()
                ->first();

            $dispo = $ligne ? (int) $ligne->quantite : 0;
            if ($dispo < $quantite) {
                return response()->json([
                    'error' => 'Stock insuffisant pour ' . $produit->nom . ' : disponible ' . $dispo . ', demandé ' . $quantite
                ], 422);
            }

            $stockAvant = $dispo;
            $stockApres = $dispo - $quantite;
            $ligne->decrement('quantite', $quantite);

            MouvementStock::create([
                'uuid' => Str::uuid(),
                'produit_id' => $produit->id,
                'user_id' => $user->id,
                'type' => 'sortie',
                'action' => $request->type,
                'date_mouvement' => now(),
                'quantite' => $quantite,
                'prix_unitaire' => 0,
                'stock_avant' => $stockAvant,
                'stock_apres' => $stockApres,
                'motif' => $request->motif,
                'created_at' => now(),
            ]);

            return response()->json(['success' => true, 'stock' => $stockApres]);
        });
    }

    public function inventaire(Request $request)
    {
        $request->validate([
            'produit_id' => 'required|exists:produits,uuid',
            'stock_reel' => 'required|integer|min:0',
            'motif' => 'required|string|min:3|max:500',
        ]);

        $user = $request->user();
        if (!$user->agence_id) {
            return response()->json(['error' => "Votre compte n'est rattaché à aucune agence."], 422);
        }

        $produit = Produit::where('uuid', $request->produit_id)->firstOrFail();
        $stockReel = (int) $request->stock_reel;

        return \Illuminate\Support\Facades\DB::transaction(function () use ($user, $produit, $stockReel, $request) {
            $ligne = StockAgence::where('agence_id', $user->agence_id)
                ->where('produit_id', $produit->id)
                ->lockForUpdate()
                ->first();

            $stockAvant = $ligne ? (int) $ligne->quantite : 0;
            $ecart = $stockReel - $stockAvant;

            if (!$ligne) {
                StockAgence::create([
                    'agence_id' => $user->agence_id,
                    'produit_id' => $produit->id,
                    'quantite' => $stockReel,
                    'seuil_alerte' => $produit->seuil_alerte ?? 5,
                ]);
            } else {
                $ligne->update(['quantite' => $stockReel]);
            }

            MouvementStock::create([
                'uuid' => Str::uuid(),
                'produit_id' => $produit->id,
                'user_id' => $user->id,
                'type' => 'inventaire',
                'action' => 'inventaire',
                'date_mouvement' => now(),
                'quantite' => abs($ecart),
                'prix_unitaire' => 0,
                'stock_avant' => $stockAvant,
                'stock_apres' => $stockReel,
                'motif' => $request->motif,
                'created_at' => now(),
            ]);

            return response()->json(['success' => true, 'ecart' => $ecart]);
        });
    }

    public function updateMouvement(Request $request, $id)
    {
        // [gerante-seule]
        if (request()->user()?->role !== 'gerante') {
            return response()->json(['error' => 'Action reservee a la gerante.'], 403);
        }
        $mouvement = MouvementStock::findOrFail($id);
        
        // Créer un nouveau mouvement de type modification
        $newMouvement = MouvementStock::create([
            'uuid' => Str::uuid(),
            'produit_id' => $mouvement->produit_id,
            'user_id' => $request->user()->id,
            'type' => $mouvement->type,
            'action' => 'modification',
            'quantite' => $request->quantite ?? $mouvement->quantite,
            'prix_unitaire' => $request->prix_unitaire ?? $mouvement->prix_unitaire,
            'stock_avant' => $mouvement->stock_avant,
            'stock_apres' => $mouvement->stock_apres,
            'fournisseur' => $request->fournisseur ?? $mouvement->fournisseur,
            'motif' => 'Modification du mouvement #' . $mouvement->id,
            'created_at' => now(),
        ]);
        
        // Mettre à jour le mouvement original
        if ($request->has('quantite')) {
            $diff = $request->quantite - $mouvement->quantite;
            if ($mouvement->produit) {
                $mouvement->produit->stock += $diff;
                $mouvement->produit->save();
            }
            $mouvement->quantite = $request->quantite;
            $mouvement->stock_apres = $mouvement->stock_avant + $request->quantite;
        }
        if ($request->has('prix_unitaire')) $mouvement->prix_unitaire = $request->prix_unitaire;
        if ($request->has('fournisseur')) $mouvement->fournisseur = $request->fournisseur;
        $mouvement->save();
        
        return response()->json(['success' => true]);
    }

    public function deleteMouvement($id)
    {
        // [gerante-seule]
        if (request()->user()?->role !== 'gerante') {
            return response()->json(['error' => 'Action reservee a la gerante.'], 403);
        }
        $mouvement = MouvementStock::find($id);

        if (!$mouvement) {
            return response()->json([
                "success" => false,
                "error" => "Mouvement de stock non trouvé."
            ], 404);
        }

        \Illuminate\Support\Facades\DB::beginTransaction();
        try {
            $produit = $mouvement->produit;

            if ($produit) {
                if (in_array($mouvement->type, ["entree", "retour"])) {
                    $produit->stock = max(0, $produit->stock - $mouvement->quantite);
                } elseif (in_array($mouvement->type, ["sortie", "vente", "perte"])) {
                    $produit->stock += $mouvement->quantite;
                }
                $produit->save();
            }

            $mouvement->delete();

            \Illuminate\Support\Facades\DB::commit();

            return response()->json([
                "success" => true,
                "message" => "Mouvement supprimé avec succès."
            ]);
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\DB::rollBack();
            return response()->json([
                "success" => false,
                "error" => "Erreur lors de la suppression : " . $e->getMessage()
            ], 500);
        }
    }
}