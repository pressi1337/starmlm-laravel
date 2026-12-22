<?php

namespace App\Exports;

use App\Exports\Concerns\PreservesNumericIdentifiers;
use App\Models\ProductPrice;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/** Excel export for the admin Payments page — same filters as the screen. */
class PromoterPaymentExport extends DefaultValueBinder implements FromCollection, WithHeadings, WithMapping, ShouldAutoSize, WithStyles, WithCustomValueBinder
{
    use PreservesNumericIdentifiers;

    private const STATUS = [
        'pending'       => 'Processing',
        'not_completed' => 'Not completed',
        'success'       => 'Paid',
        'failed'        => 'Failed',
        'cancelled'     => 'Cancelled',
        'refunded'      => 'Refunded',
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
            'Order ID', 'Date', 'Username', 'Full Name', 'Customer ID', 'Mobile',
            'Level', 'Amount', 'Status', 'Method', 'Mode', 'Transaction / Reference',
            'Paid At', 'Note', 'Refunded At', 'Refund Mode', 'Refund Reference', 'Request ID',
        ];
    }

    private function date($value): string
    {
        return empty($value) ? '-' : date('d-m-Y h:i A', strtotime((string) $value));
    }

    public function map($row): array
    {
        $offline = $row->settled_via === 'offline';
        return [
            $row->order_id,
            $this->date($row->created_at),
            $row->user->username ?? '',
            trim(($row->user->first_name ?? '') . ' ' . ($row->user->last_name ?? '')),
            $row->user->customer_id ?? '',
            $row->user->mobile ?? '',
            ProductPrice::levelLabel($row->level),
            (float) $row->amount,
            self::STATUS[$row->display_status] ?? $row->display_status,
            $offline ? 'Offline' : 'Online',
            $row->payment_mode ?: '-',
            $row->transaction_id ?: '-',
            $this->date($row->paid_at),
            $row->offline_note ?: ($row->error_desc ?: '-'),
            $this->date($row->refunded_at),
            $row->refund_mode === 'GATEWAY' ? 'Gateway' : ($row->refund_mode ?: '-'),
            $row->refund_reference ?: '-',
            $row->user_promoter_id,
        ];
    }

    public function styles(Worksheet $sheet)
    {
        return [
            1 => [
                'font' => ['bold' => true],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'D9EAD3']],
            ],
            'A' => ['numberFormat' => ['formatCode' => '@']],
            'E' => ['numberFormat' => ['formatCode' => '@']],
            'F' => ['numberFormat' => ['formatCode' => '@']],
            'L' => ['numberFormat' => ['formatCode' => '@']],
        ];
    }
}
