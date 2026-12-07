<?php
/**
 * REST controller: hbook-ai/v1 read-only endpoints (Phase 1).
 *
 * Routes (brief v2 §6):
 *   GET  /accommodations
 *   GET  /accommodations/{id}
 *   POST /availability
 *   POST /price
 *   POST /coupons/validate
 *   GET  /languages (the `lang` vocabulary: supported languages)
 *
 * Stable error model: every error is a WP_Error serialized as
 *   {"code": "<stable_id>", "message": "...",
 *    "data": {"status": <http>, "details": ["<stable_id>", ...]}}
 * The stable contract is `code` plus `data.details[]` entries; validation
 * failures carry RequestValidator codes, business-rule failures carry the
 * codes below. Never leaks customer/reservation data.
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

namespace HBookAiApi;

use InvalidArgumentException;
use RuntimeException;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class RestController
{
    public const NAMESPACE_V1 = 'hbook-ai/v1';

    // Business-rule error codes (validation codes live in RequestValidator).
    public const NOT_FOUND = 'not_found';
    public const RULE_VIOLATION = 'rule_violation';
    public const UNPRICEABLE = 'unpriceable';
    public const INVALID_COUPON = 'invalid_coupon';
    public const UNSUPPORTED_LANGUAGE = 'unsupported_language';
    public const INTERNAL_ERROR = 'internal_error';

    private HBookBridge $bridge;
    private ApiKeyAuth $auth;
    private RequestGuard $guard;
    private ?AvailabilityService $availability = null;
    private ?QuoteCalculator $quotes = null;

    public function __construct(HBookBridge $bridge, ApiKeyAuth $auth)
    {
        $this->bridge = $bridge;
        $this->auth = $auth;
        $this->guard = new RequestGuard($auth);
    }

    public function registerRoutes(): void
    {
        \register_rest_route(self::NAMESPACE_V1, '/accommodations', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'listAccommodations'],
                'permission_callback' => [$this, 'requirePublic'],
                'args' => array_merge(self::paginationArgs(), self::langArg()),
            ],
        ]);
        \register_rest_route(self::NAMESPACE_V1, '/accommodations/(?P<id>\d+)', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'getAccommodation'],
                'permission_callback' => [$this, 'requirePublic'],
                'args' => array_merge(self::accommodationIdArgs(), self::langArg()),
            ],
        ]);
        \register_rest_route(self::NAMESPACE_V1, '/availability', [
            [
                'methods' => 'POST',
                'callback' => [$this, 'checkAvailability'],
                'permission_callback' => [$this, 'requireRead'],
                'args' => array_merge(self::stayArgs(), self::langArg()),
            ],
        ]);
        \register_rest_route(self::NAMESPACE_V1, '/price', [
            [
                'methods' => 'POST',
                'callback' => [$this, 'calculatePrice'],
                'permission_callback' => [$this, 'requireRead'],
                'args' => self::priceArgs(),
            ],
        ]);
        \register_rest_route(self::NAMESPACE_V1, '/coupons/validate', [
            [
                'methods' => 'POST',
                'callback' => [$this, 'validateCoupon'],
                'permission_callback' => [$this, 'requireRead'],
                'args' => self::couponArgs(),
            ],
        ]);
        \register_rest_route(self::NAMESPACE_V1, '/languages', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'listLanguages'],
                'permission_callback' => [$this, 'requirePublic'],
                'args' => [],
            ],
        ]);
    }

    // ------------------------------------------------------------------
    // Argument schemas (documentation-only; see BookingController for the
    // rationale — validation stays in RequestValidator for stable codes)
    // ------------------------------------------------------------------

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function langArg(): array
    {
        return [
            'lang' => [
                'description' => 'Language for text fields: the site language slug (e.g. fr) or '
                    . 'locale (e.g. fr_FR) — supported values: GET /languages. '
                    . 'Default: the site default language. Untranslated text '
                    . 'falls back to the default language with language_fallback: true.',
                'type' => 'string',
            ],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function accommodationIdArgs(): array
    {
        return [
            'id' => [
                'description' => 'Accommodation type id (WordPress post id).',
                'type' => 'integer',
                'minimum' => 1,
            ],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function paginationArgs(): array
    {
        return [
            'page' => [
                'description' => 'Page number (default 1).',
                'type' => 'integer',
                'minimum' => 1,
                'default' => 1,
            ],
            'per_page' => [
                'description' => 'Items per page (default 20, max 100).',
                'type' => 'integer',
                'minimum' => 1,
                'maximum' => 100,
                'default' => 20,
            ],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function stayArgs(): array
    {
        return [
            'check_in' => [
                'description' => 'Arrival date, YYYY-MM-DD (site-local, not in the past). Required.',
                'type' => 'string',
                'format' => 'date',
            ],
            'check_out' => [
                'description' => 'Departure date, YYYY-MM-DD (after check_in). Required.',
                'type' => 'string',
                'format' => 'date',
            ],
            'adults' => [
                'description' => 'Number of adults (>= 1). Required.',
                'type' => 'integer',
                'minimum' => 1,
            ],
            'children' => [
                'description' => 'Number of children (>= 0). Required.',
                'type' => 'integer',
                'minimum' => 0,
            ],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function priceArgs(): array
    {
        return [
            'accommodation_id' => [
                'description' => 'Accommodation type id (see GET /accommodations). Required.',
                'type' => 'integer',
                'minimum' => 1,
            ],
            'check_in' => [
                'description' => 'Arrival date, YYYY-MM-DD (site-local, not in the past). Required.',
                'type' => 'string',
                'format' => 'date',
            ],
            'check_out' => [
                'description' => 'Departure date, YYYY-MM-DD (after check_in). Required.',
                'type' => 'string',
                'format' => 'date',
            ],
            'adults' => [
                'description' => 'Number of adults (>= 1). Required.',
                'type' => 'integer',
                'minimum' => 1,
            ],
            'children' => [
                'description' => 'Number of children (>= 0). Required.',
                'type' => 'integer',
                'minimum' => 0,
            ],
            'options' => [
                'description' => 'Optional extras: one entry per option as {option_id, quantity} '
                    . 'or {option_id, choice_id}; each option at most once.',
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'option_id' => ['type' => 'integer', 'minimum' => 1],
                        'quantity' => ['type' => 'integer', 'minimum' => 0],
                        'choice_id' => ['type' => 'integer', 'minimum' => 1],
                    ],
                ],
            ],
            'coupon_code' => [
                'description' => 'Optional coupon code (see POST /coupons/validate).',
                'type' => 'string',
                'maxLength' => 64,
            ],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function couponArgs(): array
    {
        return [
            'coupon_code' => [
                'description' => 'Coupon code to validate. Required.',
                'type' => 'string',
                'maxLength' => 64,
            ],
            'accommodation_id' => [
                'description' => 'Accommodation type id the stay would be booked for. Required.',
                'type' => 'integer',
                'minimum' => 1,
            ],
            'check_in' => [
                'description' => 'Arrival date, YYYY-MM-DD. Required.',
                'type' => 'string',
                'format' => 'date',
            ],
            'check_out' => [
                'description' => 'Departure date, YYYY-MM-DD. Required.',
                'type' => 'string',
                'format' => 'date',
            ],
        ];
    }

    // ------------------------------------------------------------------
    // Permission callback
    // ------------------------------------------------------------------

    public function requireRead(WP_REST_Request $request): bool|WP_Error
    {
        // Shared guard: HTTPS policy, read scope, per-key/per-IP rate limits
        // (brief v2 §6, §10).
        return $this->guard->authorize($request, ApiKeyAuth::SCOPE_READ);
    }

    /**
     * Catalog routes are public (they mirror what HBook's own booking UI
     * shows anonymous visitors). The guard's transport policy and rate
     * limits still apply; a presented key is honored for its own quota.
     */
    public function requirePublic(WP_REST_Request $request): bool|WP_Error
    {
        return $this->guard->guardPublic($request);
    }

    // ------------------------------------------------------------------
    // Handlers
    // ------------------------------------------------------------------

    /**
     * @return WP_REST_Response|WP_Error
     */
    public function listAccommodations(WP_REST_Request $request)
    {
        return $this->guarded(function () use ($request) {
            $locale = $this->resolveLang($request);
            if ($locale instanceof WP_Error) {
                return $locale;
            }
            $ids = $this->bridge->getAllAccommodationIds();
            $page = max(1, (int) $request->get_param('page'));
            $perPage = min(100, max(1, (int) ($request->get_param('per_page') ?: 20)));
            $slice = array_slice($ids, ($page - 1) * $perPage, $perPage);
            $items = [];
            foreach ($slice as $id) {
                $item = $this->bridge->getAccommodation($id, $locale);
                if ($item !== null) {
                    $items[] = $item;
                }
            }
            return new WP_REST_Response([
                'items' => $items,
                'total' => count($ids),
                'page' => $page,
                'per_page' => $perPage,
                'language' => $this->bridge->languageSlug($locale),
                'available_languages' => $this->bridge->languageSlugs(),
            ], 200);
        });
    }

    /**
     * @return WP_REST_Response|WP_Error
     */
    public function getAccommodation(WP_REST_Request $request)
    {
        return $this->guarded(function () use ($request) {
            $locale = $this->resolveLang($request);
            if ($locale instanceof WP_Error) {
                return $locale;
            }
            $id = (int) $request['id'];
            $item = $this->bridge->getAccommodation($id, $locale);
            if ($item === null) {
                return $this->error(self::NOT_FOUND, 'Unknown accommodation.', 404);
            }
            // Option/choice-id discovery (Phase 2 follow-up): the configured
            // extras clients need to build options entries for /price,
            // /quotes and /reservations. The list endpoint stays light.
            $item['options'] = $this->bridge->getAccommodationOptions($id);
            return new WP_REST_Response($item, 200);
        });
    }

    /**
     * @return WP_REST_Response|WP_Error
     */
    public function checkAvailability(WP_REST_Request $request)
    {
        return $this->guarded(function () use ($request) {
            $validator = $this->validator();
            $errors = $validator->validateStay(
                [
                    'check_in' => $request->get_param('check_in'),
                    'check_out' => $request->get_param('check_out'),
                ],
                $request->get_param('adults'),
                $request->get_param('children')
            );
            if ($errors) {
                return $this->validationError($errors);
            }
            $locale = $this->resolveLang($request);
            if ($locale instanceof WP_Error) {
                return $locale;
            }
            $result = $this->availability()->search([
                'check_in' => (string) $request->get_param('check_in'),
                'check_out' => (string) $request->get_param('check_out'),
                'adults' => (int) $request->get_param('adults'),
                'children' => (int) $request->get_param('children'),
                'locale' => $locale,
            ]);
            return new WP_REST_Response($result, 200);
        });
    }

    /**
     * @return WP_REST_Response|WP_Error
     */
    public function calculatePrice(WP_REST_Request $request)
    {
        return $this->guarded(function () use ($request) {
            $validator = $this->validator();
            $errors = $validator->validateStay(
                [
                    'check_in' => $request->get_param('check_in'),
                    'check_out' => $request->get_param('check_out'),
                ],
                $request->get_param('adults'),
                $request->get_param('children')
            );
            $errors = array_merge(
                $errors,
                $validator->validateAccommodationId($request->get_param('accommodation_id'))
            );
            $options = $request->get_param('options') ?? [];
            if (!is_array($options)) {
                $errors[] = RequestValidator::MALFORMED_OPTION;
            } else {
                $errors = array_merge($errors, $validator->validateOptions($options));
            }
            $rawCoupon = $request->get_param('coupon_code');
            if ($rawCoupon !== null && !is_string($rawCoupon)) {
                $errors[] = RequestValidator::INVALID_COUPON_CODE;
                $couponCode = '';
            } else {
                $couponCode = (string) ($rawCoupon ?? '');
                $errors = array_merge($errors, $validator->validateCouponCode($couponCode));
            }
            if ($errors) {
                return $this->validationError($errors);
            }

            $accomId = (int) $request->get_param('accommodation_id');
            $checkIn = (string) $request->get_param('check_in');
            $checkOut = (string) $request->get_param('check_out');

            // Unknown reference/id -> 404 (brief v2 §6): never let a stale id
            // reach the pricing primitives.
            if ($this->bridge->getAccommodation($accomId) === null) {
                return $this->error(self::NOT_FOUND, 'Unknown accommodation.', 404);
            }

            // Bookability gate (docs/phase-0/04 §4.2): rule-violating stays
            // are rejected even when HBook would return a number.
            $evaluator = new BookabilityRules(
                fn (string $date) => $this->bridge->getSeason($date)
            );
            if (!$evaluator->isBookable(
                $this->bridge->getBookabilityMeta($accomId),
                $this->bridge->getBookingRules($accomId),
                $checkIn,
                $checkOut
            )) {
                return $this->error(
                    self::RULE_VIOLATION,
                    'Stay violates booking rules.',
                    422
                );
            }

            try {
                $quote = $this->quotes()->quote([
                    'accommodation_id' => $accomId,
                    'check_in' => $checkIn,
                    'check_out' => $checkOut,
                    'adults' => (int) $request->get_param('adults'),
                    'children' => (int) $request->get_param('children'),
                    'options' => array_values((array) $options),
                    'coupon_code' => $couponCode,
                ]);
            } catch (InvalidArgumentException $error) {
                return $this->error(
                    RequestValidator::MALFORMED_OPTION,
                    $error->getMessage(),
                    422
                );
            } catch (RuntimeException $error) {
                return $this->error(self::UNPRICEABLE, $error->getMessage(), 422);
            }

            if (isset($quote['coupon']) && is_array($quote['coupon']) && empty($quote['coupon']['applied'])) {
                return $this->error(self::INVALID_COUPON, 'Coupon is not valid for this stay.', 422);
            }
            return new WP_REST_Response($quote, 200);
        });
    }

    /**
     * @return WP_REST_Response|WP_Error
     */
    public function validateCoupon(WP_REST_Request $request)
    {
        return $this->guarded(function () use ($request) {
            $validator = $this->validator();
            $rawCoupon = $request->get_param('coupon_code');
            if ($rawCoupon === null || !is_string($rawCoupon)) {
                return $this->validationError([RequestValidator::INVALID_COUPON_CODE]);
            }
            $couponCode = $rawCoupon;
            $errors = $validator->validateCouponCode($couponCode);
            $errors = array_merge(
                $errors,
                $validator->validateAccommodationId($request->get_param('accommodation_id'))
            );
            $stayErrors = $validator->validateStay(
                [
                    'check_in' => $request->get_param('check_in'),
                    'check_out' => $request->get_param('check_out'),
                ],
                1,
                0
            );
            $errors = array_merge($errors, $stayErrors);
            if ($errors) {
                return $this->validationError($errors);
            }
            $coupon = $this->bridge->resolveCoupon(
                $couponCode,
                (int) $request->get_param('accommodation_id'),
                (string) $request->get_param('check_in'),
                (string) $request->get_param('check_out')
            );
            if ($coupon === null) {
                return $this->error(self::INVALID_COUPON, 'Coupon is not valid for this stay.', 422);
            }
            return new WP_REST_Response([
                'valid' => true,
                'coupon' => [
                    'code' => (string) ($coupon['code'] ?? $couponCode),
                    'amount' => (float) ($coupon['amount'] ?? 0),
                    'amount_type' => (string) ($coupon['amount_type'] ?? ''),
                ],
            ], 200);
        });
    }

    /**
     * Language discovery: the active languages the `lang` parameter accepts
     * (Phase 2 follow-up: multilingual support). Mirrors GET /customer-fields
     * — a discovery endpoint so clients never have to guess the vocabulary.
     *
     * @return WP_REST_Response|WP_Error
     */
    public function listLanguages(WP_REST_Request $request)
    {
        return $this->guarded(function () {
            return new WP_REST_Response(
                LanguagePresenter::describe($this->bridge->getLanguages()),
                200
            );
        });
    }

    // ------------------------------------------------------------------
    // Internals
    // ------------------------------------------------------------------

    /**
     * Resolve the optional `lang` parameter: shape via RequestValidator,
     * activity via the site's language list (brief v2 §6 error model).
     *
     * @return string|null|WP_Error locale, or an error to return
     */
    private function resolveLang(WP_REST_Request $request)
    {
        $lang = $request->get_param('lang');
        if ($lang === null || $lang === '') {
            return null;
        }
        $errors = $this->validator()->validateLanguage($lang);
        if ($errors) {
            return $this->validationError($errors);
        }
        $locale = $this->bridge->resolveLocale((string) $lang);
        if ($locale === null) {
            return $this->error(
                self::UNSUPPORTED_LANGUAGE,
                'Unsupported language.',
                400,
                [],
                ['allowed' => $this->bridge->languageSlugs()]
            );
        }
        return $locale;
    }

    private function validator(): RequestValidator
    {
        // Site-local "today" (matches how guests perceive dates), not UTC.
        return new RequestValidator((string) \current_time('Y-m-d'));
    }

    private function availability(): AvailabilityService
    {
        if ($this->availability === null) {
            $this->availability = new AvailabilityService($this->bridge);
        }
        return $this->availability;
    }

    private function quotes(): QuoteCalculator
    {
        if ($this->quotes === null) {
            $this->quotes = new QuoteCalculator($this->bridge);
        }
        return $this->quotes;
    }

    /**
     * @param callable(): (WP_REST_Response|WP_Error) $handler
     * @return WP_REST_Response|WP_Error
     */
    private function guarded(callable $handler)
    {
        try {
            return $handler();
        } catch (RuntimeException $error) {
            return $this->error(self::INTERNAL_ERROR, 'Internal error.', 500);
        } catch (\Throwable $error) {
            return $this->error(self::INTERNAL_ERROR, 'Internal error.', 500);
        }
    }

    /**
     * @param list<string> $codes
     * @return WP_Error
     */
    private function validationError(array $codes)
    {
        return $this->error(
            'validation_failed',
            'Request validation failed.',
            400,
            $codes
        );
    }

    /**
     * @param list<string> $details
     * @return WP_Error
     */
    /**
     * @param list<string> $details
     * @param array<string, mixed> $extra extra envelope payload
     */
    private function error(string $code, string $message, int $status, array $details = [], array $extra = [])
    {
        return new WP_Error($code, $message, array_merge([
            'status' => $status,
            'details' => $details,
        ], $extra));
    }
}
