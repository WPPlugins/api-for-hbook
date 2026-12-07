<?php
/**
 * Option/choice presentation for GET /accommodations/{id} (Phase 2 follow-up:
 * option/choice-id discovery).
 *
 * Pure PHP (WordPress-free). Clients cannot send valid {option_id, quantity}
 * or {option_id, choice_id} entries to /price, /quotes or /reservations
 * without learning the configured extras first — this maps HBook's
 * get_options_with_choices() rows onto a stable, typed shape. The amounts are
 * the configured unit prices; authoritative computed totals always come from
 * /price or create_quote.
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

namespace HBookAiApi;

final class OptionsPresenter
{
    /**
     * @param list<array<string, mixed>> $optionRows get_options_with_choices() rows
     * @return list<array<string, mixed>> stable option payloads
     */
    public static function present(array $optionRows): array
    {
        $options = [];
        foreach ($optionRows as $row) {
            $choices = [];
            foreach ((array) ($row['choices'] ?? []) as $choice) {
                $choices[] = [
                    'id' => (int) ($choice['id'] ?? 0),
                    'name' => (string) ($choice['name'] ?? ''),
                    'amount' => (float) ($choice['amount'] ?? 0),
                    'amount_children' => (float) ($choice['amount_children'] ?? 0),
                ];
            }
            $options[] = [
                'id' => (int) ($row['id'] ?? 0),
                'name' => (string) ($row['name'] ?? ''),
                'choice_type' => (string) ($row['choice_type'] ?? ''),
                'apply_to_type' => (string) ($row['apply_to_type'] ?? ''),
                'link' => (string) ($row['link'] ?? ''),
                'amount' => (float) ($row['amount'] ?? 0),
                'amount_children' => (float) ($row['amount_children'] ?? 0),
                'quantity_max' => (int) ($row['quantity_max'] ?? 0),
                'quantity_max_child' => (int) ($row['quantity_max_child'] ?? 0),
                'choices' => $choices,
            ];
        }
        return $options;
    }
}
