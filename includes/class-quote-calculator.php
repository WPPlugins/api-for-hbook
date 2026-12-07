<?php
/**
 * Price composition ("quote") over HBook pricing primitives.
 *
 * Mirrors the composition order verified in hb_create_resa()
 * (front-end-ajax-actions.php, docs/phase-0/05 §5.3):
 *
 *   1. nights (+1 when charge_per_day)
 *   2. option prices × extras-fee multiplier
 *   3. base = options + accommodation subtotal
 *   4. minus coupon (percent-of-base or fixed, capped at base)
 *   5. minus global discount (computed on the same base)
 *   6. plus "final" fees (include_in_price == 0)
 *   7. floor at zero
 *   8. deposit on the unrounded total
 *   9. security bond on amount-to-pay only
 *  10. currency rounding
 *
 * HBook specifics stay behind HBookGateway; the differential harness
 * verifies parity with HBook's own totals.
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

namespace HBookAiApi;

use DateTimeImmutable;
use InvalidArgumentException;
use RuntimeException;

final class QuoteCalculator
{
    private HBookGateway $gateway;

    public function __construct(HBookGateway $gateway)
    {
        $this->gateway = $gateway;
    }

    /**
     * @param array{
     *     accommodation_id: int,
     *     check_in: string,
     *     check_out: string,
     *     adults: int,
     *     children: int,
     *     options?: list<array{option_id: int, quantity?: int, choice_id?: int}>,
     *     coupon_code?: string
     * } $request
     * @return array<string, mixed> structured quote
     */
    public function quote(array $request): array
    {
        $accomId = (int) $request['accommodation_id'];
        $checkIn = (string) $request['check_in'];
        $checkOut = (string) $request['check_out'];
        $adults = (int) $request['adults'];
        $children = (int) $request['children'];
        $optionsRequest = $request['options'] ?? [];
        $couponCode = (string) ($request['coupon_code'] ?? '');

        $nights = $this->nightsBetween($checkIn, $checkOut);
        $pricingNights = $nights + ($this->gateway->chargePerDay() ? 1 : 0);

        // Steps 1–2a: accommodation subtotal via HbPriceCalc.
        $priceResult = $this->gateway->getAccomPrice($accomId, $checkIn, $checkOut, $adults, $children);
        if (empty($priceResult['success'])) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Message is data in a JSON-encoded REST error response, never HTML.
            throw new RuntimeException((string) ($priceResult['error'] ?? 'price_calc_failed'));
        }
        $accomSubtotal = (float) $priceResult['prices']['accom_total'];

        // Step 2b: options with the extras-fee multiplier.
        $optionsMeta = $this->gateway->getOptionsWithChoices($accomId);
        $priceMap = $this->gateway->calculateOptionsPrice($adults, $children, $pricingNights, 1, $optionsMeta);
        $multiplier = 1.0 + array_sum($this->gateway->getExtrasFeesPercentages()) / 100;
        [$optionsSubtotal, $chosenOptions] = $this->composeOptions(
            $optionsRequest,
            $optionsMeta,
            $priceMap,
            $multiplier
        );

        // Step 3: shared base for coupon and global discount.
        $base = $optionsSubtotal + $accomSubtotal;

        // Step 4: coupon.
        $coupon = null;
        $couponValue = 0.0;
        if ($couponCode !== '') {
            $couponInfo = $this->gateway->resolveCoupon($couponCode, $accomId, $checkIn, $checkOut);
            if ($couponInfo !== null) {
                if (($couponInfo['amount_type'] ?? '') === 'percent') {
                    $couponValue = $this->gateway->roundPrice($base * (float) $couponInfo['amount'] / 100);
                } else {
                    // Fixed amount, never exceeding the base (carry-over across
                    // accommodations is a multi-booking concern, out of v1).
                    $couponValue = min((float) $couponInfo['amount'], $base);
                }
                $coupon = [
                    'code' => (string) ($couponInfo['code'] ?? $couponCode),
                    'value' => (float) $couponValue,
                    'applied' => true,
                ];
            } else {
                $coupon = ['code' => $couponCode, 'value' => 0.0, 'applied' => false];
            }
        }

        // Step 5: global discount on the pre-subtraction base (HBook order).
        $discount = $this->gateway->getGlobalDiscount($accomId, $checkIn, $checkOut, $base);
        $discountAmount = (float) ($discount['amount'] ?? 0.0);

        $priceAfterDiscounts = $base - $couponValue - $discountAmount;

        // Step 6: "final" fees only; added/included fees already sit in the
        // accommodation subtotal (see docs/phase-0/04 §4.3).
        $feesTotal = 0.0;
        $pricesState = [
            'accom' => (float) ($priceResult['prices']['accom'] ?? $accomSubtotal),
            'accom_total' => $accomSubtotal,
            'discount' => $priceResult['prices']['discount'] ?? [],
            'extras' => $optionsSubtotal,
            // Floored before the fee loop, mirroring hb_create_resa:408-410:
            // percentage fees read this key as their base.
            'total' => max(0.0, $priceAfterDiscounts),
        ];
        $resaInfo = [
            'check_in' => $checkIn,
            'check_out' => $checkOut,
            'adults' => $adults,
            'children' => $children,
            'accom_id' => $accomId,
        ];
        foreach ($this->gateway->getFees($accomId) as $fee) {
            if ((int) ($fee['include_in_price'] ?? -1) === 0) {
                $feeValue = $this->gateway->calculateFeesExtrasValues($resaInfo, $pricesState, $fee);
                $feesTotal += (float) $feeValue['price'];
            }
        }

        // Steps 7–8: floor the pre-fee base (HBook floors prices['total']
        // before the fee loop, front-end-ajax-actions.php:408-410), then
        // deposit on the floored total, then final-round price and deposit
        // with the currency rule (hb_create_resa:478-485: integer for
        // HUF/JPY/TWD or no_decimals — distinct from HbUtils::round_price).
        $totalUnrounded = max(0.0, $priceAfterDiscounts + $feesTotal);
        $total = $this->finalRound($totalUnrounded);
        $deposit = $this->finalRound(
            $this->gateway->deposit($checkIn, $checkOut, $totalUnrounded)
        );

        // Step 9: security bond affects amounts due, never the total.
        $bond = $this->gateway->getSecurityBond();
        $bondAmount = !empty($bond['online_payment']) ? (float) $bond['amount'] : 0.0;
        $bondDeposit = $bondAmount > 0 && !empty($bond['in_deposit']) ? (float) $bond['amount'] : 0.0;

        return [
            'nights' => $nights,
            'pricing_nights' => $pricingNights,
            'currency' => $this->gateway->getCurrency(),
            'rounding' => $this->gateway->usesIntegerRounding() ? 'integer' : 'decimals',
            'accommodation_subtotal' => (float) $accomSubtotal,
            'options' => $chosenOptions,
            'options_subtotal' => (float) $optionsSubtotal,
            'coupon' => $coupon,
            'discount' => [
                'amount' => (float) $discountAmount,
                'breakdown' => $discount['breakdown'] ?? [],
            ],
            'fees_total' => (float) $feesTotal,
            'total' => (float) $total,
            'deposit' => (float) $deposit,
            'amount_to_pay' => (float) ($total + $bondAmount),
            'amount_to_pay_deposit' => (float) ($deposit + $bondDeposit),
        ];
    }

    /**
     * Final price/deposit rounding per hb_create_resa:478-485 — integer for
     * HUF/JPY/TWD currencies or no_decimals precision. Intermediate amounts
     * keep using HbUtils::round_price semantics (gateway->roundPrice).
     */
    private function finalRound(float $value): float
    {
        return $this->gateway->usesIntegerRounding() ? round($value) : round($value, 2);
    }

    /**
     * @param list<array{option_id: int, quantity?: int, choice_id?: int}> $optionsRequest
     * @param list<array<string, mixed>> $optionsMeta
     * @param array<string, float> $priceMap
     * @return array{0: float, 1: list<array<string, mixed>>}
     */
    private function composeOptions(
        array $optionsRequest,
        array $optionsMeta,
        array $priceMap,
        float $multiplier
    ): array {
        $metaById = [];
        foreach ($optionsMeta as $option) {
            $metaById[(int) $option['id']] = $option;
        }

        $subtotal = 0.0;
        $chosen = [];
        $seen = [];
        foreach ($optionsRequest as $entry) {
            $optionId = (int) ($entry['option_id'] ?? 0);
            if (!isset($metaById[$optionId])) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Message is data in a JSON-encoded REST error response, never HTML.
                throw new InvalidArgumentException("unknown option: {$optionId}");
            }
            // HBook prices each option once (hb_create_resa iterates the DB
            // option list): reject duplicate entries rather than double-charge.
            if (isset($seen[$optionId])) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Message is data in a JSON-encoded REST error response, never HTML.
                throw new InvalidArgumentException("duplicate option: {$optionId}");
            }
            $seen[$optionId] = true;
            $meta = $metaById[$optionId];
            $applyToType = (string) ($meta['apply_to_type'] ?? '');
            $isQuantityType = ($applyToType === 'quantity' || $applyToType === 'quantity-per-day');

            if ($isQuantityType) {
                if (!array_key_exists('quantity', $entry)) {
                    throw new InvalidArgumentException(
                        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Message is data in a JSON-encoded REST error response, never HTML.
                        "option {$optionId} requires a quantity"
                    );
                }
                $quantity = (int) $entry['quantity'];
                if ($quantity < 0) {
                    // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Message is data in a JSON-encoded REST error response, never HTML.
                    throw new InvalidArgumentException("invalid quantity for option: {$optionId}");
                }
                if ($quantity === 0) {
                    continue;
                }
                $unitPrice = (float) ($priceMap['option_' . $optionId] ?? 0.0);
                $amount = $this->gateway->roundPrice($quantity * $unitPrice * $multiplier);
                $chosen[] = [
                    'option_id' => $optionId,
                    'quantity' => $quantity,
                    'amount' => (float) $amount,
                ];
            } elseif ((string) ($meta['choice_type'] ?? '') === 'multiple') {
                if (!array_key_exists('choice_id', $entry)) {
                    throw new InvalidArgumentException(
                        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Message is data in a JSON-encoded REST error response, never HTML.
                        "option {$optionId} requires a choice_id"
                    );
                }
                $choiceId = (int) $entry['choice_id'];
                if (!$this->choiceBelongsToOption($meta, $choiceId)) {
                    // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Message is data in a JSON-encoded REST error response, never HTML.
                    throw new InvalidArgumentException("unknown choice {$choiceId} for option: {$optionId}");
                }
                $unitPrice = (float) ($priceMap['option_choice_' . $choiceId] ?? 0.0);
                $amount = $this->gateway->roundPrice($unitPrice * $multiplier);
                $chosen[] = [
                    'option_id' => $optionId,
                    'choice_id' => $choiceId,
                    'amount' => (float) $amount,
                ];
            } else {
                // Presence-type options (choice_type 'single'): charged once,
                // expressed as quantity 1; a choice_id payload is a client
                // error, not a silent omission.
                if (!array_key_exists('quantity', $entry)) {
                    throw new InvalidArgumentException(
                        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Message is data in a JSON-encoded REST error response, never HTML.
                        "option {$optionId} requires a quantity"
                    );
                }
                $quantity = (int) $entry['quantity'];
                if ($quantity < 1) {
                    continue;
                }
                $unitPrice = (float) ($priceMap['option_' . $optionId] ?? 0.0);
                $amount = $this->gateway->roundPrice($unitPrice * $multiplier);
                $chosen[] = [
                    'option_id' => $optionId,
                    'quantity' => 1,
                    'amount' => (float) $amount,
                ];
            }
            $subtotal += (float) $chosen[array_key_last($chosen)]['amount'];
        }

        return [$subtotal, $chosen];
    }

    /**
     * @param array<string, mixed> $meta
     */
    private function choiceBelongsToOption(array $meta, int $choiceId): bool
    {
        foreach (($meta['choices'] ?? []) as $choice) {
            if ((int) ($choice['id'] ?? 0) === $choiceId) {
                return true;
            }
        }
        return false;
    }

    private function nightsBetween(string $checkIn, string $checkOut): int
    {
        $start = new DateTimeImmutable($checkIn);
        $end = new DateTimeImmutable($checkOut);
        return (int) $start->diff($end)->days;
    }
}
