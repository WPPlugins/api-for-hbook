<?php
/**
 * Quote -> commit booking workflow (Phase 2, brief v2 §7/§8).
 *
 * Orchestrates:
 *   - quote issuance (price + availability snapshot, 20 min TTL, single use);
 *   - server-side guest approval enforcement (guest_approved: true);
 *   - idempotency (claim state machine, fingerprint conflicts, replays);
 *   - the pre-create drift guard (recompute vs snapshot -> 409);
 *   - GET_LOCK serialization per accommodation + dates (API-vs-API, §9.1);
 *   - the loopback adapter call and response translation;
 *   - unknown-outcome recovery through the capture table (§7.4);
 *   - post-create read-back and discrepancy parking (docs/phase-0/08 §8.2);
 *   - reservation access tokens (§10) and audit records.
 *
 * All safety enforcement lives here, server-side: MCP annotations are
 * advisory only (brief v2 §8).
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

namespace HBookAiApi;

use InvalidArgumentException;
use RuntimeException;

final class ReservationService
{
    /** Quote TTL in seconds (brief v2 §8: 15-30 min). */
    public const QUOTE_TTL = 1200;

    /** Idempotency record TTL (brief v2 §7.4). */
    public const IDEMPOTENCY_TTL = 86400;

    /** Named-lock acquisition timeout (seconds). */
    public const LOCK_TIMEOUT = 15;

    /** Clock skew allowance for capture-based recovery windows. */
    public const RECOVERY_SKEW = 60;

    private HBookBridge $bridge;
    private QuoteStore $quotes;
    private IdempotencyStore $idempotency;
    private CaptureStore $captures;
    private TokenStore $tokens;
    private AuditLog $audit;
    private LoopbackAdapter $adapter;
    private QuoteCalculator $calculator;

    public function __construct(
        HBookBridge $bridge,
        QuoteStore $quotes,
        IdempotencyStore $idempotency,
        CaptureStore $captures,
        TokenStore $tokens,
        AuditLog $audit,
        LoopbackAdapter $adapter,
        QuoteCalculator $calculator
    ) {
        $this->bridge = $bridge;
        $this->quotes = $quotes;
        $this->idempotency = $idempotency;
        $this->captures = $captures;
        $this->tokens = $tokens;
        $this->audit = $audit;
        $this->adapter = $adapter;
        $this->calculator = $calculator;
    }

    // ------------------------------------------------------------------
    // POST /quotes
    // ------------------------------------------------------------------

    /**
     * Issue an expiring quote bound to the authenticated client.
     *
     * @param array<string, mixed> $request {accommodation_id, check_in,
     *        check_out, adults, children, options?, coupon_code?}
     * @return array<string, mixed> {quote_id, state, expires_at, quote}
     * @throws BookingException
     */
    public function createQuote(string $clientId, array $request): array
    {
        $accomId = (int) $request['accommodation_id'];
        $checkIn = (string) $request['check_in'];
        $checkOut = (string) $request['check_out'];

        // Unknown reference/id -> 404 (brief v2 §6): never let a stale id
        // reach the pricing primitives.
        if ($this->bridge->getAccommodation($accomId) === null) {
            throw new BookingException('not_found', 'Unknown accommodation.', 404);
        }

        // Bookability gate (same as /price): rule-violating stays are not
        // quotable even when HBook would price them (docs/phase-0/04 §4.2).
        $evaluator = new BookabilityRules(
            fn (string $date) => $this->bridge->getSeason($date)
        );
        if (!$evaluator->isBookable(
            $this->bridge->getBookabilityMeta($accomId),
            $this->bridge->getBookingRules($accomId),
            $checkIn,
            $checkOut
        )) {
            throw new BookingException('rule_violation', 'Stay violates booking rules.', 422);
        }

        // Availability snapshot: the requested accommodation must be among
        // the bookable candidates for the stay (occupancy + inventory).
        $available = $this->bridge->getAvailableAccomPerPeopleDates(
            (int) $request['adults'],
            (int) $request['children'],
            $checkIn,
            $checkOut
        );
        if (!in_array($accomId, $available, true)) {
            throw new BookingException('sold_out', 'No availability for the requested stay.', 409);
        }

        try {
            $snapshot = $this->calculator->quote($request);
        } catch (InvalidArgumentException $error) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Message is data in a JSON-encoded REST error response, never HTML.
            throw new BookingException('malformed_option', $error->getMessage(), 422);
        } catch (RuntimeException $error) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Message is data in a JSON-encoded REST error response, never HTML.
            throw new BookingException('unpriceable', $error->getMessage(), 422);
        }

        if (
            !empty($request['coupon_code'])
            && isset($snapshot['coupon'])
            && is_array($snapshot['coupon'])
            && empty($snapshot['coupon']['applied'])
        ) {
            throw new BookingException('invalid_coupon', 'Coupon is not valid for this stay.', 422);
        }

        $snapshot['availability'] = [
            'available' => true,
            'checked_at' => (string) \current_time('mysql', 1),
        ];

        $canonical = $this->canonicalRequest($request);
        $quoteId = $this->quotes->create($clientId, $canonical, $snapshot, self::QUOTE_TTL);
        $this->audit->record(
            'quote_created',
            $this->correlationId(),
            $clientId,
            0,
            '',
            ['quote_id' => $quoteId, 'total' => (float) ($snapshot['total'] ?? 0)]
        );

        return [
            'quote_id' => $quoteId,
            'state' => 'open',
            'expires_at' => gmdate('Y-m-d H:i:s', time() + self::QUOTE_TTL),
            'quote' => $snapshot,
        ];
    }

    /**
     * Retrieve a quote (bound to the client that issued it).
     *
     * @return array<string, mixed>
     * @throws BookingException
     */
    public function getQuote(string $clientId, string $quoteId): array
    {
        $quote = $this->quotes->get($quoteId);
        if ($quote === null || $quote['client_id'] !== $clientId) {
            throw new BookingException('quote_not_found', 'Unknown quote.', 404);
        }
        $state = 'open';
        if ($quote['state'] === 'consumed') {
            $state = 'consumed';
        } elseif ($this->isExpired($quote)) {
            $state = 'expired';
        }
        return [
            'quote_id' => $quote['quote_id'],
            'state' => $state,
            'expires_at' => $quote['expires_at'],
            'request' => $quote['request'],
            'quote' => $quote['snapshot'],
        ];
    }

    // ------------------------------------------------------------------
    // POST /reservations
    // ------------------------------------------------------------------

    /**
     * Create a reservation from an approved quote.
     *
     * @param array<string, mixed> $guestInput validated against HBook's
     *        configured form fields (GuestDetails)
     * @return array{status: int, body: array<string, mixed>} success outcome
     *         (201 created, 200 recovered, or the recorded replay)
     * @throws BookingException for every non-2xx outcome (also for recorded
     *         failures being replayed)
     */
    public function createReservation(
        string $clientId,
        string $idempotencyKey,
        string $quoteId,
        bool $guestApproved,
        array $guestInput
    ): array {
        $correlationId = $this->correlationId();

        // Server-side guest approval (brief v2 §8.3).
        if (!$guestApproved) {
            throw new BookingException(
                'approval_required',
                'Explicit guest approval is required (guest_approved: true).',
                400
            );
        }

        [$guest, $guestErrors] = GuestDetails::fromInput(
            $guestInput,
            $this->bridge->getCustomerFormFields(),
            $this->bridge->getBookingInfoFormFields()
        );
        if ($guest === null) {
            throw new BookingException(
                'validation_failed',
                'Guest details are invalid.',
                400,
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Validation details are data in a JSON-encoded REST error response, never HTML.
                ['details' => $guestErrors]
            );
        }

        $fingerprint = IdempotencyStore::fingerprint([
            'quote_id' => $quoteId,
            'guest' => $guest->fingerprintData(),
            'guest_approved' => true,
        ]);

        // Existing attempt with this key: conflict or verbatim replay BEFORE
        // any quote lifecycle check — a recorded outcome is returned even
        // after the quote has been consumed (brief v2 §7.4).
        $existing = $this->idempotency->get($clientId, $idempotencyKey);
        if ($existing !== null) {
            if ($existing['fingerprint'] !== $fingerprint) {
                throw new BookingException(
                    'idempotency_key_conflict',
                    'This idempotency key was already used with a different payload.',
                    409
                );
            }
            if (
                in_array($existing['state'], [IdempotencyStore::STATE_DONE, IdempotencyStore::STATE_FAILED], true)
                && is_array($existing['response'])
            ) {
                return $this->replay($existing['response']);
            }
        }

        $quote = $this->quotes->get($quoteId);
        if ($quote === null || $quote['client_id'] !== $clientId) {
            throw new BookingException('quote_not_found', 'Unknown quote.', 404);
        }
        // Quote lifecycle only gates NEW attempts: retries of our own claim
        // need the recovery path below even when the quote is already
        // consumed or expired.
        if ($existing === null && $quote['state'] === 'consumed') {
            throw new BookingException('quote_consumed', 'This quote has already been used.', 409);
        }
        if ($existing === null && $this->isExpired($quote)) {
            throw new BookingException('quote_expired', 'This quote has expired.', 410);
        }

        $request = $quote['request'];

        // Atomic claim (brief v2 §7.4): exactly one caller owns an attempt.
        $claim = $this->idempotency->claim($clientId, $idempotencyKey, $fingerprint, self::IDEMPOTENCY_TTL);
        if (!$claim['claimed']) {
            $row = $claim['existing'];
            if (
                $row !== null
                && in_array($row['state'], [IdempotencyStore::STATE_DONE, IdempotencyStore::STATE_FAILED], true)
                && is_array($row['response'])
            ) {
                return $this->replay($row['response']);
            }
            throw new BookingException(
                'idempotency_in_progress',
                'Another attempt with this idempotency key is in progress.',
                409
            );
        }

        if ($claim['existing'] !== null) {
            // Took over an abandoned attempt: the capture table decides
            // whether a reservation already exists — never blindly retry
            // without this check (brief v2 §7.4).
            $recovered = $this->resolveUnknownOutcome($quote, $guest, $clientId, $idempotencyKey, $correlationId);
            if ($recovered !== null) {
                return $recovered;
            }
            // Recovery says "not created". An expired quote is terminal; a
            // quote consumed by our own earlier attempt is given back to the
            // market so the retry can book; one consumed by anyone else is
            // terminal (single-use quotes, brief v2 §8).
            if ($this->isExpired($quote)) {
                $this->idempotency->mark($clientId, $idempotencyKey, IdempotencyStore::STATE_FAILED, null, [
                    'status' => 410,
                    'body' => ['code' => 'quote_expired', 'message' => 'This quote has expired.'],
                ]);
                throw new BookingException('quote_expired', 'This quote has expired.', 410);
            }
            if ($quote['state'] === 'consumed') {
                $nonce = self::attemptNonce($clientId, $idempotencyKey);
                if (($quote['commit_key'] ?? '') !== $nonce || !$this->quotes->reopen((string) $quote['quote_id'], $nonce)) {
                    $this->idempotency->mark($clientId, $idempotencyKey, IdempotencyStore::STATE_FAILED, null, [
                        'status' => 409,
                        'body' => ['code' => 'quote_consumed', 'message' => 'This quote has already been used.'],
                    ]);
                    throw new BookingException('quote_consumed', 'This quote has already been used.', 409);
                }
                $quote['state'] = 'open';
            }
        }

        // Pre-create drift guard (brief v2 §8.4): recompute immediately
        // before the loopback call; on drift abort and require re-approval.
        try {
            $current = $this->calculator->quote($request);
        } catch (InvalidArgumentException $error) {
            $this->idempotency->release($clientId, $idempotencyKey);
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Message is data in a JSON-encoded REST error response, never HTML.
            throw new BookingException('malformed_option', $error->getMessage(), 422);
        } catch (RuntimeException $error) {
            $this->idempotency->release($clientId, $idempotencyKey);
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Message is data in a JSON-encoded REST error response, never HTML.
            throw new BookingException('unpriceable', $error->getMessage(), 422);
        }
        // Test seam: the post-create discrepancy edge (§8.4) exists precisely
        // because config can change faster than this recompute observes; the
        // differential harness uses this filter to reproduce that window.
        if (\defined('HBOOK_AI_ENABLE_TEST_SEAMS')) {
            $current = (array) \apply_filters('hbook_ai_quote_recompute', $current, $request);
        }
        $diff = QuoteComparator::diff($quote['snapshot'], $current);
        if ($diff !== []) {
            // Nothing was attempted: release the claim so the key stays
            // reusable once the guest re-approves a fresh quote.
            $this->idempotency->release($clientId, $idempotencyKey);
            $this->audit->record('drift_abort', $correlationId, $clientId, 0, $idempotencyKey, [
                'quote_id' => $quoteId,
                'fields' => $diff,
            ]);
            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Drift totals are data in a JSON-encoded REST error response, never HTML.
            throw new BookingException(
                'price_drift',
                'Quoted totals changed since the quote was issued; re-approval is required.',
                409,
                [
                    'fields' => $diff,
                    'expected' => $this->totalsOf($quote['snapshot']),
                    'actual' => $this->totalsOf($current),
                ]
            );
            // phpcs:enable
        }

        // Re-resolve the pre-validated coupon id for the handler payload.
        $couponId = '';
        if (!empty($quote['snapshot']['coupon']['applied'])) {
            $coupon = $this->bridge->resolveCoupon(
                (string) ($request['coupon_code'] ?? ''),
                (int) $request['accommodation_id'],
                (string) $request['check_in'],
                (string) $request['check_out']
            );
            if ($coupon === null) {
                $this->idempotency->release($clientId, $idempotencyKey);
                throw new BookingException(
                    'price_drift',
                    'The coupon on this quote is no longer valid; re-approval is required.',
                    409,
                    ['fields' => ['coupon.value']]
                );
            }
            $couponId = (string) ($coupon['id'] ?? '');
        }

        return $this->attemptBooking(
            $quote,
            $guest,
            $clientId,
            $idempotencyKey,
            $couponId,
            $correlationId
        );
    }

    // ------------------------------------------------------------------
    // GET /reservations/{reference}
    // ------------------------------------------------------------------

    /**
     * Retrieve a reservation for the holder of its access token. The
     * alphanum reference alone is never sufficient (brief v2 §10).
     *
     * @return array<string, mixed>
     * @throws BookingException
     */
    public function getReservation(string $reference, string $plaintextToken): array
    {
        $token = $this->tokens->verify($reference, $plaintextToken);
        if ($token === null) {
            throw new BookingException(
                'invalid_access_token',
                'A valid reservation access token is required.',
                401
            );
        }
        if ((int) $token['revoked'] === 1) {
            throw new BookingException(
                'access_token_revoked',
                'This reservation access token has been revoked.',
                403
            );
        }

        $row = $this->bridge->getResaByReference($reference);
        if ($row === null) {
            throw new BookingException('reservation_not_found', 'Unknown reservation.', 404);
        }
        return ReservationPresenter::present($row, $this->guestDataFor($row));
    }

    // ------------------------------------------------------------------
    // Booking attempt (loopback + read-back + post-create edge)
    // ------------------------------------------------------------------

    /**
     * @param array<string, mixed> $quote
     * @return array{status: int, body: array<string, mixed>}
     */
    private function attemptBooking(
        array $quote,
        GuestDetails $guest,
        string $clientId,
        string $idempotencyKey,
        string $couponId,
        string $correlationId
    ): array {
        $request = $quote['request'];
        $attemptNonce = self::attemptNonce($clientId, $idempotencyKey);
        $lockKey = self::lockKey($request);
        if (!$this->acquireLock($lockKey)) {
            // Nothing was attempted: release so the key stays reusable.
            $this->idempotency->release($clientId, $idempotencyKey);
            throw new BookingException(
                'booking_in_progress',
                'Another booking for the same accommodation and dates is being processed.',
                409
            );
        }

        try {
            // Commit the single-use quote inside the critical section (brief
            // v2 §8): two parallel attempts with different keys cannot both
            // book from one quote, whatever the confirmation options.
            if (!$this->quotes->consume((string) $quote['quote_id'], $attemptNonce)) {
                $this->idempotency->release($clientId, $idempotencyKey);
                throw new BookingException('quote_consumed', 'This quote has already been used.', 409);
            }

            $locale = (string) ($request['lang'] ?? '');
            $body = AdapterPayload::build($request, $guest, $couponId, $attemptNonce);
            $this->audit->record('booking_attempt', $correlationId, $clientId, 0, $idempotencyKey, [
                'quote_id' => $quote['quote_id'],
                'total' => (float) ($quote['snapshot']['total'] ?? 0),
            ]);

            [$raw, $transportError] = $this->adapter->call($body, $locale);

            if ($transportError !== null || trim((string) $raw) === '') {
                // Unknown outcome: the sub-request may have created the
                // reservation before the response was lost.
                $row = $this->findCaptured($quote, $guest, $clientId, $idempotencyKey);
                if ($row !== null) {
                    return $this->finalizeCreated($row, $quote, $guest, $clientId, $idempotencyKey, $correlationId, 'recovered');
                }
                $this->idempotency->mark($clientId, $idempotencyKey, IdempotencyStore::STATE_UNKNOWN, null, null);
                if ($transportError !== null) {
                    throw new BookingException(
                        'outcome_unknown',
                        'The booking attempt did not complete and the outcome is unknown. '
                        . 'Retry with the same idempotency key to resolve it safely.',
                        504,
                        ['retryable' => true]
                    );
                }
                throw new BookingException(
                    'adapter_invalid_response',
                    'The booking handler returned an empty response and the outcome is unknown. '
                    . 'Retry with the same idempotency key to resolve it safely.',
                    502,
                    ['retryable' => true]
                );
            }

            $translated = AdapterResponse::translate($raw, $this->bridge->bookingErrorMap($locale));

            if ($translated['outcome'] === AdapterResponse::OUTCOME_CREATED) {
                $row = $this->adapter->readBack((int) $translated['resa_id']);
                if ($row === null) {
                    $row = $this->captures->findByAlphanum((string) $translated['reference']);
                }
                if ($row === null) {
                    $this->idempotency->mark($clientId, $idempotencyKey, IdempotencyStore::STATE_UNKNOWN, null, null);
                    throw new BookingException(
                        'adapter_invalid_response',
                        'The reservation was created but could not be read back. '
                        . 'Retry with the same idempotency key to resolve it safely.',
                        502,
                        ['retryable' => true]
                    );
                }
                return $this->finalizeCreated($row, $quote, $guest, $clientId, $idempotencyKey, $correlationId, 'created');
            }

            if ($translated['outcome'] === AdapterResponse::OUTCOME_INVALID) {
                $row = $this->findCaptured($quote, $guest, $clientId, $idempotencyKey);
                if ($row !== null) {
                    return $this->finalizeCreated($row, $quote, $guest, $clientId, $idempotencyKey, $correlationId, 'recovered');
                }
                $this->idempotency->mark($clientId, $idempotencyKey, IdempotencyStore::STATE_UNKNOWN, null, null);
                throw new BookingException(
                    'adapter_invalid_response',
                    'The booking handler returned an unrecognized response and the outcome is unknown. '
                    . 'Retry with the same idempotency key to resolve it safely.',
                    502,
                    ['retryable' => true]
                );
            }

            // Handler-side rejection: terminal, nothing was created — give
            // the quote back to the market.
            $this->quotes->reopen((string) $quote['quote_id'], $attemptNonce);
            $this->idempotency->mark($clientId, $idempotencyKey, IdempotencyStore::STATE_FAILED, null, [
                'status' => (int) $translated['status'],
                'body' => [
                    'code' => (string) $translated['code'],
                    'message' => (string) $translated['message'],
                ],
            ]);
            $this->audit->record('booking_failed', $correlationId, $clientId, 0, $idempotencyKey, [
                'code' => (string) $translated['code'],
            ]);
            throw new BookingException(
                (string) $translated['code'],
                (string) $translated['message'],
                (int) $translated['status']
            );
        } finally {
            $this->releaseLock($lockKey);
        }
    }

    /**
     * Post-create read-back, discrepancy handling and token issuance
     * (brief v2 §7.3, §8.4; docs/phase-0/08 §8.2).
     *
     * @param array<string, mixed> $row authoritative reservation row
     * @param array<string, mixed> $quote
     * @return array{status: int, body: array<string, mixed>}
     */
    private function finalizeCreated(
        array $row,
        array $quote,
        GuestDetails $guest,
        string $clientId,
        string $idempotencyKey,
        string $correlationId,
        string $origin
    ): array {
        $resaId = (int) $row['id'];
        $presented = ReservationPresenter::present($row, $guest->guestData());
        $token = $this->tokens->issue($resaId, (string) $presented['reference']);
        if ($origin === 'recovered') {
            $this->audit->record('outcome_recovered', $correlationId, $clientId, $resaId, $idempotencyKey, [
                'quote_id' => $quote['quote_id'],
            ]);
        }

        // Post-create drift edge (brief v2 §8.4): HBook's authoritative
        // totals differ from the approved quote (config changed mid-request).
        $diff = QuoteComparator::diffTotals($quote['snapshot'], [
            'total' => (float) $row['price'],
            'deposit' => (float) $row['deposit'],
        ]);
        if ($diff !== []) {
            // Park in 'pending' (docs/phase-0/08 §8.2): keep the blocks, do
            // not cancel or delete; require re-approval before any action.
            if (in_array((string) $row['status'], ['new', 'confirmed'], true)) {
                $this->bridge->updateResaStatus($resaId, 'pending');
                $presented['status'] = 'pending';
                $presented['derived_state'] = 'pending';
            }
            $this->audit->record('price_discrepancy_parked', $correlationId, $clientId, $resaId, $idempotencyKey, [
                'quote_id' => $quote['quote_id'],
                'fields' => $diff,
            ]);
            $body = [
                'code' => 'price_discrepancy',
                'message' => 'The reservation was created at different totals than quoted and is pending review.',
                'reservation' => $presented,
                'access_token' => $token,
                'quote_totals' => $this->totalsOf($quote['snapshot']),
                'actual_totals' => $this->totalsOf(['total' => (float) $row['price'], 'deposit' => (float) $row['deposit']]),
            ];
            $this->idempotency->mark($clientId, $idempotencyKey, IdempotencyStore::STATE_DONE, $resaId, [
                'status' => 409,
                'body' => $body,
            ]);
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Recorded message is replayed as data in a JSON-encoded REST error response, never HTML.
            throw new BookingException('price_discrepancy', (string) $body['message'], 409, $body);
        }

        $body = [
            'reservation' => $presented,
            'access_token' => $token,
            'quote_id' => (string) $quote['quote_id'],
            'correlation_id' => $correlationId,
            'outcome' => $origin,
        ];
        $this->idempotency->mark($clientId, $idempotencyKey, IdempotencyStore::STATE_DONE, $resaId, [
            'status' => $origin === 'recovered' ? 200 : 201,
            'body' => $body,
        ]);
        $this->audit->record('booking_created', $correlationId, $clientId, $resaId, $idempotencyKey, [
            'quote_id' => $quote['quote_id'],
            'outcome' => $origin,
            'total' => (float) $row['price'],
        ]);
        return ['status' => $origin === 'recovered' ? 200 : 201, 'body' => $body];
    }

    // ------------------------------------------------------------------
    // Unknown-outcome recovery (brief v2 §7.4)
    // ------------------------------------------------------------------

    /**
     * Look for a captured reservation matching this request's fingerprint,
     * bound to this idempotency key's attempt nonce and created since the
     * claim (brief v2 §7.4).
     *
     * @param array<string, mixed> $quote
     * @return array<string, mixed>|null reservation row when found
     */
    private function findCaptured(array $quote, GuestDetails $guest, string $clientId, string $idempotencyKey): ?array
    {
        $request = $quote['request'];
        // The claim's creation time bounds the search: captures can only
        // appear after the first attempt started (updated_at moves with
        // takeovers and would hide an older crash's reservation).
        $claim = $this->idempotency->get($clientId, $idempotencyKey);
        $since = gmdate('Y-m-d H:i:s', time() - self::RECOVERY_SKEW);
        if ($claim !== null) {
            $since = gmdate(
                'Y-m-d H:i:s',
                strtotime((string) $claim['created_at']) - self::RECOVERY_SKEW
            );
        }
        $customerId = (int) $this->bridge->getCustomerId($guest->email());
        if ($customerId <= 0) {
            return null;
        }
        $capture = $this->captures->findSince(
            $since,
            $customerId,
            (int) $request['accommodation_id'],
            (string) $request['check_in'],
            (string) $request['check_out'],
            self::attemptNonce($clientId, $idempotencyKey)
        );
        if ($capture === null) {
            return null;
        }
        return $this->adapter->readBack((int) $capture['resa_id'])
            ?? $this->bridge->getResaByReference((string) $capture['alphanum_id']);
    }

    /**
     * Resolve a previous unknown-outcome attempt via the capture table.
     *
     * @param array<string, mixed> $quote
     * @return array{status: int, body: array<string, mixed>}|null
     */
    private function resolveUnknownOutcome(
        array $quote,
        GuestDetails $guest,
        string $clientId,
        string $idempotencyKey,
        string $correlationId
    ): ?array {
        $row = $this->findCaptured($quote, $guest, $clientId, $idempotencyKey);
        if ($row === null) {
            return null;
        }
        return $this->finalizeCreated($row, $quote, $guest, $clientId, $idempotencyKey, $correlationId, 'recovered');
    }

    // ------------------------------------------------------------------
    // Idempotent replay
    // ------------------------------------------------------------------

    /**
     * @param array<string, mixed> $recorded {status, body}
     * @return array{status: int, body: array<string, mixed>}
     */
    private function replay(array $recorded): array
    {
        $status = (int) ($recorded['status'] ?? 200);
        $body = (array) ($recorded['body'] ?? []);
        if ($status >= 400) {
            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Recorded envelope is replayed as data in a JSON-encoded REST error response, never HTML.
            throw new BookingException(
                (string) ($body['code'] ?? 'booking_failed'),
                (string) ($body['message'] ?? 'Recorded failure.'),
                $status,
                $body
            );
            // phpcs:enable
        }
        return ['status' => $status, 'body' => $body];
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    private function canonicalRequest(array $request): array
    {
        return [
            'accommodation_id' => (int) $request['accommodation_id'],
            'check_in' => (string) $request['check_in'],
            'check_out' => (string) $request['check_out'],
            'adults' => (int) $request['adults'],
            'children' => (int) $request['children'],
            'options' => array_values((array) ($request['options'] ?? [])),
            'coupon_code' => (string) ($request['coupon_code'] ?? ''),
            // Booking language (locale): stored on the reservation and used
            // for its emails; '' = the site default language.
            'lang' => (string) ($request['lang'] ?? ''),
        ];
    }

    /**
     * @param array<string, mixed> $snapshot
     * @return array{total: float, deposit: float}
     */
    private function totalsOf(array $snapshot): array
    {
        return [
            'total' => (float) ($snapshot['total'] ?? 0),
            'deposit' => (float) ($snapshot['deposit'] ?? 0),
        ];
    }

    /**
     * @param array<string, mixed> $quote
     */
    private function isExpired(array $quote): bool
    {
        return strtotime((string) $quote['expires_at']) < time();
    }

    /**
     * Named lock per accommodation + dates (brief v2 §9.1, API-vs-API only).
     *
     * @param array<string, mixed> $request
     */
    public static function lockKey(array $request): string
    {
        $material = (int) $request['accommodation_id']
            . '|' . (string) $request['check_in']
            . '|' . (string) $request['check_out'];
        return 'hbook_ai_resa_' . substr(hash('sha256', $material), 0, 40);
    }

    /**
     * Per-(client, key) attempt nonce sent through the loopback body and
     * stored by the capture listener: recovery only ever adopts reservations
     * created by this key's own attempts, never foreign or website bookings.
     */
    public static function attemptNonce(string $clientId, string $idempotencyKey): string
    {
        return substr(hash('sha256', $clientId . '|' . $idempotencyKey), 0, 32);
    }

    private function acquireLock(string $lockKey): bool
    {
        $timeout = max(1, (int) \apply_filters('hbook_ai_lock_timeout', self::LOCK_TIMEOUT));
        $db = $this->db();
        $result = $db->get_var($db->prepare('SELECT GET_LOCK(%s, %d)', $lockKey, $timeout));
        return (int) $result === 1;
    }

    private function releaseLock(string $lockKey): void
    {
        $db = $this->db();
        $db->get_var($db->prepare('SELECT RELEASE_LOCK(%s)', $lockKey));
    }

    /** @return \wpdb */
    private function db()
    {
        return $GLOBALS['wpdb'];
    }

    private function correlationId(): string
    {
        return 'cr_' . bin2hex(random_bytes(8));
    }

    /**
     * Guest data for an existing reservation row (customer record).
     *
     * @param array<string, mixed> $row
     * @return array{email: string, fields: array<string, mixed>}
     */
    private function guestDataFor(array $row): array
    {
        $customer = $this->bridge->getCustomer((int) ($row['customer_id'] ?? 0));
        if ($customer === null) {
            return ['email' => '', 'fields' => []];
        }
        $info = (array) json_decode((string) ($customer['info'] ?? ''), true);
        $email = (string) ($customer['email'] ?? (string) ($info['email'] ?? ''));
        unset($info['email']);
        return ['email' => $email, 'fields' => $info];
    }
}
