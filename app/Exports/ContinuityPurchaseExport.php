<?php

namespace App\Exports;

use App\Exports\Concerns\PreservesNumericIdentifiers;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/** Excel export for the admin Continuity Purchases page — same filters as the screen. */
class ContinuityPurchaseExport extends DefaultValueBinder implements FromCollection, WithHeadings, WithMapping, ShouldAutoSize, WithStyles, WithCustomValueBinder
{
    use PreservesNumericIdentifiers;

    public function __construct(protected $rows)
    {
    }

    public function collection()
    {
        return $this->rows;
    }

    public function headings(): array
    {
        return [
            'Purchase Ref', 'Purchase Date', 'Partner Code', 'Partner', 'Member', 'Customer ID', 'Mobile',
            'Bill Amount', 'Status', 'Source', 'Order / External Ref', 'Commission %', 'Commission',
            'Commission Reversed', 'Decided By', 'Decided At', 'Rejection Reason', 'Submitted At',
        ];
    }

    public function map($row): array
    {
        return [
            $row['purchase_ref'],
            $row['purchase_date'] ? date('d-m-Y', strtotime($row['purchase_date'])) : '-',
            $row['partner']['partner_code'] ?? '',
            $row['partner']['company_name'] ?? '',
            $row['user']['name'] ?? '-',
            $row['user']['customer_id'] ?? '-',
            $row['user']['mobile'] ?? '-',
            (float) $row['amount'],
            ucfirst($row['status_label']),
            $row['source'] === 'starpoint' ? 'Starpoint' : 'App',
            $row['external_ref'] ?: '-',
            $row['commission_pct'] !== null ? (float) $row['commission_pct'] : '-',
            $row['commission_amount'] !== null ? (float) $row['commission_amount'] : '-',
            (float) $row['commission_reversed'],
            $row['decided_by'] ?: '-',
            $row['decided_at_formatted'],
            $row['rejection_reason'] ?: '-',
            $row['created_at_formatted'],
        ];
    }

    public function styles(Worksheet $sheet)
    {
        $sheet->getStyle('H')->getNumberFormat()->setFormatCode('#,##0.00');
        $sheet->getStyle('M:N')->getNumberFormat()->setFormatCode('#,##0.00');

        return [
            1 => [
                'font' => ['bold' => true],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'D9EAD3']],
            ],
            'G' => ['numberFormat' => ['formatCode' => '@']],
        ];
    }
}
