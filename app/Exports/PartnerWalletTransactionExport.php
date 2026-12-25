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

/** Excel export for the admin Partner Transactions page — same filters as the screen. */
class PartnerWalletTransactionExport extends DefaultValueBinder implements FromCollection, WithHeadings, WithMapping, ShouldAutoSize, WithStyles, WithCustomValueBinder
{
    use PreservesNumericIdentifiers;

    private const TYPES = [
        'recharge'            => 'Recharge',
        'commission_debit'    => 'Commission deduction',
        'commission_reversal' => 'Commission reversal',
        'adjustment'          => 'Adjustment',
        'withdrawal'          => 'Withdrawal (paid back to partner)',
    ];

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
            'Txn ID', 'Date', 'Partner Code', 'Partner', 'Type', 'Credit', 'Debit', 'Balance After',
            'Purchase Ref', 'Purchase Status', 'Member', 'Customer ID', 'Reference', 'Return No.', 'Remarks', 'By',
        ];
    }

    public function map($row): array
    {
        $credit = $row['direction'] === 'credit';
        return [
            $row['id'],
            $row['created_at_formatted'],
            $row['partner']['partner_code'] ?? '',
            $row['partner']['company_name'] ?? '',
            self::TYPES[$row['type']] ?? $row['type'],
            $credit ? (float) $row['amount'] : '',
            $credit ? '' : (float) $row['amount'],
            (float) $row['balance_after'],
            $row['purchase']['purchase_ref'] ?? '-',
            $row['purchase']['status_label'] ?? '-',
            $row['user']['name'] ?? '-',
            $row['user']['customer_id'] ?? '-',
            $row['reference'] ?: '-',
            $row['external_ref'] ?: '-',
            $row['remarks'] ?: '-',
            $row['created_by_username'] ?? ($row['actor_type'] ?? '-'),
        ];
    }

    public function styles(Worksheet $sheet)
    {
        $sheet->getStyle('F:H')->getNumberFormat()->setFormatCode('#,##0.00');

        return [
            1 => [
                'font' => ['bold' => true],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'D9EAD3']],
            ],
        ];
    }
}
