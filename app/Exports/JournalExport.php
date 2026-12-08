<?php

namespace App\Exports;

use App\Models\Journal;
use App\Models\MouvementCaisse;
use App\Models\Recouvrement;
use App\Models\Vente;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;

class JournalExport implements FromQuery, WithHeadings, WithMapping, WithColumnFormatting, WithColumnWidths, WithEvents, ShouldAutoSize
{
    protected Request $request;

    public function __construct(Request $request)
    {
        $this->request = $request;
    }

    public function query(): \Illuminate\Database\Eloquent\Builder
    {
        $query = Journal::where('type_compta', 'principale')->orderByDesc('date_ecriture')->orderByDesc('id');

        if ($this->request->filled('compte')) {
            $c = $this->request->compte;
            $query->where(function ($q) use ($c) {
                $q->where('compte_debit', $c)->orWhere('compte_credit', $c);
            });
        }
        if ($this->request->filled('date_debut')) {
            $query->whereDate('date_ecriture', '>=', $this->request->date_debut);
        }
        if ($this->request->filled('date_fin')) {
            $query->whereDate('date_ecriture', '<=', $this->request->date_fin);
        }

        // Filtre agence (même logique que le controller)
        $user = $this->request->user();
        $agenceId = null;
        if ($user && $user->role === 'chef_agence' && $user->agence_id) {
            $agenceId = (int) $user->agence_id;
        } elseif ($user && $user->role === 'gerante' && $this->request->filled('agence_id')) {
            $agenceId = (int) $this->request->agence_id;
        }

        if ($agenceId !== null) {
            $venteIds = Vente::where('agence_id', $agenceId)->pluck('id');
            $recIds = Recouvrement::where('agence_id', $agenceId)->pluck('id');
            $mvtIds = MouvementCaisse::where('agence_id', $agenceId)->pluck('id');
            $query->where(function ($q) use ($venteIds, $recIds, $mvtIds) {
                $q->whereIn('vente_id', $venteIds)
                    ->orWhereIn('recouvrement_id', $recIds)
                    ->orWhereIn('mouvement_caisse_id', $mvtIds);
            });
        }

        return $query;
    }

    public function headings(): array
    {
        return ['Date', 'N° Écriture', 'Compte débit', 'Compte crédit', 'Libellé', 'Montant', 'Référence'];
    }

    public function map($row): array
    {
        return [
            $row->date_ecriture ? \Carbon\Carbon::parse($row->date_ecriture)->format('d/m/Y') : '',
            $row->numero_ecriture,
            $row->compte_debit,
            $row->compte_credit,
            $row->libelle,
            (float) $row->montant,
            $row->reference ?? '',
        ];
    }

    public function columnFormats(): array
    {
        return [
            'F' => '#,##0.00" FCFA"',
        ];
    }

    public function columnWidths(): array
    {
        return [
            'A' => 12,
            'B' => 22,
            'C' => 14,
            'D' => 14,
            'E' => 45,
            'F' => 18,
            'G' => 22,
        ];
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();
                $lastRow = $sheet->getHighestDataRow();
                $lastCol = 'G';

                // En-tête : fond bleu, blanc, gras, centré
                $sheet->getStyle('A1:' . $lastCol . '1')->applyFromArray([
                    'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF'], 'size' => 11],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '0066FF']],
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
                    'borders' => ['allBorders' => ['borderStyle' => 'thin', 'color' => ['rgb' => 'CCCCCC']]],
                ]);
                $sheet->getRowDimension(1)->setRowHeight(28);

                // Corps : bordures + alternance
                if ($lastRow > 1) {
                    $sheet->getStyle('A2:' . $lastCol . $lastRow)->applyFromArray([
                        'borders' => ['allBorders' => ['borderStyle' => 'thin', 'color' => ['rgb' => 'E2E8F0']]],
                    ]);
                    for ($i = 2; $i <= $lastRow; $i++) {
                        if ($i % 2 === 0) {
                            $sheet->getStyle('A' . $i . ':' . $lastCol . $i)->applyFromArray([
                                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F8FAFC']],
                            ]);
                        }
                    }
                }

                // Figer la ligne d'en-tête + activer les filtres
                $sheet->freezePane('A2');
                $sheet->setAutoFilter('A1:' . $lastCol . $lastRow);

                // Ligne de total
                if ($lastRow > 1) {
                    $totalRow = $lastRow + 1;
                    $sheet->setCellValue('E' . $totalRow, 'TOTAL');
                    $sheet->setCellValue('F' . $totalRow, '=SUM(F2:F' . $lastRow . ')');
                    $sheet->getStyle('E' . $totalRow . ':F' . $totalRow)->applyFromArray([
                        'font' => ['bold' => true, 'size' => 11],
                        'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'DBEAFE']],
                        'alignment' => ['horizontal' => Alignment::HORIZONTAL_RIGHT],
                        'borders' => ['allBorders' => ['borderStyle' => 'thin', 'color' => ['rgb' => '0066FF']]],
                    ]);
                    $sheet->getStyle('F' . $totalRow)->getNumberFormat()->setFormatCode('#,##0.00" FCFA"');
                }
            },
        ];
    }
}
