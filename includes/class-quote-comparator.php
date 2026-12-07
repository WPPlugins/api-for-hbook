<?php
/**
 * Quote drift guard: compares stored quote snapshots against recomputations
 * (brief v2 §8).
 *
 * Pure PHP (WordPress-free). Used twice per booking:
 *   - pre-create: recompute the quote and abort with 409 on drift so the
 *     guest can re-approve;
 *   - post-create: compare HBook's authoritative totals against the snapshot
 *     and park the reservation when they differ (docs/phase-0/08 §8.2).
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

namespace HBookAiApi;

final class QuoteComparator
{
    /** Absolute tolerance for money comparisons (half a cent). */
    private const EPSILON = 0.005;

    /** Flat quote fields that must match. */
    private const COMPARED_FIELDS = [
        'total',
        'deposit',
        'accommodation_subtotal',
        'options_subtotal',
        'fees_total',
        'amount_to_pay',
        'amount_to_pay_deposit',
    ];

    /**
     * Field names whose values differ between the two quotes.
     *
     * @param array<string, mixed> $snapshot stored quote
     * @param array<string, mixed> $current recomputed quote
     * @return list<string> dotted field names; empty when the quotes match
     */
    public static function diff(array $snapshot, array $current): array
    {
        $diff = [];
        foreach (self::COMPARED_FIELDS as $field) {
            if (!array_key_exists($field, $snapshot) || !array_key_exists($field, $current)) {
                $diff[] = $field;
                continue;
            }
            if (abs((float) $snapshot[$field] - (float) $current[$field]) > self::EPSILON) {
                $diff[] = $field;
            }
        }

        $snapshotDiscount = (float) (is_array($snapshot['discount'] ?? null)
            ? ($snapshot['discount']['amount'] ?? 0)
            : ($snapshot['discount'] ?? 0));
        $currentDiscount = (float) (is_array($current['discount'] ?? null)
            ? ($current['discount']['amount'] ?? 0)
            : ($current['discount'] ?? 0));
        if (abs($snapshotDiscount - $currentDiscount) > self::EPSILON) {
            $diff[] = 'discount.amount';
        }

        $snapshotCoupon = self::normalizeCoupon($snapshot['coupon'] ?? null);
        $currentCoupon = self::normalizeCoupon($current['coupon'] ?? null);
        if (abs($snapshotCoupon['value'] - $currentCoupon['value']) > self::EPSILON) {
            $diff[] = 'coupon.value';
        }
        if ($snapshotCoupon['applied'] !== $currentCoupon['applied']) {
            $diff[] = 'coupon.applied';
        }

        return $diff;
    }

    /**
     * @param array<string, mixed> $snapshot
     * @param array<string, mixed> $current
     */
    public static function matches(array $snapshot, array $current): bool
    {
        return self::diff($snapshot, $current) === [];
    }

    /**
     * Narrow comparison of the totals HBook persists (price/deposit) against
     * the quote snapshot — the post-create edge (brief v2 §8.4) where only
     * the authoritative row totals are available.
     *
     * @param array<string, mixed> $snapshot
     * @param array<string, mixed> $actual
     * @return list<string>
     */
    public static function diffTotals(array $snapshot, array $actual): array
    {
        $diff = [];
        foreach (['total', 'deposit'] as $field) {
            $expected = (float) ($snapshot[$field] ?? 0);
            $got = (float) ($actual[$field] ?? 0);
            if (abs($expected - $got) > self::EPSILON) {
                $diff[] = $field;
            }
        }
        return $diff;
    }

    /**
     * @param mixed $coupon
     * @return array{value: float, applied: bool}
     */
    private static function normalizeCoupon($coupon): array
    {
        if (!is_array($coupon)) {
            return ['value' => 0.0, 'applied' => false];
        }
        return [
            'value' => (float) ($coupon['value'] ?? 0),
            'applied' => (bool) ($coupon['applied'] ?? false),
        ];
    }
}
