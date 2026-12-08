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

class GrandLivreExport implements FromArray, WithHeadings, WithColumnFormatting, WithColumnWidths, WithEvents, ShouldAutoSize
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
        $query = Journal::where('type_compta', 'principale')->orderBy('compte_debit')->orderBy('date_ecriture');

        // Même filtre agence que le controller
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

        $journals = $query->get();
        $comptes = [];

        foreach ($journals as $j) {
            $debit = $j->compte_debit;
            $credit = $j->compte_credit;
            if (!isset($comptes[$debit])) $comptes[$debit] = ['compte' => $debit, 'libelle' => $j->libelle ?? '', 'debit' => 0, 'credit' => 0];
            if (!isset($comptes[$credit])) $comptes[$credit] = ['compte' => $credit, 'libelle' => $j->libelle ?? '', 'debit' => 0, 'credit' => 0];
            $comptes[$debit]['debit'] += (float) $j->montant;
            $comptes[$credit]['credit'] += (float) $j->montant;
        }

        $rows = [];
        foreach ($comptes as $c) {
            $rows[] = [
                $c['compte'],
                $c['libelle'],
                $c['debit'],
                $c['credit'],
                $c['debit'] - $c['credit'],
            ];
        }
        usort($rows, fn($a, $b) => strcmp($a[0], $b[0]));
        return $rows;
    }

    public function array(): array
    {
        return $this->rows;
    }

    public function headings(): array
    {
        return ['Compte', 'Libellé', 'Débit', 'Crédit', 'Solde'];
    }

    public function columnFormats(): array
    {
        return [
            'C' => '#,##0.00" FCFA"',
            'D' => '#,##0.00" FCFA"',
            'E' => '#,##0.00" FCFA"',
        ];
    }

    public function columnWidths(): array
    {
        return [
            'A' => 14,
            'B' => 45,
            'C' => 18,
            'D' => 18,
            'E' => 18,
        ];
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();
                $lastRow = $sheet->getHighestDataRow();

                $sheet->getStyle('A1:E1')->applyFromArray([
                    'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF'], 'size' => 11],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '0066FF']],
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
                    'borders' => ['allBorders' => ['borderStyle' => 'thin', 'color' => ['rgb' => 'CCCCCC']]],
                ]);
                $sheet->getRowDimension(1)->setRowHeight(28);

                if ($lastRow > 1) {
                    $sheet->getStyle('A2:E' . $lastRow)->applyFromArray([
                        'borders' => ['allBorders' => ['borderStyle' => 'thin', 'color' => ['rgb' => 'E2E8F0']]],
                    ]);
                    for ($i = 2; $i <= $lastRow; $i++) {
                        if ($i % 2 === 0) {
                            $sheet->getStyle('A' . $i . ':E' . $i)->applyFromArray([
                                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F8FAFC']],
                            ]);
                        }
                    }
                }

                $sheet->freezePane('A2');
                $sheet->setAutoFilter('A1:E' . $lastRow);

                if ($lastRow > 1) {
                    $totalRow = $lastRow + 1;
                    $sheet->setCellValue('B' . $totalRow, 'TOTAL');
                    $sheet->setCellValue('C' . $totalRow, '=SUM(C2:C' . $lastRow . ')');
                    $sheet->setCellValue('D' . $totalRow, '=SUM(D2:D' . $lastRow . ')');
                    $sheet->setCellValue('E' . $totalRow, '=SUM(E2:E' . $lastRow . ')');
                    $sheet->getStyle('B' . $totalRow . ':E' . $totalRow)->applyFromArray([
                        'font' => ['bold' => true, 'size' => 11],
                        'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'DBEAFE']],
                        'alignment' => ['horizontal' => Alignment::HORIZONTAL_RIGHT],
                        'borders' => ['allBorders' => ['borderStyle' => 'thin', 'color' => ['rgb' => '0066FF']]],
                    ]);
                    foreach (['C', 'D', 'E'] as $col) {
                        $sheet->getStyle($col . $totalRow)->getNumberFormat()->setFormatCode('#,##0.00" FCFA"');
                    }
                }
            },
        ];
    }
}
