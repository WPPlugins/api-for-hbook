<?php
/**
 * WordPress-side bridge to HBook 2.2.1.
 *
 * Implements HBookGateway against real HBook classes and adds the access
 * strategy from docs/phase-0/01: construct our own HbDataBaseActions /
 * HbUtils instances (never touch the private HBook::$hbdb), require the
 * lazily-loaded HBook files ourselves, and fail safely on version mismatch.
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

namespace HBookAiApi;

use RuntimeException;

final class HBookBridge implements HBookGateway
{
    public const TESTED_VERSION = '2.2.1';

    private ?object $hbdb = null;
    private ?object $utils = null;

    /**
     * Verify HBook is present at the tested version and all required entry
     * points exist. Throws RuntimeException otherwise (callers disable the
     * API on mismatch; brief v2 §14).
     */
    public function assertCompatible(): void
    {
        if (!class_exists('HbDataBaseActions') || !class_exists('HbUtils')) {
            throw new RuntimeException('HBook is not loaded');
        }
        if (!class_exists('HbPriceCalc')) {
            // Lazily-loaded HBook file (docs/phase-0/01): load it ourselves.
            $this->requireHBookFile('utils/price-calc.php');
        }
        if (!class_exists('HbResaCoupon')) {
            $this->requireHBookFile('utils/resa-coupon.php');
        }
        $this->assertVersion();
        $required = [
            ['HbDataBaseActions', 'get_available_accom_per_people_dates'],
            ['HbDataBaseActions', 'get_accom_per_occupancy_type_sensitive'],
            ['HbDataBaseActions', 'get_accom_booking_rules'],
            ['HbDataBaseActions', 'get_rate_booking_rules'],
            ['HbDataBaseActions', 'get_options_with_choices'],
            ['HbDataBaseActions', 'get_extras_fees_percentages'],
            ['HbDataBaseActions', 'get_fees'],
            ['HbDataBaseActions', 'get_season'],
            ['HbDataBaseActions', 'get_all_accom_ids'],
            ['HbDataBaseActions', 'get_coupon_ids_by_code'],
            ['HbDataBaseActions', 'get_coupon_info'],
            ['HbUtils', 'calculate_options_price'],
            ['HbUtils', 'calculate_fees_extras_values'],
            ['HbUtils', 'get_global_discount'],
            ['HbUtils', 'deposit'],
            ['HbUtils', 'round_price'],
            ['HbPriceCalc', 'get_price'],
            // Write-path entry points (Phase 2).
            ['HbDataBaseActions', 'get_single'],
            ['HbDataBaseActions', 'get_resa_by_alphanum'],
            ['HbDataBaseActions', 'update_resa_status'],
            ['HbDataBaseActions', 'get_customer_form_fields'],
            ['HbDataBaseActions', 'get_additional_booking_info_form_fields'],
        ];
        foreach ($required as [$class, $method]) {
            if (!method_exists($class, $method)) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Diagnostic surfaces only through the esc_html()'d admin notice or a generic REST internal error.
                throw new RuntimeException("HBook API drift: {$class}::{$method} missing");
            }
        }
    }

    /**
     * Exact version check (brief v2 §14): method-shape checks alone cannot
     * detect changed semantics in a newer HBook release.
     */
    private function assertVersion(): void
    {
        $file = \WP_PLUGIN_DIR . '/hbook/hbook.php';
        if (!is_file($file)) {
            throw new RuntimeException('HBook plugin file not found');
        }
        $header = (string) file_get_contents($file);
        if (!preg_match('/^\s*\*?\s*Version:\s*([0-9.]+)\s*$/m', $header, $match)) {
            throw new RuntimeException('HBook version could not be determined');
        }
        if ($match[1] !== self::TESTED_VERSION) {
            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Diagnostic surfaces only through the esc_html()'d admin notice or a generic REST internal error.
            throw new RuntimeException(
                "HBook version drift: expected " . self::TESTED_VERSION
                . ", found {$match[1]}"
            );
            // phpcs:enable
        }
    }

    /**
     * @return object HbDataBaseActions
     */
    public function db()
    {
        if ($this->hbdb === null) {
            $this->hbdb = new \HbDataBaseActions();
        }
        return $this->hbdb;
    }

    /**
     * @return object HbUtils
     */
    public function utils()
    {
        if ($this->utils === null) {
            $this->utils = new \HbUtils($this->db(), self::TESTED_VERSION);
        }
        return $this->utils;
    }

    /**
     * Fresh HbPriceCalc per call: its constructor snapshots all rates
     * (price-calc.php:15), so a cached instance would price against stale
     * data after any rate change. The website constructs it per request too.
     *
     * @return object HbPriceCalc
     */
    public function priceCalc()
    {
        return new \HbPriceCalc($this->db(), $this->utils(), $this->utils()->get_strings());
    }

    // ------------------------------------------------------------------
    // HBookGateway
    // ------------------------------------------------------------------

    public function getAccomPrice(int $accomId, string $checkIn, string $checkOut, int $adults, int $children): array
    {
        /** @var array{success: bool, prices?: array<string, mixed>, error?: string} $result */
        $result = $this->priceCalc()->get_price($accomId, $checkIn, $checkOut, $adults, $children);
        return $result;
    }

    public function getOptionsWithChoices(int $accomId): array
    {
        /** @var list<array<string, mixed>> $options */
        $options = $this->db()->get_options_with_choices($accomId);
        return $options;
    }

    public function calculateOptionsPrice(
        int $adults,
        int $children,
        int $nbNights,
        int $nbAccom,
        array $options
    ): array {
        /** @var array<string, float> $map */
        $map = $this->utils()->calculate_options_price($adults, $children, $nbNights, $nbAccom, $options, false);
        return $map;
    }

    public function getExtrasFeesPercentages(): array
    {
        /** @var list<float> $percentages */
        $percentages = $this->db()->get_extras_fees_percentages();
        return $percentages;
    }

    public function getFees(int $accomId): array
    {
        /** @var list<array<string, mixed>> $fees */
        $fees = $this->db()->get_fees($accomId);
        return $fees;
    }

    public function calculateFeesExtrasValues(array $resaInfo, array $prices, array $fee): array
    {
        /** @var array<string, mixed> $values */
        $values = $this->utils()->calculate_fees_extras_values($resaInfo, $prices, $fee);
        return $values;
    }

    public function getGlobalDiscount(int $accomId, string $checkIn, string $checkOut, float $price): array
    {
        /** @var array<string, mixed> $discount */
        $discount = $this->utils()->get_global_discount($accomId, $checkIn, $checkOut, $price);
        return ['amount' => (float) ($discount['discount_amount'] ?? 0), 'breakdown' => $discount['discount_breakdown'] ?? []];
    }

    public function resolveCoupon(string $code, int $accomId, string $checkIn, string $checkOut): ?array
    {
        $couponIds = $this->db()->get_coupon_ids_by_code($code);
        if (!$couponIds) {
            return null;
        }
        foreach ($couponIds as $couponId) {
            $couponInfo = $this->db()->get_coupon_info((int) $couponId);
            if (!$couponInfo) {
                continue;
            }
            $coupon = new \HbResaCoupon($this->db(), $this->utils(), $couponInfo);
            if ($coupon->is_valid([$accomId], $checkIn, $checkOut) && $coupon->is_still_valid()) {
                // get_coupon_info() omits the id column; add it so callers can
                // reference the coupon (e.g. pre-validated-id flows).
                $couponInfo['id'] = (int) $couponId;
                return $couponInfo;
            }
        }
        return null;
    }

    public function deposit(string $checkIn, string $checkOut, float $total): float
    {
        return (float) $this->utils()->deposit($checkIn, $checkOut, $total);
    }

    public function roundPrice(float $price): float
    {
        return (float) $this->utils()->round_price($price);
    }

    public function usesIntegerRounding(): bool
    {
        return \in_array((string) \get_option('hb_currency'), ['HUF', 'JPY', 'TWD'], true)
            || (string) \get_option('hb_price_precision') === 'no_decimals';
    }

    public function chargePerDay(): bool
    {
        return (string) \get_option('hb_charge_per_day') === 'yes';
    }

    public function getSecurityBond(): array
    {
        $onlinePayment = (string) \get_option('hb_security_bond_online_payment') === 'yes';
        return [
            'amount' => (float) \get_option('hb_security_bond_amount'),
            'in_deposit' => $onlinePayment && (string) \get_option('hb_deposit_bond') === 'yes',
            'online_payment' => $onlinePayment,
        ];
    }

    public function getCurrency(): string
    {
        return (string) \get_option('hb_currency');
    }

    // ------------------------------------------------------------------
    // Write-path accessors (Phase 2)
    // ------------------------------------------------------------------

    /**
     * Reservation row by id (post-create read-back, brief v2 §7.3).
     *
     * @return array<string, mixed>|null
     */
    public function getResa(int $resaId): ?array
    {
        $row = $this->db()->get_single('resa', $resaId);
        return is_array($row) ? $row : null;
    }

    /**
     * Reservation row by guest-facing reference (alphanum_id).
     *
     * @return array<string, mixed>|null
     */
    public function getResaByReference(string $reference): ?array
    {
        $row = $this->db()->get_resa_by_alphanum($reference);
        return is_array($row) ? $row : null;
    }

    /**
     * Customer row (id, email, info JSON) for authorized reservation reads.
     *
     * @return array<string, mixed>|null
     */
    public function getCustomer(int $customerId): ?array
    {
        $row = $this->db()->get_single('customers', $customerId);
        return is_array($row) ? $row : null;
    }

    /**
     * Customer id for an email (upsert key), 0 when unknown.
     */
    public function getCustomerId(string $email): int
    {
        return (int) $this->db()->get_customer_id($email);
    }

    /**
     * Safe status transition (quote-drift cleanup, docs/phase-0/08).
     */
    public function updateResaStatus(int $resaId, string $status): void
    {
        $this->db()->update_resa_status($resaId, $status);
    }

    /**
     * Configured customer form fields (validation + adapter mapping).
     *
     * @return list<array<string, mixed>>
     */
    public function getCustomerFormFields(): array
    {
        /** @var list<array<string, mixed>> $fields */
        $fields = $this->db()->get_customer_form_fields();
        return $fields;
    }

    /**
     * Configured additional-booking-info form fields.
     *
     * @return list<array<string, mixed>>
     */
    public function getBookingInfoFormFields(): array
    {
        /** @var list<array<string, mixed>> $fields */
        $fields = $this->db()->get_additional_booking_info_form_fields();
        return $fields;
    }

    /**
     * Handler error messages rebuilt from HBook's own strings, mapped to
     * stable codes (AdapterResponse consumes this).
     *
     * @return array<string, string>
     */
    public function bookingErrorMap(?string $locale = null): array
    {
        $locale = $locale !== null && $locale !== '' ? $locale : null;
        $map = [];
        // The handler's error strings pass through HbUtils::hb_esc()
        // (esc_html) before JSON encoding — map against the escaped form,
        // built in the SAME locale the loopback sub-request runs in.
        $noLonger = esc_html((string) $this->utils()->get_string('accom_no_longer_available', (string) ($locale ?? '')));
        if ($noLonger !== '') {
            $map[$noLonger] = 'sold_out';
        }
        // Guest-visible fixed messages from the handler (front-end-ajax-actions).
        // WP's translate() has no locale parameter, so switch locales to build
        // the map in the SAME locale the loopback sub-request runs in
        // (switch_to_locale reloads HBook's text domain for that locale).
        $switched = $locale !== null && \switch_to_locale($locale);
        try {
            // phpcs:disable WordPress.WP.I18n.TextDomainMismatch -- Deliberately HBook's 'hbook-admin' domain: these are HBook's own strings and must match what HBook's handler emits.
            $map[esc_html__('Error. Could not calculate price.', 'hbook-admin')] = 'unpriceable';
            $map[esc_html__('Error. Could not create customer.', 'hbook-admin')] = 'adapter_error';
            $map[esc_html__('Error. Could not create reservation.', 'hbook-admin')] = 'adapter_error';
            // phpcs:enable
        } finally {
            if ($switched) {
                \restore_current_locale();
            }
        }
        return $map;
    }

    // ------------------------------------------------------------------
    // Languages (Phase 2 follow-up: multilingual support)
    // ------------------------------------------------------------------

    /**
     * Active languages as {slug, locale, name, default} — Polylang and WPML
     * shaped identically; a single default entry without a multilingual
     * plugin. Slugs are the URL-style vocabulary of the `lang` parameter.
     *
     * @return list<array{slug: string, locale: string, name: string, default: bool}>
     */
    public function getLanguages(): array
    {
        if (function_exists('pll_languages_list')) {
            $slugs = (array) pll_languages_list(['fields' => 'slug']);
            $locales = (array) pll_languages_list(['fields' => 'locale']);
            $names = (array) pll_languages_list(['fields' => 'name']);
            $defaultLocale = (string) pll_default_language('locale');
            $languages = [];
            foreach ($slugs as $index => $slug) {
                $locale = (string) ($locales[$index] ?? '');
                $languages[] = [
                    'slug' => (string) $slug,
                    'locale' => $locale,
                    'name' => (string) ($names[$index] ?? ''),
                    'default' => $locale === $defaultLocale,
                ];
            }
            return $languages;
        }
        if (function_exists('icl_get_languages')) {
            $languages = [];
            foreach ((array) icl_get_languages('skip_missing=0') as $language) {
                $languages[] = [
                    'slug' => (string) ($language['language_code'] ?? ''),
                    'locale' => (string) ($language['default_locale'] ?? ''),
                    'name' => (string) ($language['native_name'] ?? ''),
                    'default' => !empty($language['default_locale']) && !empty($language['default_language']),
                ];
            }
            return $languages;
        }
        $locale = (string) get_locale();
        return [[
            'slug' => strtolower((string) substr($locale, 0, 2)),
            'locale' => $locale,
            'name' => $locale,
            'default' => true,
        ]];
    }

    /**
     * Resolve the `lang` parameter (slug or locale) to a locale, or null
     * when the language is not active.
     */
    public function resolveLocale(string $lang): ?string
    {
        return LanguageResolver::normalize($this->getLanguages(), $lang);
    }

    /**
     * Active language slugs (the `lang` vocabulary).
     *
     * @return list<string>
     */
    public function languageSlugs(): array
    {
        return array_values(array_map(
            static fn (array $language): string => (string) $language['slug'],
            $this->getLanguages()
        ));
    }

    /**
     * Slug for a locale; null/empty resolves to the default language.
     */
    public function languageSlug(?string $locale): string
    {
        $languages = $this->getLanguages();
        if ($locale === null || $locale === '') {
            foreach ($languages as $language) {
                if (!empty($language['default'])) {
                    return (string) $language['slug'];
                }
            }
            return (string) ($languages[0]['slug'] ?? '');
        }
        return LanguageResolver::slugFor($languages, $locale);
    }

    /**
     * URL-style slug of the language a post is written in.
     */
    public function languageOf(int $postId): string
    {
        $languages = $this->getLanguages();
        if (function_exists('pll_get_post_language')) {
            return (string) pll_get_post_language($postId, 'slug');
        }
        if (function_exists('wpml_get_language_information')) {
            $info = wpml_get_language_information(null, $postId);
            if (is_array($info)) {
                return (string) ($info['language_code'] ?? '');
            }
        }
        foreach ($languages as $language) {
            if (!empty($language['default'])) {
                return (string) $language['slug'];
            }
        }
        return (string) ($languages[0]['slug'] ?? '');
    }

    // ------------------------------------------------------------------
    // Read-path accessors used by the availability service
    // ------------------------------------------------------------------

    /**
     * Accommodation candidates for a stay (occupancy + inventory), before
     * bookability rules: HbDataBaseActions::get_available_accom_per_people_dates().
     *
     * @return list<int>
     */
    public function getAvailableAccomPerPeopleDates(int $adults, int $children, string $checkIn, string $checkOut): array
    {
        /** @var list<int> $ids */
        $ids = $this->db()->get_available_accom_per_people_dates($adults, $children, $checkIn, $checkOut);
        return array_map('intval', $ids);
    }

    /**
     * Booking-rule rows for one accommodation (get_accom_booking_rules).
     *
     * @return list<array<string, mixed>>
     */
    public function getBookingRules(int $accomId): array
    {
        /** @var list<array<string, mixed>> $rules */
        $rules = $this->db()->get_accom_booking_rules($accomId);
        return $rules;
    }

    /**
     * Accommodation date-bound post meta for the bookability evaluator.
     *
     * @return array<string, string>
     */
    public function getBookabilityMeta(int $accomId): array
    {
        return [
            'min_date_fixed' => (string) \get_post_meta($accomId, 'min_date_fixed', true),
            'max_date_fixed' => (string) \get_post_meta($accomId, 'max_date_fixed', true),
            'min_date_days' => (string) \get_post_meta($accomId, 'min_date_days', true),
            'max_date_months' => (string) \get_post_meta($accomId, 'max_date_months', true),
        ];
    }

    /**
     * Season id for one date (HbDataBaseActions::get_season).
     *
     * @return int|string|false
     */
    public function getSeason(string $date)
    {
        return $this->db()->get_season($date);
    }

    /**
     * Public metadata for one accommodation (GET /accommodations/{id}).
     *
     * Ids are language-stable: the response keeps the requested (canonical)
     * id in every language — pricing and booking key off it — while
     * `title`/`content` are resolved through HBook's own translation helper
     * for the requested locale. Untranslated text falls back to the given
     * post with `language_fallback: true`.
     *
     * @return array<string, mixed>|null
     */
    public function getAccommodation(int $accomId, ?string $locale = null): ?array
    {
        $post = \get_post($accomId);
        if (!$post || $post->post_type !== 'hb_accommodation' || $post->post_status !== 'publish') {
            return null;
        }
        $displayPost = $post;
        $fallback = false;
        if ($locale !== null && $locale !== '') {
            $translatedId = (int) $this->utils()->get_translated_post_id_by_locale($accomId, $locale);
            $translated = $translatedId > 0 ? \get_post($translatedId) : null;
            if ($translated && $translated->post_type === 'hb_accommodation' && $translated->post_status === 'publish') {
                $displayPost = $translated;
            } else {
                // No translation in the requested language (HBook's helper
                // returns 0 untranslated — see docs/phase-2 language notes).
                $fallback = true;
            }
        }
        return [
            'id' => $accomId,
            'title' => \get_the_title($displayPost),
            // Never run the_content here: its filter chain executes
            // shortcodes, oEmbeds and third-party filters — information-leak
            // and performance hazards inside a machine-facing response.
            'content' => \wp_kses_post($displayPost->post_content),
            'language' => $this->languageOf((int) $displayPost->ID),
            'language_fallback' => $fallback,
            'occupancy' => (int) \get_post_meta($accomId, 'accom_occupancy', true),
            'max_occupancy' => (int) \get_post_meta($accomId, 'accom_max_occupancy', true),
            'max_adults' => (int) \get_post_meta($accomId, 'accom_max_adults', true),
            'max_children' => (int) \get_post_meta($accomId, 'accom_max_children', true),
            'quantity' => (int) \get_post_meta($accomId, 'accom_quantity', true) ?: 1,
        ];
    }

    /**
     * Published accommodation ids (language-aware via HBook's own query).
     *
     * @return list<int>
     */
    public function getAllAccommodationIds(): array
    {
        /** @var list<int> $ids */
        $ids = $this->db()->get_all_accom_ids();
        return array_map('intval', $ids);
    }

    /**
     * Configured extras for one accommodation (option/choice-id discovery,
     * GET /accommodations/{id}): exactly the option set the booking handler
     * and QuoteCalculator accept.
     *
     * @return list<array<string, mixed>>
     */
    public function getAccommodationOptions(int $accomId): array
    {
        return OptionsPresenter::present($this->getOptionsWithChoices($accomId));
    }

    private function requireHBookFile(string $relative): void
    {
        $pluginFile = \WP_PLUGIN_DIR . '/hbook/hbook.php';
        if (!is_file($pluginFile)) {
            throw new RuntimeException('HBook plugin files not found');
        }
        $file = \WP_PLUGIN_DIR . '/hbook/' . $relative;
        if (!is_file($file)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal diagnostic; mapped to a generic REST internal error before any output.
            throw new RuntimeException("HBook file missing: {$relative}");
        }
        require_once $file;
    }
}
