<?php
/**
 * Translation of hb_create_resa() loopback responses into the stable REST
 * outcome model (brief v2 §7.3, docs/phase-0/02 §2.3).
 *
 * Pure PHP (WordPress-free). The handler answers with
 *   {"success": true, "resa_id", "resa_is_parent", "alphanum_id"},
 *   {"success": false, "error_msg", "db_last_error"?}
 * or dies with an empty body; the caller supplies a map from known handler
 * messages (rebuilt from HBook's own strings at runtime) to stable codes.
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

namespace HBookAiApi;

final class AdapterResponse
{
    public const OUTCOME_CREATED = 'created';
    public const OUTCOME_REJECTED = 'rejected';
    public const OUTCOME_INVALID = 'invalid';

    /** Stable code => HTTP status for handler-side rejections. */
    private const CODE_STATUSES = [
        'sold_out' => 409,
        'unpriceable' => 422,
        'adapter_error' => 502,
        'booking_failed' => 422,
    ];

    /**
     * @param array<string, string> $errorMap handler message => stable code
     * @return array<string, mixed> {
     *     outcome: 'created'|'rejected'|'invalid',
     *     resa_id?: int, reference?: string,
     *     code?: string, status?: int, message?: string
     * }
     */
    public static function translate(?string $body, array $errorMap): array
    {
        $body = is_string($body) ? trim($body) : '';
        if ($body === '') {
            return ['outcome' => self::OUTCOME_INVALID];
        }
        $decoded = json_decode($body, true);
        if (!is_array($decoded) || !array_key_exists('success', $decoded)) {
            return ['outcome' => self::OUTCOME_INVALID];
        }

        // Wire reality: the handler JSON-encodes through HbUtils::hb_esc()
        // (esc_html), so booleans arrive stringified — "1" on success, ""
        // on failure (docs/phase-0/03 §3.3).
        if (!empty($decoded['success'])) {
            $resaId = $decoded['resa_id'] ?? null;
            $reference = $decoded['alphanum_id'] ?? null;
            if (!is_numeric($resaId) || !is_string($reference) || $reference === '') {
                return ['outcome' => self::OUTCOME_INVALID];
            }
            return [
                'outcome' => self::OUTCOME_CREATED,
                'resa_id' => (int) $resaId,
                'reference' => $reference,
            ];
        }

        $message = (string) ($decoded['error_msg'] ?? '');
        if ($message === '') {
            // Failure without a message is not a handler response shape.
            return ['outcome' => self::OUTCOME_INVALID];
        }
        $code = $errorMap[$message] ?? 'booking_failed';
        return [
            'outcome' => self::OUTCOME_REJECTED,
            'code' => $code,
            'status' => self::CODE_STATUSES[$code] ?? 422,
            'message' => $message,
        ];
    }
}
