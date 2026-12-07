<?php
/**
 * Clean-room bookability evaluator.
 *
 * Original re-implementation of the *semantics* documented in
 * docs/phase-0/04-rules-semantics.md, which is the normative spec derived
 * from the (read-only, proprietary) HBook 2.2.1 plugin. No HBook code is
 * copied; behavior is verified for parity by the differential harness.
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

namespace HBookAiApi;

use DateTimeImmutable;
use DateTimeInterface;

/**
 * Evaluates whether a stay is bookable for one accommodation.
 *
 * Dependencies are injected so the evaluator is pure PHP (unit-testable
 * without WordPress):
 *  - season resolver: fn(string $date): int|string|false
 *  - today: reference "now" for the relative date bounds
 */
final class BookabilityRules
{
    /** @var callable(string): (int|string|false) */
    private $seasonResolver;

    private DateTimeImmutable $today;

    /**
     * @param callable(string): (int|string|false) $seasonResolver
     */
    public function __construct(callable $seasonResolver, ?DateTimeInterface $today = null)
    {
        $this->seasonResolver = $seasonResolver;
        $this->today = $today instanceof DateTimeImmutable
            ? $today
            : new DateTimeImmutable($today ? $today->format('Y-m-d H:i:s') : 'now');
    }

    /**
     * @param array<string, string> $meta Accommodation date-bound post meta:
     *        min_date_fixed, max_date_fixed, min_date_days, max_date_months.
     * @param array<int, array<string, mixed>> $rules Rows as returned by the
     *        booking-rules query (type, check_in_days, check_out_days,
     *        minimum_stay, maximum_stay, conditional_type, seasons,
     *        all_seasons).
     */
    public function isBookable(array $meta, array $rules, string $checkIn, string $checkOut): bool
    {
        if (!$this->withinDateBounds($meta, $checkIn, $checkOut)) {
            return false;
        }

        $nights = $this->nightsBetween($checkIn, $checkOut);
        $checkInDay = $this->dayNumber($checkIn);
        $checkOutDay = $this->dayNumber($checkOut);
        $checkInSeason = ($this->seasonResolver)($checkIn);
        $checkOutSeason = ($this->seasonResolver)($checkOut);

        foreach ($rules as $rule) {
            if (!$this->ruleAllows(
                $rule,
                $nights,
                $checkInDay,
                $checkOutDay,
                $checkInSeason,
                $checkOutSeason
            )) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param array<string, string> $meta
     */
    private function withinDateBounds(array $meta, string $checkIn, string $checkOut): bool
    {
        // Fixed calendar bounds (empty meta disables the bound).
        if (!empty($meta['min_date_fixed']) && $checkIn < $this->normalizeDate($meta['min_date_fixed'])) {
            return false;
        }
        if (!empty($meta['max_date_fixed']) && $checkOut > $this->normalizeDate($meta['max_date_fixed'])) {
            return false;
        }
        // Bounds relative to "today".
        if (!empty($meta['min_date_days'])) {
            $earliest = $this->today->modify('+' . (int) $meta['min_date_days'] . ' day');
            if ($checkIn < $earliest->format('Y-m-d')) {
                return false;
            }
        }
        if (!empty($meta['max_date_months'])) {
            $latest = $this->today->modify('+' . (int) $meta['max_date_months'] . ' month');
            if ($checkOut > $latest->format('Y-m-d')) {
                return false;
            }
        }
        return true;
    }

    /**
     * One booking rule. Returns false when the rule rejects the stay.
     *
     * @param array<string, mixed> $rule
     * @param int|string|false $checkInSeason
     * @param int|string|false $checkOutSeason
     */
    private function ruleAllows(
        array $rule,
        int $nights,
        int $checkInDay,
        int $checkOutDay,
        $checkInSeason,
        $checkOutSeason
    ): bool {
        // Day lists and season lists are CSV strings; explode('') yields [''].
        $allowedIn = explode(',', (string) ($rule['check_in_days'] ?? ''));
        $allowedOut = explode(',', (string) ($rule['check_out_days'] ?? ''));
        $ruleSeasons = explode(',', (string) ($rule['seasons'] ?? ''));
        $type = (string) ($rule['type'] ?? '');
        $conditionalType = (string) ($rule['conditional_type'] ?? '');
        $inSeasonOk = ($rule['all_seasons'] ?? false) || in_array($checkInSeason, $ruleSeasons);
        $outSeasonOk = ($rule['all_seasons'] ?? false) || in_array($checkOutSeason, $ruleSeasons);

        // 1. Arrival-day rule.
        if ($type === 'check_in_days'
            && !in_array($checkInDay, $allowedIn)
            && $inSeasonOk
        ) {
            return false;
        }

        // 2. Departure-day rule.
        if ($type === 'check_out_days'
            && !in_array($checkOutDay, $allowedOut)
            && $outSeasonOk
        ) {
            return false;
        }

        // 3. Stay-length / conditional block. Pricing-only rule kinds are
        // inert here. The arrival-day membership premise is what makes this
        // block the enforcement vehicle for minimum_stay / maximum_stay rule
        // types (their day lists cover all days).
        $pricingOnly = in_array($conditionalType, ['discount', 'special_rate', 'coupon']);
        if ($pricingOnly
            || !in_array($checkInDay, $allowedIn)
            || !$inSeasonOk
        ) {
            return true;
        }

        $compulsoryConditional = $type === 'conditional'
            && in_array($conditionalType, ['compulsory', 'comp_and_rate']);
        if (!in_array($checkOutDay, $allowedOut) && $compulsoryConditional) {
            return false;
        }
        if ($nights < $rule['minimum_stay']) {
            return false;
        }
        if ($nights > $rule['maximum_stay']) {
            return false;
        }
        return true;
    }

    /**
     * Monday = 0 ... Sunday = 6 (HBook's day convention).
     */
    private function dayNumber(string $date): int
    {
        return (int) (new DateTimeImmutable($date))->format('N') - 1;
    }

    private function nightsBetween(string $checkIn, string $checkOut): int
    {
        $start = new DateTimeImmutable($checkIn);
        $end = new DateTimeImmutable($checkOut);
        return (int) $start->diff($end)->days;
    }

    /**
     * Y-m-d strings compare chronologically by lexicographic order; normalize
     * whatever the meta value holds to that shape.
     */
    private function normalizeDate(string $date): string
    {
        $parsed = date_create($date);
        return $parsed ? $parsed->format('Y-m-d') : $date;
    }
}
