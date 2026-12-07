<?php
/**
 * Request validation with a stable machine-readable error-code model.
 *
 * Pure PHP (WordPress-free) so it is unit-testable on the host. The REST
 * layer maps these codes onto HTTP responses per brief v2 §6.
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

namespace HBookAiApi;

final class RequestValidator
{
    // Stable error codes (brief v2 §6). Never renamed; only added to.
    public const INVALID_DATE_FORMAT = 'invalid_date_format';
    public const INVALID_DATE_ORDER = 'invalid_date_order';
    public const PAST_DATE = 'past_date';
    public const INVALID_GUEST_COUNT = 'invalid_guest_count';
    public const INVALID_ID = 'invalid_id';
    public const MALFORMED_OPTION = 'malformed_option';
    public const INVALID_OPTION_QUANTITY = 'invalid_option_quantity';
    public const INVALID_COUPON_CODE = 'invalid_coupon_code';
    public const INVALID_QUOTE_ID = 'invalid_quote_id';
    public const INVALID_IDEMPOTENCY_KEY = 'invalid_idempotency_key';
    public const UNKNOWN_PARAMETER = 'unknown_parameter';
    public const INVALID_LANGUAGE = 'invalid_language';
    public const UNSUPPORTED_LANGUAGE = 'unsupported_language';

    private const DATE_PATTERN = '/^\d{4}-\d{2}-\d{2}$/';
    private const MAX_GUESTS = 100;
    private const MAX_COUPON_LENGTH = 64;

    private string $today;

    public function __construct(string $today)
    {
        $this->today = $today;
    }

    /**
     * Validate the stay-search core: dates and occupancy.
     *
     * @param array{check_in?: mixed, check_out?: mixed} $input
     * @param mixed $adults
     * @param mixed $children
     * @return list<string> error codes; empty when valid
     */
    public function validateStay(array $input, $adults, $children): array
    {
        $errors = [];
        $checkIn = isset($input['check_in']) && is_string($input['check_in']) ? $input['check_in'] : '';
        $checkOut = isset($input['check_out']) && is_string($input['check_out']) ? $input['check_out'] : '';

        $datesValid = true;
        foreach ([$checkIn, $checkOut] as $date) {
            if (!preg_match(self::DATE_PATTERN, $date) || !$this->isRealDate($date)) {
                $errors[] = self::INVALID_DATE_FORMAT;
                $datesValid = false;
            }
        }

        if ($datesValid) {
            if ($checkOut <= $checkIn) {
                $errors[] = self::INVALID_DATE_ORDER;
            } elseif ($checkIn < $this->today) {
                $errors[] = self::PAST_DATE;
            }
        }

        if (!$this->isGuestCountValid($adults) || !$this->isGuestCountValid($children)) {
            $errors[] = self::INVALID_GUEST_COUNT;
        } elseif ($adults + $children > self::MAX_GUESTS) {
            $errors[] = self::INVALID_GUEST_COUNT;
        } elseif ((int) $adults < 1) {
            // At least one adult is required for a bookable stay.
            $errors[] = self::INVALID_GUEST_COUNT;
        }

        return $errors;
    }

    /**
     * @param mixed $id
     * @return list<string>
     */
    public function validateAccommodationId($id): array
    {
        if (!is_int($id) || $id < 1) {
            return [self::INVALID_ID];
        }
        return [];
    }

    /**
     * Validate the options list. Each option is one of:
     *   {option_id, quantity}          quantity-type options
     *   {option_id, choice_id}         single/multiple-choice options
     *
     * Exactly one of quantity/choice_id per entry; each option at most once
     * (HBook prices each option once — duplicates would double-charge).
     *
     * @param list<array<string, mixed>> $options
     * @return list<string>
     */
    public function validateOptions(array $options): array
    {
        $errors = [];
        $seen = [];
        foreach ($options as $option) {
            if (!is_array($option) || !isset($option['option_id']) || !is_int($option['option_id'])) {
                $errors[] = self::MALFORMED_OPTION;
                continue;
            }
            if ($option['option_id'] < 1) {
                $errors[] = self::MALFORMED_OPTION;
                continue;
            }
            if (isset($seen[$option['option_id']])) {
                $errors[] = self::MALFORMED_OPTION;
                continue;
            }
            $seen[$option['option_id']] = true;
            $hasQuantity = isset($option['quantity']);
            $hasChoice = isset($option['choice_id']);
            if ($hasQuantity === $hasChoice) {
                // Exactly one of quantity/choice_id must be present.
                $errors[] = self::MALFORMED_OPTION;
                continue;
            }
            if ($hasChoice && (!is_int($option['choice_id']) || $option['choice_id'] < 1)) {
                $errors[] = self::MALFORMED_OPTION;
                continue;
            }
            if ($hasQuantity && (!is_int($option['quantity']) || $option['quantity'] < 0)) {
                $errors[] = self::INVALID_OPTION_QUANTITY;
            }
        }
        return $errors;
    }

    /**
     * @return list<string>
     */
    public function validateCouponCode(string $code): array
    {
        if ($code === '') {
            return [];
        }
        if (strlen($code) > self::MAX_COUPON_LENGTH || preg_match('/[^\x20-\x7E]/', $code)) {
            return [self::INVALID_COUPON_CODE];
        }
        // Coupon codes are plain tokens; reject markup-ish content outright.
        // (wp_strip_all_tags() trims, so compare against the trimmed form.)
        if (trim($code) !== wp_strip_all_tags($code)) {
            return [self::INVALID_COUPON_CODE];
        }
        return [];
    }

    /**
     * Quote ids are server-issued ('qt_' + 32 hex chars).
     *
     * @param mixed $quoteId
     * @return list<string>
     */
    public function validateQuoteId($quoteId): array
    {
        if (!is_string($quoteId) || !preg_match('/^qt_[0-9a-f]{32}$/', $quoteId)) {
            return [self::INVALID_QUOTE_ID];
        }
        return [];
    }

    /**
     * Client-chosen idempotency keys: printable ASCII, bounded length.
     *
     * @param mixed $key
     * @return list<string>
     */
    public function validateIdempotencyKey($key): array
    {
        if (!is_string($key) || $key === '' || strlen($key) > 128) {
            return [self::INVALID_IDEMPOTENCY_KEY];
        }
        if (preg_match('/[^\x20-\x7E]/', $key) || trim($key) !== wp_strip_all_tags($key)) {
            return [self::INVALID_IDEMPOTENCY_KEY];
        }
        return [];
    }

    /**
     * `lang` parameter shape: Polylang-style slug or locale code. Whether
     * the language is ACTIVE is resolved against the site's language list
     * (unsupported_language), here only the shape.
     *
     * @param mixed $lang
     * @return list<string>
     */
    public function validateLanguage($lang): array
    {
        if ($lang === null || $lang === '') {
            return [];
        }
        if (!is_string($lang) || !preg_match('/^[A-Za-z]{2,3}([-_][A-Za-z0-9]{2,8})*$/', $lang)) {
            return [self::INVALID_LANGUAGE];
        }
        return [];
    }

    /**
     * Reject unknown top-level request parameters outright: admin-only
     * inputs (manual discounts, arbitrary status) must fail validation
     * rather than be silently ignored (brief v2 §6, test matrix 9.3 #7).
     *
     * @param array<string, mixed> $params
     * @param list<string> $allowed
     * @return list<string>
     */
    public function validateKnownParams(array $params, array $allowed): array
    {
        foreach (array_keys($params) as $name) {
            if (!in_array((string) $name, $allowed, true)) {
                return [self::UNKNOWN_PARAMETER];
            }
        }
        return [];
    }

    /**
     * @param mixed $value
     */
    private function isGuestCountValid($value): bool
    {
        return is_int($value) && $value >= 0 && $value <= self::MAX_GUESTS;
    }

    private function isRealDate(string $date): bool
    {
        $parsed = date_create($date);
        return $parsed !== false && $parsed->format('Y-m-d') === $date;
    }
}
