<?php

namespace App\Http\Controllers\V1\Api;

use App\Http\Controllers\Controller;
use App\Models\AppSetting;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * Maintenance / announcement banner shown under the PWA header.
 *
 * One announcement at a time, kept as JSON in app_settings (key
 * "announcement"), so no migration. The admin writes it; the app reads the
 * public endpoint on open, on resume and every few minutes.
 *
 * Optional window: shown only between starts_at and ends_at (either may be
 * empty). Type "maintenance" can't be closed by the user; info / warning can,
 * until the message changes (the app remembers the version it closed).
 */
class AnnouncementController extends Controller
{
    public const KEY = 'announcement';
    public const TYPES = ['info', 'warning', 'maintenance'];

    private function stored(): array
    {
        $raw = AppSetting::get(self::KEY);
        $data = $raw ? json_decode($raw, true) : null;

        return array_merge([
            'enabled'    => false,
            'type'       => 'info',
            'message'    => '',
            'starts_at'  => null,
            'ends_at'    => null,
            'updated_at' => null,
        ], is_array($data) ? $data : []);
    }

    /** Admin: the saved announcement, for the form. */
    public function show()
    {
        $a = $this->stored();
        $a['is_live'] = $this->isLive($a);

        return response()->json(['success' => true, 'data' => $a]);
    }

    /** Admin: save. Body: enabled, type, message, starts_at?, ends_at? */
    public function update(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'enabled'   => 'required|boolean',
            'type'      => 'required|in:' . implode(',', self::TYPES),
            'message'   => 'nullable|string|max:500|required_if:enabled,1,true',
            'starts_at' => 'nullable|date',
            'ends_at'   => 'nullable|date',
        ], [
            'message.required_if' => 'Enter the message to show.',
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => $validator->errors()->first(), 'status' => 400], 400);
        }

        $starts = $request->filled('starts_at') ? Carbon::parse($request->input('starts_at')) : null;
        $ends   = $request->filled('ends_at') ? Carbon::parse($request->input('ends_at')) : null;
        if ($starts && $ends && $ends->lte($starts)) {
            return response()->json(['message' => '"Show until" must be after "Show from".', 'status' => 400], 400);
        }

        try {
            $data = [
                'enabled'    => $request->boolean('enabled'),
                'type'       => $request->input('type'),
                'message'    => trim((string) $request->input('message', '')),
                'starts_at'  => $starts?->format('Y-m-d H:i:s'),
                'ends_at'    => $ends?->format('Y-m-d H:i:s'),
                'updated_at' => now()->format('Y-m-d H:i:s'),
            ];
            AppSetting::set(self::KEY, json_encode($data));

            $data['is_live'] = $this->isLive($data);

            return response()->json([
                'message' => $data['enabled'] ? 'Announcement saved' : 'Announcement turned off',
                'status'  => 200,
                'data'    => $data,
            ]);
        } catch (\Throwable $e) {
            Log::error('Announcement update failed', ['error' => $e->getMessage()]);
            return response()->json(['message' => 'Something went wrong', 'status' => 500], 500);
        }
    }

    /** Public (PWA): what to show right now, or active=false. */
    public function current()
    {
        try {
            $a = $this->stored();
            $payload = !$this->isLive($a) ? ['active' => false] : [
                'active'      => true,
                'type'        => $a['type'],
                'message'     => $a['message'],
                'ends_at'     => $a['ends_at'],
                'dismissible' => $a['type'] !== 'maintenance',
                'version'     => substr(sha1($a['type'] . '|' . $a['message'] . '|' . $a['updated_at']), 0, 12),
            ];

            return response()->json(['success' => true, 'data' => $payload])
                ->header('Cache-Control', 'no-store');
        } catch (\Throwable $e) {
            Log::error('Announcement current failed', ['error' => $e->getMessage()]);
            return response()->json(['success' => true, 'data' => ['active' => false]]);
        }
    }

    private function isLive(array $a): bool
    {
        if (empty($a['enabled']) || trim((string) $a['message']) === '') {
            return false;
        }
        $now = now();
        if (!empty($a['starts_at']) && $now->lt(Carbon::parse($a['starts_at']))) {
            return false;
        }
        if (!empty($a['ends_at']) && $now->gte(Carbon::parse($a['ends_at']))) {
            return false;
        }
        return true;
    }
}
