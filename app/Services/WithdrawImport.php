<?php

namespace App\Services;

use App\Models\WithdrawRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * Reads an edited withdraw export back in and works out, row by row, what it
 * would do — without doing any of it.
 *
 * The admin downloads the withdraw Excel, sets Status on each row (and a
 * Reason where they are rejecting), and uploads it again. This class turns
 * that file into a verdict per row so the screen can show exactly what will
 * happen before anything is committed. Applying the result is the
 * controller's job; nothing here writes.
 *
 * The same analysis runs again at confirm time, so a request whose status
 * changed between the two steps is caught rather than silently overwritten.
 */
class WithdrawImport
{
    /** Statuses an admin may set from the sheet. Pending is deliberately not
     *  offered — moving a request back to Pending is not a real operation. */
    public const SETTABLE_STATUSES = [
        'processing' => WithdrawRequest::STATUS_PROCESSING,
        'complete'   => WithdrawRequest::STATUS_COMPLETED,
        'completed'  => WithdrawRequest::STATUS_COMPLETED,
        'reject'     => WithdrawRequest::STATUS_REJECTED,
        'rejected'   => WithdrawRequest::STATUS_REJECTED,
    ];

    /** How every status reads back to a human. */
    public const STATUS_LABELS = [
        WithdrawRequest::STATUS_PENDING    => 'Pending',
        WithdrawRequest::STATUS_PROCESSING => 'Processing',
        WithdrawRequest::STATUS_COMPLETED  => 'Completed',
        WithdrawRequest::STATUS_REJECTED   => 'Rejected',
    ];

    /**
     * Statuses that are the end of the road. Re-applying one would run the
     * rejection refund a second time, so these are refused, not repeated.
     */
    public const FINAL_STATUSES = [
        WithdrawRequest::STATUS_COMPLETED,
        WithdrawRequest::STATUS_REJECTED,
    ];

    public const COL_REQUEST_ID = 'request id';
    /** The column the admin fills in, via the dropdown in the export. */
    public const COL_NEW_STATUS = 'new status';
    /** The current status, shown for reference. Only read as a fallback for a
     *  hand-made sheet that has no "New Status" column. */
    public const COL_STATUS = 'status';
    public const COL_REASON = 'reason';

    /** A row that will be applied. */
    public const ACTION_UPDATE = 'update';
    /** Valid, but nothing to do — left blank, or already at that status. */
    public const ACTION_UNCHANGED = 'unchanged';
    /** Something is wrong with the row; it blocks the whole upload. */
    public const ACTION_ERROR = 'error';

    /**
     * Turn an uploaded file into a per-row verdict.
     *
     * Throws only when the FILE itself is unusable (unreadable, or missing the
     * columns we need) — a problem with the upload rather than with its
     * contents. Everything else comes back as a row-level issue.
     *
     * @return array{rows: array, summary: array, can_confirm: bool}
     */
    public function analyse(UploadedFile $file): array
    {
        [$headerRowIndex, $columns, $sheet] = $this->locateColumns($file);

        $rows = [];
        $seenIds = [];
        $highestRow = $sheet->getHighestDataRow();

        for ($r = $headerRowIndex + 1; $r <= $highestRow; $r++) {
            $rawId = $this->cell($sheet, $columns[self::COL_REQUEST_ID], $r);
            // "New Status" is the column the admin fills in. "Status" is only
            // read when that column is absent, for a hand-made sheet.
            $statusColumn = $columns[self::COL_NEW_STATUS] ?? $columns[self::COL_STATUS] ?? null;
            $rawStatus = $this->cell($sheet, $statusColumn, $r);
            $rawReason = $this->cell($sheet, $columns[self::COL_REASON] ?? null, $r);

            // A completely blank line is padding, not a row the admin meant.
            if ($rawId === '' && $rawStatus === '' && $rawReason === '') {
                continue;
            }

            // The export ships every request with New Status empty, so most
            // rows in a real upload are ones the admin chose not to action.
            // Those are reported as untouched rather than as mistakes.
            if ($rawId !== '' && $rawStatus === '') {
                $rows[] = $this->untouchedRow($r, $rawId, $rawReason, $seenIds);
                continue;
            }

            $rows[] = $this->analyseRow($r, $rawId, $rawStatus, $rawReason, $seenIds);
        }

        return $this->withSummary($rows);
    }

    /**
     * A row the admin left blank: nothing to do, and nothing to complain
     * about. Still looked up so the review table can show who it was.
     */
    private function untouchedRow(int $rowNumber, string $rawId, string $rawReason, array &$seenIds): array
    {
        $id = ctype_digit($rawId) ? (int) $rawId : null;
        $withdraw = $id ? WithdrawRequest::with('user')->where('id', $id)->where('is_deleted', 0)->first() : null;

        if ($id !== null && !isset($seenIds[$id])) {
            $seenIds[$id] = $rowNumber;
        }

        return [
            'row_number' => $rowNumber,
            'request_id' => $id ?? $rawId,
            'username' => $withdraw->user->username ?? null,
            'amount' => $withdraw ? (float) $withdraw->amount : null,
            'wallet_type' => $withdraw ? WithdrawRequest::walletTypeLabel($withdraw->wallet_type) : null,
            'current_status' => $withdraw ? (self::STATUS_LABELS[(int) $withdraw->status] ?? 'Unknown') : null,
            'new_status' => '',
            'reason' => trim($rawReason),
            'issues' => [],
            'action' => self::ACTION_UNCHANGED,
        ];
    }

    private function analyseRow(int $rowNumber, string $rawId, string $rawStatus, string $rawReason, array &$seenIds): array
    {
        $row = [
            'row_number' => $rowNumber,
            'request_id' => $rawId,
            'username' => null,
            'amount' => null,
            'wallet_type' => null,
            'current_status' => null,
            'new_status' => trim($rawStatus),
            'reason' => trim($rawReason),
            'issues' => [],
            'action' => self::ACTION_ERROR,
        ];

        if ($rawId === '' || !ctype_digit(ltrim($rawId, '0')) && !ctype_digit($rawId)) {
            $row['issues'][] = 'Request ID is missing or not a number';
            return $row;
        }

        $id = (int) $rawId;
        $row['request_id'] = $id;

        // Same request twice in one file: whichever won would be arbitrary.
        if (isset($seenIds[$id])) {
            $row['issues'][] = 'Request ID ' . $id . ' also appears on row ' . $seenIds[$id];
            return $row;
        }
        $seenIds[$id] = $rowNumber;

        $withdraw = WithdrawRequest::with('user')->where('id', $id)->where('is_deleted', 0)->first();
        if (!$withdraw) {
            $row['issues'][] = 'No withdraw request with this ID';
            return $row;
        }

        $row['username'] = $withdraw->user->username ?? null;
        $row['amount'] = (float) $withdraw->amount;
        $row['wallet_type'] = WithdrawRequest::walletTypeLabel($withdraw->wallet_type);
        $currentStatus = (int) $withdraw->status;
        $row['current_status'] = self::STATUS_LABELS[$currentStatus] ?? 'Unknown';

        $statusKey = strtolower(trim($rawStatus));
        if ($statusKey === '') {
            $row['issues'][] = 'Status is empty — set Processing, Completed or Rejected';
            return $row;
        }
        if (!array_key_exists($statusKey, self::SETTABLE_STATUSES)) {
            $row['issues'][] = 'Status "' . trim($rawStatus) . '" is not one of Processing, Completed or Rejected';
            return $row;
        }
        $newStatus = self::SETTABLE_STATUSES[$statusKey];
        $row['new_status'] = self::STATUS_LABELS[$newStatus];

        // Already finished: re-applying would refund a rejection twice.
        if (in_array($currentStatus, self::FINAL_STATUSES, true)) {
            $row['issues'][] = 'Already ' . self::STATUS_LABELS[$currentStatus]
                . ' — this record can no longer be updated';
            return $row;
        }

        if ($newStatus === WithdrawRequest::STATUS_REJECTED && $row['reason'] === '') {
            $row['issues'][] = 'Reason is required when the status is Rejected';
            return $row;
        }

        $row['action'] = $currentStatus === $newStatus
            ? self::ACTION_UNCHANGED
            : self::ACTION_UPDATE;

        return $row;
    }

    /** Roll the per-row verdicts up into counts the screen can show. */
    private function withSummary(array $rows): array
    {
        $errors = 0;
        $ready = 0;
        $unchanged = 0;
        foreach ($rows as $row) {
            if ($row['action'] === self::ACTION_ERROR) {
                $errors++;
            } elseif ($row['action'] === self::ACTION_UNCHANGED) {
                $unchanged++;
            } else {
                $ready++;
            }
        }

        return [
            'rows' => $rows,
            'summary' => [
                'total' => count($rows),
                'ready' => $ready,
                'unchanged' => $unchanged,
                'errors' => $errors,
            ],
            // Nothing is applied while a single row is wrong: a half-applied
            // batch of money movements is far worse than making them re-upload.
            'can_confirm' => $errors === 0 && $ready > 0,
        ];
    }

    /**
     * Find the heading row and the columns we care about.
     *
     * Columns are matched by NAME, not position, so hiding or reordering
     * columns in Excel — or exporting a different set later — does not
     * silently read the wrong field.
     *
     * @return array{0:int, 1:array, 2:\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet}
     */
    private function locateColumns(UploadedFile $file): array
    {
        try {
            $sheet = IOFactory::load($file->getRealPath())->getActiveSheet();
        } catch (\Throwable $e) {
            // The admin only sees the generic message; keep the real cause for whoever debugs it.
            Log::warning('Withdraw import: spreadsheet load failed', [
                'file' => $file->getClientOriginalName(),
                'path' => $file->getRealPath(),
                'error' => get_class($e) . ': ' . $e->getMessage(),
            ]);
            throw new \RuntimeException('That file could not be read. Upload the .xlsx exported from this page.');
        }

        $highestRow = min($sheet->getHighestDataRow(), 20); // heading is near the top
        $highestColumn = $sheet->getHighestDataColumn();

        for ($r = 1; $r <= $highestRow; $r++) {
            $found = [];
            foreach ($sheet->getRowIterator($r, $r) as $row) {
                $cells = $row->getCellIterator('A', $highestColumn);
                $cells->setIterateOnlyExistingCells(false);
                foreach ($cells as $cell) {
                    $heading = strtolower(trim((string) $cell->getValue()));
                    if ($heading !== '') {
                        $found[$heading] = $cell->getColumn();
                    }
                }
            }

            $hasStatusColumn = isset($found[self::COL_NEW_STATUS]) || isset($found[self::COL_STATUS]);
            if (isset($found[self::COL_REQUEST_ID]) && $hasStatusColumn) {
                return [$r, $found, $sheet];
            }
        }

        throw new \RuntimeException(
            'Could not find the "Request ID" and "New Status" columns. Upload the .xlsx exported from this page, with the headings left as they are.'
        );
    }

    private function cell($sheet, ?string $column, int $row): string
    {
        if ($column === null) {
            return '';
        }

        return trim((string) $sheet->getCell($column . $row)->getValue());
    }
}
