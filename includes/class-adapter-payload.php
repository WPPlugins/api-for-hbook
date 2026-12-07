<?php
/**
 * Loopback adapter payload builder: the $_POST contract of the guest path of
 * HbFrontEndAjaxActions::hb_create_resa() (Phase 2, brief v2 §7).
 *
 * Pure PHP (WordPress-free) so the field-map contract is unit-testable on the
 * host; tools/post-field-map.json + tools/check_field_map.py keep the
 * documented map in sync with the vendor source. Rules:
 *   - every guest-reachable key is sent on every request (possibly empty):
 *     several reads are unguarded (docs/phase-0/02 §2.3);
 *   - admin-only keys are never emitted and client input can never reach the
 *     admin branch (docs/phase-0/02 §2.2);
 *   - hb-details-is-admin is hardcoded 'no', hb-payment-flag 'no' (offline),
 *     hb-payment-type 'offline', booking_form_num 0 (docs/phase-0/06);
 *   - single-accommodation booking: option keys use the -multi-accom-1 suffix.
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

namespace HBookAiApi;

final class AdapterPayload
{
    /**
     * Build the form body for one guest booking.
     *
     * @param array{
     *     check_in: string,
     *     check_out: string,
     *     accommodation_id: int,
     *     adults: int,
     *     children: int,
     *     options?: list<array{option_id: int, quantity?: int, choice_id?: int}>
     * } $booking validated stay request
     * @param GuestDetails $guest validated guest details
     * @param string $couponId pre-validated coupon id ('' when none)
     * @param string $attemptNonce per-(client, key) nonce recorded by the
     *        capture listener; the handler ignores unknown keys
     * @return array<string, string|list<string>> $_POST-shaped body
     */
    public static function build(
        array $booking,
        GuestDetails $guest,
        string $couponId,
        string $attemptNonce = ''
    ): array {
        $post = [
            'hb-details-check-in' => (string) $booking['check_in'],
            'hb-details-check-out' => (string) $booking['check_out'],
            'hb-details-accom-ids' => (string) (int) $booking['accommodation_id'],
            'hb-details-adults' => (string) (int) $booking['adults'],
            'hb-details-children' => (string) (int) $booking['children'],
            'hb-details-is-admin' => 'no',
            'hb-details-booking-form-num' => '0',
            'hb-payment-flag' => 'no',
            'hb-payment-type' => 'offline',
            'hb-payment-gateway' => '',
            'hb-pre-validated-coupon-id' => $couponId,
        ];
        if ($attemptNonce !== '') {
            $post['hbook-ai-attempt-nonce'] = $attemptNonce;
        }

        foreach ((array) ($booking['options'] ?? []) as $entry) {
            $optionId = (int) $entry['option_id'];
            // Quantity-type and presence-type options post a quantity
            // (presence = quantity 1); zero omits the key (the option read is
            // isset-guarded). Choice options post the chosen choice id.
            if (isset($entry['choice_id'])) {
                $post['hb-option-' . $optionId . '-multi-accom-1'] = (string) (int) $entry['choice_id'];
                continue;
            }
            $quantity = (int) ($entry['quantity'] ?? 0);
            if ($quantity === 0) {
                continue;
            }
            $post['hb-option-' . $optionId . '-multi-accom-1'] = (string) $quantity;
        }

        return array_merge($post, $guest->postFields());
    }
}
