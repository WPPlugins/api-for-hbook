<?php
/**
 * Guest-details validation and adapter field mapping (Phase 2).
 *
 * Pure PHP (WordPress-free) so it is unit-testable on the host. Guest details
 * are collected at POST /reservations and validated strictly against HBook's
 * configured customer and additional-booking-info form fields before the
 * loopback adapter sees them (brief v2 §10): unknown fields, markup, wrong
 * types and missing required fields are rejected with stable codes.
 *
 * Field rows mirror HbDataBaseActions::get_details_form_fields() output:
 *   id (string slug like 'first_name'), type, required ('yes'/'no'),
 *   has_choices (0/1), choices ([{id, name}]).
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

namespace HBookAiApi;

final class GuestDetails
{
    // Stable error codes (brief v2 §6). Never renamed; only added to.
    public const INVALID_EMAIL = 'invalid_email';
    public const MISSING_REQUIRED_FIELD = 'missing_required_field';
    public const UNKNOWN_FIELD = 'unknown_field';
    public const INVALID_FIELD_VALUE = 'invalid_field_value';
    public const MALFORMED_GUEST = 'malformed_guest';

    private const MAX_VALUE_LENGTH = 1000;
    private const MAX_TEXTAREA_LENGTH = 5000;
    private const MAX_EMAIL_LENGTH = 200;
    private const ALLOWED_INPUT_KEYS = [
        'email',
        'fields',
        'additional_info',
        'usa_state_iso',
        'canada_province_iso',
    ];

    private string $email;

    /** @var list<string> every configured customer field id (incl. email) */
    private array $customerFieldIds;

    /** @var array<string, true> ids of checkbox-type fields (either map) */
    private array $checkboxIds;

    /** @var array<string, string> non-checkbox field id => value */
    private array $scalarValues;

    /** @var array<string, list<string>> checkbox field id => choice values */
    private array $checkboxValues;

    /** @var array<string, string> usa_state_iso / canada_province_iso */
    private array $regionValues;

    /** @var array<string, true> customer field id lookup */
    private array $customerFieldIndex;

    /**
     * @param list<string> $customerFieldIds
     * @param array<string, true> $checkboxIds
     * @param array<string, string> $scalarValues
     * @param array<string, list<string>> $checkboxValues
     * @param array<string, string> $regionValues
     */
    private function __construct(
        string $email,
        array $customerFieldIds,
        array $checkboxIds,
        array $scalarValues,
        array $checkboxValues,
        array $regionValues
    ) {
        $this->email = $email;
        $this->customerFieldIds = $customerFieldIds;
        $this->customerFieldIndex = array_fill_keys($customerFieldIds, true);
        $this->checkboxIds = $checkboxIds;
        $this->scalarValues = $scalarValues;
        $this->checkboxValues = $checkboxValues;
        $this->regionValues = $regionValues;
    }

    /**
     * Validate guest input against the configured field schema.
     *
     * @param array<string, mixed> $input {email, fields?, additional_info?,
     *        usa_state_iso?, canada_province_iso?}
     * @param list<array<string, mixed>> $customerFields
     * @param list<array<string, mixed>> $bookingFields
     * @return array{0: self|null, 1: list<string>} details (null on errors)
     *         and stable error codes
     */
    public static function fromInput(array $input, array $customerFields, array $bookingFields): array
    {
        $errors = [];

        foreach (array_keys($input) as $key) {
            if (!in_array($key, self::ALLOWED_INPUT_KEYS, true)) {
                $errors[] = self::MALFORMED_GUEST;
            }
        }
        if (isset($input['fields']) && !is_array($input['fields'])) {
            $errors[] = self::MALFORMED_GUEST;
        }
        if (isset($input['additional_info']) && !is_array($input['additional_info'])) {
            $errors[] = self::MALFORMED_GUEST;
        }
        if ($errors) {
            return [null, array_values(array_unique($errors))];
        }

        $email = '';
        if (isset($input['email'])) {
            if (is_string($input['email'])) {
                $email = trim($input['email']);
            }
            if (!self::isEmail($email)) {
                $errors[] = self::INVALID_EMAIL;
            }
        } else {
            $errors[] = self::INVALID_EMAIL;
        }

        $customerById = [];
        $customerFieldIds = [];
        $checkboxIds = [];
        foreach ($customerFields as $field) {
            $id = (string) $field['id'];
            $customerById[$id] = $field;
            $customerFieldIds[] = $id;
            if ((string) ($field['type'] ?? '') === 'checkbox') {
                $checkboxIds[$id] = true;
            }
        }
        $bookingById = [];
        foreach ($bookingFields as $field) {
            $id = (string) $field['id'];
            $bookingById[$id] = $field;
            if ((string) ($field['type'] ?? '') === 'checkbox') {
                $checkboxIds[$id] = true;
            }
        }

        [$scalarValues, $checkboxValues, $fieldErrors] = self::validateFieldMap(
            (array) ($input['fields'] ?? []),
            $customerById,
            $email
        );
        $errors = array_merge($errors, $fieldErrors);

        [$bookingValues, $bookingCheckboxes, $bookingErrors] = self::validateFieldMap(
            (array) ($input['additional_info'] ?? []),
            $bookingById,
            null
        );
        $errors = array_merge($errors, $bookingErrors);
        $scalarValues = array_merge($scalarValues, $bookingValues);
        $checkboxValues = array_merge($checkboxValues, $bookingCheckboxes);

        // Country sub-region selects (rendered outside the field list by
        // HBook; docs/phase-0/02 §2.1).
        $regionValues = [];
        $countryIso = isset($scalarValues['country_iso']) ? $scalarValues['country_iso'] : '';
        foreach (['usa_state_iso' => 'US', 'canada_province_iso' => 'CA'] as $key => $country) {
            if (!isset($input[$key])) {
                continue;
            }
            $value = $input[$key];
            if (
                $countryIso !== $country
                || !is_string($value)
                || !preg_match('/^[A-Z]{2}$/', $value)
            ) {
                $errors[] = self::INVALID_FIELD_VALUE;
                continue;
            }
            $regionValues[$key] = $value;
        }

        if ($errors) {
            return [null, array_values(array_unique($errors))];
        }

        return [
            new self($email, $customerFieldIds, $checkboxIds, $scalarValues, $checkboxValues, $regionValues),
            [],
        ];
    }

    public function email(): string
    {
        return $this->email;
    }

    /**
     * $_POST-shaped guest fields for the loopback adapter: every customer
     * field is sent (empty when absent — the handler reads several unguarded,
     * docs/phase-0/02 §2.3), booking-info fields only when given (those reads
     * are isset-guarded). Checkbox fields post as arrays (the handler
     * implode()s them).
     *
     * @return array<string, string|list<string>>
     */
    public function postFields(): array
    {
        $post = [];
        foreach ($this->customerFieldIds as $id) {
            if ($id === 'email') {
                // Doubles as the customer upsert key (hb_email).
                $post['hb_email'] = $this->email;
                continue;
            }
            if (isset($this->checkboxIds[$id])) {
                if (isset($this->checkboxValues[$id])) {
                    $post['hb_' . $id] = $this->checkboxValues[$id];
                }
                continue;
            }
            $post['hb_' . $id] = $this->scalarValues[$id] ?? '';
        }
        foreach ($this->scalarValues as $id => $value) {
            // Additional booking info fields (ids outside the customer map).
            if (!isset($this->customerFieldIndex[$id])) {
                $post['hb_' . $id] = $value;
            }
        }
        foreach ($this->checkboxValues as $id => $values) {
            if (!isset($this->customerFieldIndex[$id])) {
                $post['hb_' . $id] = $values;
            }
        }
        foreach ($this->regionValues as $key => $value) {
            $post['hb_' . $key] = $value;
        }
        return $post;
    }

    /**
     * Authorized guest data for presentation (GET /reservations).
     *
     * @return array{email: string, fields: array<string, string>}
     */
    public function guestData(): array
    {
        $fields = [];
        foreach ($this->scalarValues as $id => $value) {
            if ($id !== 'email' && isset($this->customerFieldIndex[$id])) {
                $fields[$id] = $value;
            }
        }
        foreach ($this->checkboxValues as $id => $values) {
            if (isset($this->customerFieldIndex[$id])) {
                $fields[$id] = implode(', ', $values);
            }
        }
        ksort($fields);
        return ['email' => $this->email, 'fields' => $fields];
    }

    /**
     * Canonical, key-order-independent data for idempotency fingerprints.
     *
     * @return array<string, mixed>
     */
    public function fingerprintData(): array
    {
        $customer = ['email' => $this->email];
        $booking = [];
        $checkbox = [];
        foreach ($this->scalarValues as $id => $value) {
            if ($id === 'email') {
                continue;
            }
            if (in_array($id, $this->customerFieldIds, true)) {
                $customer[$id] = $value;
            } else {
                $booking[$id] = $value;
            }
        }
        foreach ($this->checkboxValues as $id => $values) {
            if (isset($this->customerFieldIndex[$id])) {
                $checkbox[$id] = $values;
            } else {
                $booking[$id] = implode(', ', $values);
            }
        }
        $data = [
            'customer' => $customer,
            'booking' => $booking,
            'checkbox' => $checkbox,
            'regions' => $this->regionValues,
        ];
        foreach ($data as $key => $map) {
            ksort($data[$key]);
        }
        return $data;
    }

    /**
     * @param array<string, mixed> $values
     * @param array<string, array<string, mixed>> $fieldsById
     * @return array{0: array<string, string>, 1: array<string, list<string>>, 2: list<string>}
     */
    private static function validateFieldMap(array $values, array $fieldsById, ?string $email): array
    {
        $errors = [];
        $scalarValues = [];
        $checkboxValues = [];

        foreach ($values as $id => $value) {
            $id = (string) $id;
            if ($id === 'email') {
                // Allowed only as a duplicate of the top-level email.
                if ($email === null || !is_string($value) || $value !== $email) {
                    $errors[] = self::INVALID_FIELD_VALUE;
                }
                continue;
            }
            if (!isset($fieldsById[$id])) {
                $errors[] = self::UNKNOWN_FIELD;
                continue;
            }
            $field = $fieldsById[$id];
            if ((string) ($field['type'] ?? '') === 'checkbox') {
                $items = is_array($value) ? $value : [$value];
                $names = [];
                foreach ($items as $item) {
                    $clean = self::validateScalar($item, $field);
                    if ($clean === null) {
                        $errors[] = self::INVALID_FIELD_VALUE;
                        continue 2;
                    }
                    $names[] = $clean;
                }
                $checkboxValues[$id] = $names;
                continue;
            }
            $clean = self::validateScalar($value, $field);
            if ($clean === null) {
                $errors[] = self::INVALID_FIELD_VALUE;
                continue;
            }
            $scalarValues[$id] = $clean;
        }

        // Required fields must be present and non-empty.
        foreach ($fieldsById as $id => $field) {
            if ((string) ($field['required'] ?? 'no') !== 'yes') {
                continue;
            }
            if ($id === 'email' && $email !== null) {
                // Validated as the top-level email.
                continue;
            }
            $present = isset($checkboxValues[$id])
                ? $checkboxValues[$id] !== []
                : trim((string) ($scalarValues[$id] ?? '')) !== '';
            if (!$present) {
                $errors[] = self::MISSING_REQUIRED_FIELD;
            }
        }

        return [$scalarValues, $checkboxValues, $errors];
    }

    /**
     * Validate one field value; returns the cleaned value or null when invalid.
     *
     * @param mixed $value
     * @param array<string, mixed> $field
     */
    private static function validateScalar($value, array $field): ?string
    {
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            return null;
        }
        $value = (string) $value;
        if ($value === '') {
            return '';
        }
        // Reject markup and control characters outright: HBook strips tags
        // but the REST layer is the gate (brief v2 §10). wp_strip_all_tags()
        // trims, so compare against the trimmed form.
        if (trim($value) !== wp_strip_all_tags($value) || preg_match('/[\x00-\x1F\x7F]/', $value)) {
            return null;
        }
        $type = (string) ($field['type'] ?? '');
        $max = $type === 'textarea' ? self::MAX_TEXTAREA_LENGTH : self::MAX_VALUE_LENGTH;
        if (strlen($value) > $max) {
            return null;
        }
        if ($type === 'country_select' && !preg_match('/^[A-Z]{2}$/', $value)) {
            return null;
        }
        if ($type === 'number' && !is_numeric($value)) {
            return null;
        }
        if (!empty($field['has_choices'])) {
            $names = [];
            foreach ((array) ($field['choices'] ?? []) as $choice) {
                $names[] = (string) ($choice['name'] ?? '');
            }
            if (!in_array($value, $names, true)) {
                return null;
            }
        }
        return $value;
    }

    private static function isEmail(string $email): bool
    {
        return $email !== ''
            && strlen($email) <= self::MAX_EMAIL_LENGTH
            && (bool) preg_match('/^[^@\s]+@[^@\s.]+(\.[^@\s.]+)+$/', $email);
    }
}
