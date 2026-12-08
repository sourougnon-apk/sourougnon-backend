<?php
namespace App\Http\Controllers\Api;
use App\Http\Controllers\Controller;
use App\Models\Recouvrement;
use App\Models\Vente;
use App\Models\User;
use App\Services\CaisseService;
use App\Services\ComptabiliteService;
use App\Services\NotificationService;
use App\Services\PaiementService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class RecouvrementController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $query = Recouvrement::with(['vente.debiteur', 'agent']);

        // Filtre agence : un chef ne voit que les recouvrements de son agence
        if ($user && $user->role === 'chef_agence' && $user->agence_id) {
            $query->where('agence_id', $user->agence_id);
        }

        if ($request->agent_id) {
            $query->whereHas('agent', fn($q) => $q->where('uuid', $request->agent_id));
        }
        if ($request->date) {
            $query->whereDate('date_recouvrement', $request->date);
        }
        if ($request->statut) {
            $query->where('statut', $request->statut);
        }
        return response()->json($query->orderByDesc('created_at')->limit(200)->get());
    }

    public function store(Request $request)
    {
        $request->validate([
            'vente_id' => 'required|exists:ventes,uuid',
            'agent_id' => 'required|exists:users,uuid',
            'montant' => 'required|numeric|min:0',
            'mode_paiement' => 'required|in:especes,mobile,autre',
            'statut' => 'nullable|in:paye,partiel,refus,absent,promesse',
        ]);

        $vente = Vente::where('uuid', $request->vente_id)->firstOrFail();
        $agent = User::where('uuid', $request->agent_id)->firstOrFail();

        if ($vente->statut !== 'en_cours') {
            return response()->json(['error' => 'Cette vente est terminée ou annulée.'], 422);
        }

        $statut = $request->statut ?? 'paye';
        $montant = (float) $request->montant;

        if (in_array($statut, ['paye', 'partiel']) && $montant <= 0) {
            return response()->json(['error' => 'Le montant doit être supérieur à 0 pour un paiement payé ou partiel.'], 422);
        }

        return DB::transaction(function () use ($request, $vente, $agent, $statut, $montant) {
            $recouvrement = Recouvrement::create([
                'uuid' => Str::uuid(),
                'vente_id' => $vente->id,
                'agent_id' => $agent->id,
                'montant' => $montant,
                'date_recouvrement' => $request->date_recouvrement ?? now()->toDateString(),
                'mode_paiement' => $request->mode_paiement,
                'statut' => $statut,
                'commentaire' => $request->commentaire ?? null,
                'synced' => true,
            ]);

            PaiementService::affecterPaiement($recouvrement);

            if (in_array($statut, ['paye', 'partiel']) && $montant > 0) {
                CaisseService::enregistrerRecouvrement($recouvrement);
                ComptabiliteService::ecrireRecouvrement($recouvrement);
            }

            $totalPaye = $vente->totalPaye();
            if ($totalPaye >= $vente->montant_total) {
                $vente->update(['statut' => 'termine']);
            }

            NotificationService::generer();

            return response()->json([
                'success' => true,
                'uuid' => $recouvrement->uuid,
                'reste_a_payer' => $vente->resteAPayer(),
                'vente_terminee' => $vente->statut === 'termine',
            ], 201);
        });
    }

    public function show(string $uuid)
    {
        return response()->json(Recouvrement::where('uuid', $uuid)->with(['vente.debiteur', 'agent'])->firstOrFail());
    }

    public function encaissementGroup(Request $request)
    {
        $request->validate([
            'agent_id' => 'required|exists:users,uuid',
            'paiements' => 'required|array|min:1',
            'paiements.*.vente_id' => 'required|exists:ventes,uuid',
            'paiements.*.montant' => 'required|numeric|min:0',
            'paiements.*.statut' => 'required|in:paye,partiel,refus,absent,promesse',
        ]);

        $agent = User::where('uuid', $request->agent_id)->firstOrFail();
        $resultats = [];

        DB::transaction(function () use ($request, $agent, &$resultats) {
            foreach ($request->paiements as $p) {
                $vente = Vente::where('uuid', $p['vente_id'])->firstOrFail();
                if ($vente->statut !== 'en_cours') continue;

                $statut = $p['statut'];
                $montant = (float) $p['montant'];

                $rec = Recouvrement::create([
                    'uuid' => Str::uuid(),
                    'vente_id' => $vente->id,
                    'agent_id' => $agent->id,
                    'montant' => $montant,
                    'date_recouvrement' => $p['date_recouvrement'] ?? now()->toDateString(),
                    'mode_paiement' => $p['mode_paiement'] ?? 'especes',
                    'statut' => $statut,
                    'commentaire' => $p['commentaire'] ?? null,
                    'synced' => true,
                ]);

                PaiementService::affecterPaiement($rec);

                if (in_array($statut, ['paye', 'partiel']) && $montant > 0) {
                    CaisseService::enregistrerRecouvrement($rec);
                    ComptabiliteService::ecrireRecouvrement($rec);
                }

                if ($statut === 'paye' && $vente->totalPaye() >= $vente->montant_total) {
                    $vente->update(['statut' => 'termine']);
                }

                $resultats[] = ['vente_uuid' => $vente->uuid, 'success' => true, 'reste' => $vente->resteAPayer()];
            }
        });

        NotificationService::generer();

        return response()->json(['success' => true, 'nb_traites' => count($resultats), 'details' => $resultats]);
    }
}
