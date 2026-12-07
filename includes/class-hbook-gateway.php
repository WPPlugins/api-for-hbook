<?php
/**
 * Narrow interface over HBook pricing primitives.
 *
 * The QuoteCalculator orchestrates these primitives in the composition order
 * documented in docs/phase-0/05 §5.3; the WordPress-side implementation
 * delegates to HBook classes (HbPriceCalc, HbUtils, HbDataBaseActions,
 * HbResaCoupon), keeping HBook specifics out of the composition logic.
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

namespace HBookAiApi;

interface HBookGateway
{
    /**
     * HbPriceCalc::get_price() result:
     *   ['success' => bool, 'prices' => ['accom','accom_total','discount'], 'error' => ?string]
     *
     * @return array<string, mixed>
     */
    public function getAccomPrice(int $accomId, string $checkIn, string $checkOut, int $adults, int $children): array;

    /**
     * HbDataBaseActions::get_options_with_choices() rows.
     *
     * @return list<array<string, mixed>>
     */
    public function getOptionsWithChoices(int $accomId): array;

    /**
     * HbUtils::calculate_options_price() map keyed 'option_{id}' and
     * 'option_choice_{id}'. $options is the options-with-choices list.
     *
     * @param list<array<string, mixed>> $options
     * @return array<string, float>
     */
    public function calculateOptionsPrice(
        int $adults,
        int $children,
        int $nbNights,
        int $nbAccom,
        array $options
    ): array;

    /**
     * HbDataBaseActions::get_extras_fees_percentages(): percentages applied
     * as a multiplier over option prices.
     *
     * @return list<float>
     */
    public function getExtrasFeesPercentages(): array;

    /**
     * HbDataBaseActions::get_fees() rows for one accommodation.
     *
     * @return list<array<string, mixed>>
     */
    public function getFees(int $accomId): array;

    /**
     * HbUtils::calculate_fees_extras_values(): one fee's contribution.
     *
     * @param array<string, mixed> $resaInfo stay facts (check_in, adults, ...)
     * @param array<string, float> $prices composition state
     * @param array<string, mixed> $fee fee row
     * @return array<string, mixed> with at least 'price' => float
     */
    public function calculateFeesExtrasValues(array $resaInfo, array $prices, array $fee): array;

    /**
     * HbUtils::get_global_discount() on a given base:
     *   ['amount' => float, 'breakdown' => array]
     *
     * @return array<string, mixed>
     */
    public function getGlobalDiscount(int $accomId, string $checkIn, string $checkOut, float $price): array;

    /**
     * Resolve and validate a coupon code (HbResaCoupon::is_valid +
     * is_still_valid). Returns coupon info (id, code, amount, amount_type)
     * or null when the coupon does not apply.
     *
     * @return array<string, mixed>|null
     */
    public function resolveCoupon(string $code, int $accomId, string $checkIn, string $checkOut): ?array;

    /** HbUtils::deposit(). */
    public function deposit(string $checkIn, string $checkOut, float $total): float;

    /** HbUtils::round_price() (currency-aware). */
    public function roundPrice(float $price): float;

    /** True when the configured currency rounds to integers (or no_decimals). */
    public function usesIntegerRounding(): bool;

    /** hb_charge_per_day option. */
    public function chargePerDay(): bool;

    /**
     * Security bond configuration:
     *   ['amount' => float, 'in_deposit' => bool, 'online_payment' => bool]
     *
     * @return array<string, mixed>
     */
    public function getSecurityBond(): array;

    /** Configured currency code (hb_currency). */
    public function getCurrency(): string;
}
