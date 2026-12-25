<?php

namespace App\Services;

use App\Models\LinkEvent;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Idempotency for the signed link POSTs (contract §2), keyed by the
 * Idempotency-Key header, which must equal the body's event_id.
 *
 *   - first time: the link_events row is inserted, the handler runs and the
 *     response is stored, all in ONE transaction with the business change;
 *   - same key, same body: the stored response is replayed with HTTP 200;
 *   - same key, different body: 409 idempotency_conflict.
 *
 * Only final, successful decisions are stored: any 2xx, and the 409
 * `duplicate` answer. Everything else — a 422 insufficient_balance (the owner
 * will recharge and the hub retries), a 422 validation / not_found, any 5xx —
 * rolls the whole transaction back, link_events row included, so a retry is
 * evaluated afresh. None of those outcomes wrote anything anyway.
 *
 * Two concurrent calls with the same key: the second INSERT waits on the
 * unique index until the first commits, then fails with a duplicate key and
 * replays the stored response.
 */
class LinkIdempotency
{
    /** @param  callable(): JsonResponse  $handler */
    public function run(Request $request, callable $handler): SymfonyResponse
    {
        $eventId = (string) $request->header('Idempotency-Key', '');
        if (preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', $eventId) !== 1) {
            return response()->json([
                'success' => false,
                'code'    => 'validation',
                'message' => 'Idempotency-Key header must be the event_id (a UUID)',
            ], 422);
        }
        if ((string) $request->input('event_id', '') !== $eventId) {
            return response()->json([
                'success' => false,
                'code'    => 'validation',
                'message' => 'event_id must equal the Idempotency-Key header',
            ], 422);
        }

        $bodyHash = hash('sha256', $request->getContent());

        if ($replay = $this->replay($eventId, $bodyHash)) {
            return $replay;
        }

        try {
            return DB::transaction(function () use ($request, $handler, $eventId, $bodyHash) {
                LinkEvent::create([
                    'event_id'   => $eventId,
                    'key_id'     => (string) $request->attributes->get('link_key_id', ''),
                    'event_type' => substr((string) $request->input('event_type', ''), 0, 50) ?: null,
                    'method'     => $request->getMethod(),
                    'path'       => substr($request->getRequestUri(), 0, 255),
                    'body_hash'  => $bodyHash,
                ]);

                $response = $handler();

                if (!$this->isFinal($response)) {
                    throw new LinkRollback($response);
                }

                LinkEvent::where('event_id', $eventId)->update([
                    'response_status' => $response->getStatusCode(),
                    'response_body'   => $response->getContent(),
                ]);

                return $response;
            });
        } catch (LinkRollback $rollback) {
            return $rollback->response;
        } catch (QueryException $e) {
            if (str_starts_with((string) $e->getCode(), '23') && ($replay = $this->replay($eventId, $bodyHash))) {
                return $replay;
            }
            throw $e;
        }
    }

    private function replay(string $eventId, string $bodyHash): ?SymfonyResponse
    {
        $event = LinkEvent::where('event_id', $eventId)->first();
        if (!$event) {
            return null;
        }
        if (!hash_equals($event->body_hash, $bodyHash)) {
            return response()->json([
                'success' => false,
                'code'    => 'idempotency_conflict',
                'message' => 'This Idempotency-Key was already used with a different body',
            ], 409);
        }
        if ($event->response_body === null) {
            // Only reachable if a stored row lost its response (it is written
            // in the same transaction); ask the hub to retry.
            return response()->json([
                'success' => false,
                'code'    => 'in_progress',
                'message' => 'This event is still being processed; retry shortly',
            ], 409);
        }

        return new Response($event->response_body, 200, ['Content-Type' => 'application/json']);
    }

    /** 2xx, or the 409 `duplicate` decision; nothing else is replayed. */
    private function isFinal(SymfonyResponse $response): bool
    {
        $status = $response->getStatusCode();
        if ($status >= 200 && $status < 300) {
            return true;
        }
        $body = json_decode((string) $response->getContent(), true);

        return $status === 409 && is_array($body) && ($body['code'] ?? null) === 'duplicate';
    }
}
