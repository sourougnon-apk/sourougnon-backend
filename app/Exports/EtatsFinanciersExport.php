<?php

namespace App\Exports;

use App\Models\Journal;
use App\Models\MouvementCaisse;
use App\Models\Recouvrement;
use App\Models\Vente;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;

class EtatsFinanciersExport implements FromArray, WithHeadings, WithColumnFormatting, WithColumnWidths, WithEvents, ShouldAutoSize
{
    protected Request $request;
    protected array $rows = [];

    public function __construct(Request $request)
    {
        $this->request = $request;
        $this->rows = $this->construire();
    }

    protected function construire(): array
    {
        $debut = $this->request->date_debut ?? now()->startOfMonth()->toDateString();
        $fin   = $this->request->date_fin   ?? now()->toDateString();

        $user = $this->request->user();
        $agenceId = null;
        if ($user && $user->role === 'chef_agence' && $user->agence_id) {
            $agenceId = (int) $user->agence_id;
        } elseif ($user && $user->role === 'gerante' && $this->request->filled('agence_id')) {
            $agenceId = (int) $this->request->agence_id;
        }

        // Chiffre d'affaires
        $ventesQuery = Vente::actives()
            ->whereDate('date_debut', '>=', $debut)
            ->whereDate('date_debut', '<=', $fin);
        if ($agenceId !== null) $ventesQuery->where('agence_id', $agenceId);
        $chiffreAffaires = (float) $ventesQuery->sum('montant_total');

        // Encaissements
        $recQuery = Recouvrement::where('statut', 'paye')
            ->whereDate('date_recouvrement', '>=', $debut)
            ->whereDate('date_recouvrement', '<=', $fin);
        if ($agenceId !== null) $recQuery->where('agence_id', $agenceId);
        $encaissements = (float) $recQuery->sum('montant');

        // Charges (journal filtré par agence)
        $chargesQuery = Journal::where('compte_debit', 'like', '601%')
            ->whereDate('date_ecriture', '>=', $debut)
            ->whereDate('date_ecriture', '<=', $fin);
        if ($agenceId !== null) {
            $venteIds = Vente::where('agence_id', $agenceId)->pluck('id');
            $recIds = Recouvrement::where('agence_id', $agenceId)->pluck('id');
            $mvtIds = MouvementCaisse::where('agence_id', $agenceId)->pluck('id');
            $chargesQuery->where(function ($q) use ($venteIds, $recIds, $mvtIds) {
                $q->whereIn('vente_id', $venteIds)
                    ->orWhereIn('recouvrement_id', $recIds)
                    ->orWhereIn('mouvement_caisse_id', $mvtIds);
            });
        }
        $charges = (float) $chargesQuery->sum('montant');

        // Valeur stock
        if ($agenceId !== null) {
            $valeurStock = (float) \DB::table('stocks_agences')
                ->join('produits', 'produits.id', '=', 'stocks_agences.produit_id')
                ->where('stocks_agences.agence_id', $agenceId)
                ->where('produits.actif', true)
                ->sum(\DB::raw('stocks_agences.quantite * produits.prix_achat'));
        } else {
            $valeurStock = (float) \App\Models\Produit::where('actif', true)->get()->sum(fn($p) => $p->stock * $p->prix_achat);
        }

        $beneficeBrut = $chiffreAffaires - $charges;
        $actifTotal   = $valeurStock + $encaissements;
        $passifTotal  = $chiffreAffaires - $encaissements;

        return [
            ['COMPTE DE RÉSULTAT', ''],
            ["Chiffre d'affaires", $chiffreAffaires],
            ['Encaissements', $encaissements],
            ['Charges', $charges],
            ['Bénéfice brut', $beneficeBrut],
            ['Valeur stock', $valeurStock],
            ['', ''],
            ['BILAN SYNTHÉTIQUE', ''],
            ['Actif total', $actifTotal],
            ['Passif total', $passifTotal],
        ];
    }

    public function array(): array
    {
        return $this->rows;
    }

    public function headings(): array
    {
        return ['Indicateur', 'Valeur'];
    }

    public function columnFormats(): array
    {
        return [
            'B' => '#,##0.00" FCFA"',
        ];
    }

    public function columnWidths(): array
    {
        return [
            'A' => 35,
            'B' => 22,
        ];
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();
                $lastRow = $sheet->getHighestDataRow();

                // En-tête général
                $sheet->getStyle('A1:B1')->applyFromArray([
                    'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF'], 'size' => 11],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '0066FF']],
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
                    'borders' => ['allBorders' => ['borderStyle' => 'thin', 'color' => ['rgb' => 'CCCCCC']]],
                ]);
                $sheet->getRowDimension(1)->setRowHeight(28);

                // Surligner les lignes de sections (COMPTE DE RÉSULTAT / BILAN SYNTHÉTIQUE)
                foreach ([2, 9] as $sectionRow) {
                    $sheet->getStyle('A' . $sectionRow . ':B' . $sectionRow)->applyFromArray([
                        'font' => ['bold' => true, 'color' => ['rgb' => '0066FF'], 'size' => 11],
                        'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'DBEAFE']],
                    ]);
                    $sheet->mergeCells('A' . $sectionRow . ':B' . $sectionRow);
                }

                // Surligner les totaux
                $sheet->getStyle('A6:B6')->applyFromArray([
                    'font' => ['bold' => true],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F1F5F9']],
                ]);
                $sheet->getStyle('A8:B8')->applyFromArray([
                    'font' => ['bold' => true],
                ]);

                // Bordures du corps
                if ($lastRow > 1) {
                    $sheet->getStyle('A2:B' . $lastRow)->applyFromArray([
                        'borders' => ['allBorders' => ['borderStyle' => 'thin', 'color' => ['rgb' => 'E2E8F0']]],
                    ]);
                }

                $sheet->freezePane('A2');
            },
        ];
    }
}
