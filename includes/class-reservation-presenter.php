<?php
/**
 * Reservation presentation: HBook resa rows -> stable API response shape.
 *
 * Pure PHP (WordPress-free). Per brief v2 §9.2 the API returns the actual
 * HBook status verbatim plus a coarse derived state; "confirmed" is never
 * claimed because an insert succeeded.
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

namespace HBookAiApi;

final class ReservationPresenter
{
    /** HBook status => coarse derived state (brief v2 §9.2). */
    private const DERIVED_STATES = [
        'new' => 'request_received',
        'confirmed' => 'confirmed',
        'pending' => 'pending',
        'waiting_payment' => 'awaiting_payment',
        'cancelled' => 'cancelled',
        'multi_resa_pending' => 'request_received',
    ];

    /**
     * @param array<string, mixed> $row resa table row (JSON columns as stored)
     * @param array<string, mixed> $guest {email?, fields?} authorized guest data
     * @return array<string, mixed> stable reservation payload
     */
    public static function present(array $row, array $guest = []): array
    {
        $checkIn = (string) ($row['check_in'] ?? '');
        $checkOut = (string) ($row['check_out'] ?? '');
        $status = (string) ($row['status'] ?? '');
        $couponCode = (string) ($row['coupon'] ?? '');

        return [
            'id' => (int) ($row['id'] ?? 0),
            'reference' => (string) ($row['alphanum_id'] ?? ''),
            'status' => $status,
            'derived_state' => self::DERIVED_STATES[$status] ?? 'unknown',
            'check_in' => $checkIn,
            'check_out' => $checkOut,
            'nights' => self::nightsBetween($checkIn, $checkOut),
            'accommodation_id' => (int) ($row['accom_id'] ?? 0),
            'accom_num' => (int) ($row['accom_num'] ?? 0),
            'adults' => (int) ($row['adults'] ?? 0),
            'children' => (int) ($row['children'] ?? 0),
            'price' => (float) ($row['price'] ?? 0),
            'deposit' => (float) ($row['deposit'] ?? 0),
            'paid' => (float) ($row['paid'] ?? 0),
            'amount_to_pay' => (float) ($row['amount_to_pay'] ?? 0),
            'currency' => (string) ($row['currency'] ?? ''),
            'payment_type' => (string) ($row['payment_type'] ?? ''),
            // Booking language as HBook stored it (locale); its emails select
            // templates by this value (docs/phase-0/05 §5.1).
            'language' => (string) ($row['lang'] ?? ''),
            'coupon' => $couponCode === '' ? null : [
                'code' => $couponCode,
                'value' => (float) ($row['coupon_value'] ?? 0),
            ],
            'options' => self::decode((string) ($row['options'] ?? ''), []),
            'fees' => self::decode((string) ($row['fees'] ?? ''), []),
            'additional_info' => self::decode((string) ($row['additional_info'] ?? ''), []),
            'guest' => [
                'email' => (string) ($guest['email'] ?? ''),
                'fields' => is_array($guest['fields'] ?? null) ? $guest['fields'] : [],
            ],
            'received_on' => (string) ($row['received_on'] ?? ''),
        ];
    }

    /**
     * @param mixed $fallback
     * @return mixed
     */
    private static function decode(string $json, $fallback)
    {
        if ($json === '') {
            return $fallback;
        }
        $decoded = json_decode($json, true);
        return is_array($decoded) ? $decoded : $fallback;
    }

    private static function nightsBetween(string $checkIn, string $checkOut): int
    {
        if ($checkIn === '' || $checkOut === '') {
            return 0;
        }
        $start = date_create($checkIn);
        $end = date_create($checkOut);
        if ($start === false || $end === false) {
            return 0;
        }
        return (int) $start->diff($end)->days;
    }
}
