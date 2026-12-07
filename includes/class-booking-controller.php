<?php
/**
 * REST controller: hbook-ai/v1 write-path endpoints (Phase 2).
 *
 * Routes (brief v2 §6 + the Phase 2 discovery endpoint):
 *   POST /quotes                          scope quote
 *   GET  /quotes/{id}                     scope quote
 *   POST /reservations                    scope book
 *   GET  /reservations/{reference}        scope read + reservation access token
 *   GET  /customer-fields                 public (guest fields the booking needs)
 *
 * All safety enforcement (quote binding, guest approval, idempotency, drift
 * guard, rate limits) lives server-side in ReservationService / RequestGuard
 * (brief v2 §8). Errors use the stable envelope of class-rest-controller.php:
 *   {"code": "<stable_id>", "message": "...",
 *    "data": {"status": <http>, "details": ["<stable_id>", ...], ...}}
 * rich error payloads (drift totals, discrepancy bodies) ride along in data.
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

namespace HBookAiApi;

use Throwable;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class BookingController
{
    private HBookBridge $bridge;
    private RequestGuard $guard;
    private ReservationService $service;

    public function __construct(HBookBridge $bridge, RequestGuard $guard, ReservationService $service)
    {
        $this->bridge = $bridge;
        $this->guard = $guard;
        $this->service = $service;
    }

    public function registerRoutes(): void
    {
        \register_rest_route(RestController::NAMESPACE_V1, '/quotes', [
            [
                'methods' => 'POST',
                'callback' => [$this, 'createQuote'],
                'permission_callback' => fn (WP_REST_Request $r) => $this->guard->authorize($r, ApiKeyAuth::SCOPE_QUOTE),
                'args' => self::quoteArgs(),
            ],
        ]);
        \register_rest_route(RestController::NAMESPACE_V1, '/quotes/(?P<id>qt_[0-9a-f]{32})', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'getQuote'],
                'permission_callback' => fn (WP_REST_Request $r) => $this->guard->authorize($r, ApiKeyAuth::SCOPE_QUOTE),
                'args' => self::quoteIdArgs(),
            ],
        ]);
        \register_rest_route(RestController::NAMESPACE_V1, '/reservations', [
            [
                'methods' => 'POST',
                'callback' => [$this, 'createReservation'],
                'permission_callback' => fn (WP_REST_Request $r) => $this->guard->authorize($r, ApiKeyAuth::SCOPE_BOOK),
                'args' => self::reservationArgs(),
            ],
        ]);
        \register_rest_route(RestController::NAMESPACE_V1, '/reservations/(?P<reference>[A-Za-z0-9]{4,16})', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'getReservation'],
                'permission_callback' => fn (WP_REST_Request $r) => $this->guard->authorize($r, ApiKeyAuth::SCOPE_READ),
                'args' => self::referenceArgs(),
            ],
        ]);
        \register_rest_route(RestController::NAMESPACE_V1, '/customer-fields', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'customerFields'],
                'permission_callback' => fn (WP_REST_Request $r) => $this->guard->guardPublic($r),
                'args' => [],
            ],
        ]);
    }

    // ------------------------------------------------------------------
    // Argument schemas
    //
    // Documentation-only (brief v2 §6 decision): they self-document the API
    // in the REST index / OPTIONS and feed the Phase 3 MCP tool schemas.
    // Enforcement stays in RequestValidator/GuestDetails/ReservationService
    // so error responses keep the stable code + details[] envelope — hence
    // no validate_callback, no sanitize_callback and no required flags
    // (WP would otherwise reject with generic rest_* codes before ours run).
    // ------------------------------------------------------------------

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function quoteArgs(): array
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
            'lang' => [
                'description' => 'Language slug or locale for the booking (stored on the reservation '
                    . 'and used for its emails; supported values: GET /languages; '
                    . 'see GET /customer-fields for field labels). '
                    . 'Default: the site default language.',
                'type' => 'string',
            ],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function quoteIdArgs(): array
    {
        return [
            'id' => [
                'description' => 'Server-issued quote id (qt_...), bound to the requesting client.',
                'type' => 'string',
                'pattern' => '^qt_[0-9a-f]{32}$',
            ],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function reservationArgs(): array
    {
        return [
            'quote_id' => [
                'description' => 'Approved quote id (qt_...). Required; quotes are single-use and expire.',
                'type' => 'string',
                'pattern' => '^qt_[0-9a-f]{32}$',
            ],
            'idempotency_key' => [
                'description' => 'Client-chosen key making retries safe (same key + payload replays the '
                    . 'recorded response; different payload is a 409). Required.',
                'type' => 'string',
                'maxLength' => 128,
            ],
            'guest_approved' => [
                'description' => 'Must be boolean true: the guest explicitly approved the quoted totals. Required.',
                'type' => 'boolean',
            ],
            'guest' => [
                'description' => 'Guest details. Required; fields are validated against the site\'s configured '
                    . 'form fields (see GET /customer-fields).',
                'type' => 'object',
                'properties' => [
                    'email' => [
                        'description' => 'Guest e-mail (customer upsert key). Required.',
                        'type' => 'string',
                        'format' => 'email',
                    ],
                    'fields' => [
                        'description' => 'Map of customer field id => value (ids from GET /customer-fields).',
                        'type' => 'object',
                    ],
                    'additional_info' => [
                        'description' => 'Map of additional-booking-info field id => value.',
                        'type' => 'object',
                    ],
                    'usa_state_iso' => [
                        'description' => 'US state code; only when the country field value is US.',
                        'type' => 'string',
                    ],
                    'canada_province_iso' => [
                        'description' => 'Canadian province code; only when the country field value is CA.',
                        'type' => 'string',
                    ],
                ],
            ],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function referenceArgs(): array
    {
        return [
            'reference' => [
                'description' => 'Reservation reference (HBook alphanum id). Requires the one-time reservation '
                    . 'access token in the X-Reservation-Token header; the reference alone is never sufficient.',
                'type' => 'string',
                'pattern' => '^[A-Za-z0-9]{4,16}$',
            ],
        ];
    }

    // ------------------------------------------------------------------
    // Handlers
    // ------------------------------------------------------------------

    /**
     * @return WP_REST_Response|WP_Error
     */
    public function createQuote(WP_REST_Request $request)
    {
        return $this->guarded(function () use ($request) {
            $validator = $this->validator();
            $errors = $validator->validateKnownParams($request->get_params(), [
                'accommodation_id', 'check_in', 'check_out',
                'adults', 'children', 'options', 'coupon_code', 'lang',
            ]);
            $errors = array_merge($errors, $validator->validateStay(
                [
                    'check_in' => $request->get_param('check_in'),
                    'check_out' => $request->get_param('check_out'),
                ],
                $request->get_param('adults'),
                $request->get_param('children')
            ));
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
            $locale = $this->resolveLang($request);
            if ($locale instanceof WP_Error) {
                return $locale;
            }
            if ($errors) {
                return $this->validationError($errors);
            }

            $result = $this->service->createQuote($this->guard->clientId($request), [
                'accommodation_id' => (int) $request->get_param('accommodation_id'),
                'check_in' => (string) $request->get_param('check_in'),
                'check_out' => (string) $request->get_param('check_out'),
                'adults' => (int) $request->get_param('adults'),
                'children' => (int) $request->get_param('children'),
                'options' => array_values((array) $options),
                'coupon_code' => $couponCode,
                'lang' => $locale ?? '',
            ]);
            return new WP_REST_Response($result, 201);
        });
    }

    /**
     * @return WP_REST_Response|WP_Error
     */
    public function getQuote(WP_REST_Request $request)
    {
        return $this->guarded(function () use ($request) {
            $result = $this->service->getQuote(
                $this->guard->clientId($request),
                (string) $request['id']
            );
            return new WP_REST_Response($result, 200);
        });
    }

    /**
     * @return WP_REST_Response|WP_Error
     */
    public function createReservation(WP_REST_Request $request)
    {
        return $this->guarded(function () use ($request) {
            $validator = $this->validator();
            $errors = $validator->validateKnownParams($request->get_params(), [
                'quote_id', 'idempotency_key', 'guest_approved', 'guest',
            ]);
            $errors = array_merge($errors, $validator->validateQuoteId($request->get_param('quote_id')));
            $errors = array_merge(
                $errors,
                $validator->validateIdempotencyKey($request->get_param('idempotency_key'))
            );
            $guest = $request->get_param('guest');
            if (!is_array($guest)) {
                $errors[] = GuestDetails::MALFORMED_GUEST;
            }
            if ($errors) {
                return $this->validationError($errors);
            }

            $result = $this->service->createReservation(
                $this->guard->clientId($request),
                (string) $request->get_param('idempotency_key'),
                (string) $request->get_param('quote_id'),
                $request->get_param('guest_approved') === true,
                $guest
            );
            return new WP_REST_Response($result['body'], $result['status']);
        });
    }

    /**
     * @return WP_REST_Response|WP_Error
     */
    public function getReservation(WP_REST_Request $request)
    {
        return $this->guarded(function () use ($request) {
            $token = (string) ($request->get_header('x-reservation-token') ?? '');
            $result = $this->service->getReservation((string) $request['reference'], $token);
            return new WP_REST_Response($result, 200);
        });
    }

    /**
     * Guest-details schema discovery: HBook's configured customer and
     * additional-booking-info form fields (Phase 2 scope decision).
     *
     * @return WP_REST_Response|WP_Error
     */
    public function customerFields(WP_REST_Request $request)
    {
        return $this->guarded(function () {
            return new WP_REST_Response([
                'customer_fields' => $this->fieldSchema($this->bridge->getCustomerFormFields()),
                'additional_info_fields' => $this->fieldSchema($this->bridge->getBookingInfoFormFields()),
                'notes' => [
                    'email_field' => 'email',
                    'region_fields' => ['usa_state_iso', 'canada_province_iso'],
                ],
            ], 200);
        });
    }

    // ------------------------------------------------------------------
    // Internals
    // ------------------------------------------------------------------

    /**
     * @param list<array<string, mixed>> $fields
     * @return list<array<string, mixed>>
     */
    private function fieldSchema(array $fields): array
    {
        $schema = [];
        foreach ($fields as $field) {
            $choices = [];
            foreach ((array) ($field['choices'] ?? []) as $choice) {
                $choices[] = [
                    'id' => (int) ($choice['id'] ?? 0),
                    'name' => (string) ($choice['name'] ?? ''),
                ];
            }
            $schema[] = [
                'id' => (string) $field['id'],
                'type' => (string) ($field['type'] ?? 'text'),
                'name' => (string) ($field['name'] ?? ''),
                'required' => (string) ($field['required'] ?? 'no') === 'yes',
                'choices' => $choices,
            ];
        }
        return $schema;
    }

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
            return new WP_Error(RestController::UNSUPPORTED_LANGUAGE, 'Unsupported language.', [
                'status' => 400,
                'details' => [],
                'allowed' => $this->bridge->languageSlugs(),
            ]);
        }
        return $locale;
    }

    private function validator(): RequestValidator
    {
        // Site-local "today" (matches how guests perceive dates), not UTC.
        return new RequestValidator((string) \current_time('Y-m-d'));
    }

    /**
     * @param callable(): (WP_REST_Response|WP_Error) $handler
     * @return WP_REST_Response|WP_Error
     */
    private function guarded(callable $handler)
    {
        try {
            return $handler();
        } catch (BookingException $error) {
            $payload = $error->payload();
            $details = array_values((array) ($payload['details'] ?? []));
            // The envelope carries code/message once; drop payload duplicates.
            unset($payload['details'], $payload['code'], $payload['message']);
            return new WP_Error($error->errorCode(), $error->getMessage(), array_merge(
                ['status' => $error->httpStatus(), 'details' => $details],
                $payload
            ));
        } catch (Throwable $error) {
            return new WP_Error('internal_error', 'Internal error.', [
                'status' => 500,
                'details' => [],
            ]);
        }
    }

    /**
     * @param list<string> $codes
     */
    private function validationError(array $codes): WP_Error
    {
        return new WP_Error('validation_failed', 'Request validation failed.', [
            'status' => 400,
            'details' => $codes,
        ]);
    }
}
