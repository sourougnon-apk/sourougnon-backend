<?php
namespace App\Http\Controllers\Api;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\Employe;
use App\Models\Debiteur;
use App\Models\Vente;
use App\Models\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;

class AgentController extends Controller
{
    // Gérante : tous les agents. Chef d'agence : uniquement ceux de son agence.
    private function agentsVisibles(Request $request)
    {
        $q = User::where('role', 'agent');
        if ($request->user()->role === 'chef_agence') {
            $q->where('agence_id', $request->user()->agence_id);
        }
        return $q;
    }

    public function index(Request $request)
    {
        return response()->json($this->agentsVisibles($request)->orderBy('nom')->get(['uuid','nom','prenom','email','telephone','actif','agence_id','created_at']));
    }

    public function show(Request $request, string $uuid)
    {
        $agent = $this->agentsVisibles($request)->where('uuid', $uuid)->firstOrFail();
        $agent->load('debiteurs');
        return response()->json($agent);
    }

    public function store(Request $request)
    {
        $request->validate(['nom' => 'required','prenom' => 'required','email' => 'required|email|unique:users','agence_id' => 'nullable|exists:agences,id']);
        $agenceId = $request->agence_id;
        if (!$agenceId) {
            if (\App\Models\Agence::count() !== 1) {
                return response()->json(['error' => 'Veuillez choisir une agence pour cet agent.'], 422);
            }
            $agenceId = \App\Models\Agence::value('id');
        }
        $agent = User::create([
            'uuid' => Str::uuid(), 'nom' => $request->nom, 'prenom' => $request->prenom,
            'email' => $request->email, 'telephone' => $request->telephone ?? '',
            'role' => 'agent', 'password' => bcrypt($request->password ?? 'agent123'),
            'agence_id' => $agenceId,
        ]);

        // Créer automatiquement une fiche employé RH
        Employe::create([
            'uuid' => (string) Str::uuid(),
            'user_id' => $agent->id,
            'poste' => 'Agent de terrain',
            'date_embauche' => now()->toDateString(),
            'salaire_base' => 0,
            'mode_calcul' => 'journalier',
        ]);

        return response()->json(['success' => true, 'uuid' => $agent->uuid], 201);
    }

    public function update(Request $request, string $uuid)
    {
        $agent = $this->agentsVisibles($request)->where('uuid', $uuid)->firstOrFail();
        $request->validate([
            'email' => 'sometimes|email|unique:users,email,' . $agent->id,
            'actif' => 'sometimes|boolean',
        ]);
        $data = $request->only(['nom','prenom','email','telephone']);
        if ($request->password) { $data['password'] = bcrypt($request->password); }
        if ($request->has('actif')) {
            $data['actif'] = $request->boolean('actif');
            if (!$data['actif']) { $data['token'] = null; $data['token_expires_at'] = null; }
        }
        $agent->update($data);
        return response()->json(['success' => true]);
    }

    public function destroy(Request $request, string $uuid)
    {
        $agent = $this->agentsVisibles($request)->where('uuid', $uuid)->firstOrFail();
        if ($request->transfer_to) {
            $newAgentCheck = $this->agentsVisibles($request)->where('uuid', $request->transfer_to)->where('actif', true)->first();
            if (!$newAgentCheck || $newAgentCheck->id === $agent->id) {
                return response()->json(['error' => 'Agent de remplacement invalide'], 422);
            }
        }
        $transferToUuid = $request->transfer_to;
        $gerante = $request->user();
        $nbTransferes = 0;

        DB::transaction(function () use ($agent, $transferToUuid, $gerante, &$nbTransferes) {
            if ($transferToUuid) {
                $newAgent = User::where('uuid', $transferToUuid)->where('role', 'agent')->firstOrFail();

                $debiteurs = Debiteur::where('agent_id', $agent->id)->get();
                foreach ($debiteurs as $debiteur) {
                    // Calculer le taux de recouvrement et le reste à payer
                    $ventes = Vente::where('debiteur_id', $debiteur->id)->where('statut', 'en_cours')->get();
                    $totalRestant = 0;
                    $totalDu = 0;
                    foreach ($ventes as $vente) {
                        $totalDu += $vente->montant_total;
                        $totalRestant += $vente->resteAPayer();
                    }
                    $tauxRecouvrement = $totalDu > 0 ? round((($totalDu - $totalRestant) / $totalDu) * 100, 2) : 100;

                    $debiteur->update([
                        'agent_id' => $newAgent->id,
                        'ancien_agent_id' => $agent->id,
                        'date_transfert' => now(),
                        'taux_recouvrement_au_transfert' => $tauxRecouvrement,
                        'reste_a_payer_au_transfert' => $totalRestant,
                    ]);
                    $nbTransferes++;
                }

                // Créer l'audit log
                AuditLog::create([
                    'gerante_id' => $gerante->id,
                    'ancien_agent_id' => $agent->id,
                    'nouvel_agent_id' => $newAgent->id,
                    'nb_debiteurs_transferes' => $nbTransferes,
                    'details' => [
                        'ancien_agent' => $agent->nom . ' ' . $agent->prenom,
                        'nouvel_agent' => $newAgent->nom . ' ' . $newAgent->prenom,
                        'date' => now()->toDateTimeString(),
                    ],
                ]);
            }

            // Désactiver l'agent
            $agent->update(['actif' => false, 'token' => null, 'token_expires_at' => null]);
        });

        return response()->json([
            'success' => true,
            'nb_transferes' => $nbTransferes,
            'message' => "Agent désactivé. $nbTransferes débiteur(s) transféré(s)."
        ]);
    }

    // Historique complet d'un agent (export)
    public function exportHistory(Request $request, string $uuid)
    {
        $agent = $this->agentsVisibles($request)->where('uuid', $uuid)->firstOrFail();
        $debiteurs = Debiteur::where('agent_id', $agent->id)->with('ventes.recouvrements')->get();

        $data = [];
        foreach ($debiteurs as $d) {
            foreach ($d->ventes as $v) {
                $data[] = [
                    'Débiteur' => $d->nom . ' ' . $d->prenom,
                    'Téléphone' => $d->telephone,
                    'Quartier' => $d->quartier,
                    'Vente' => $v->uuid,
                    'Montant total' => $v->montant_total,
                    'Payé' => $v->totalPaye(),
                    'Restant' => $v->resteAPayer(),
                    'Statut' => $v->statut,
                ];
            }
        }

        return response()->json([
            'agent' => $agent->nom . ' ' . $agent->prenom,
            'nb_debiteurs' => $debiteurs->count(),
            'donnees' => $data,
        ]);
    }
}
