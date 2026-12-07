<?php
/**
 * Availability service: the API-side composition of website bookability.
 *
 * Website semantics (docs/phase-0/04, brief v2 §5.1): the guest search keeps
 * accommodations that pass occupancy + inventory
 * (HbDataBaseActions::get_available_accom_per_people_dates), then
 * bookability rules, then require a successful price computation during
 * rendering. This service mirrors exactly that pipeline:
 *
 *   available = occupancy+inventory AND bookable AND priceable
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

namespace HBookAiApi;

use RuntimeException;

final class AvailabilityService
{
    private HBookBridge $bridge;

    public function __construct(HBookBridge $bridge)
    {
        $this->bridge = $bridge;
    }

    /**
     * @param array{check_in: string, check_out: string, adults: int,
     *        children: int, locale?: string} $search
     * @return array<string, mixed> structured availability result
     */
    public function search(array $search): array
    {
        $checkIn = $search['check_in'];
        $checkOut = $search['check_out'];
        $adults = $search['adults'];
        $children = $search['children'];
        $locale = isset($search['locale']) ? (string) $search['locale'] : null;

        $evaluator = new BookabilityRules(
            fn (string $date) => $this->bridge->getSeason($date)
        );

        $candidates = $this->bridge->getAvailableAccomPerPeopleDates(
            $adults,
            $children,
            $checkIn,
            $checkOut
        );

        $results = [];
        foreach ($candidates as $accomId) {
            $bookable = $evaluator->isBookable(
                $this->bridge->getBookabilityMeta($accomId),
                $this->bridge->getBookingRules($accomId),
                $checkIn,
                $checkOut
            );
            if (!$bookable) {
                $results[] = $this->resultRow($accomId, false, 'booking_rule', '', $locale);
                continue;
            }
            try {
                $price = $this->bridge->getAccomPrice($accomId, $checkIn, $checkOut, $adults, $children);
            } catch (RuntimeException $error) {
                $results[] = $this->resultRow($accomId, false, 'unpriceable', $error->getMessage(), $locale);
                continue;
            }
            if (empty($price['success'])) {
                $results[] = $this->resultRow(
                    $accomId,
                    false,
                    'unpriceable',
                    (string) ($price['error'] ?? ''),
                    $locale
                );
                continue;
            }
            $row = $this->resultRow($accomId, true, '', '', $locale);
            $row['price'] = [
                'accommodation_subtotal' => (float) $price['prices']['accom_total'],
                'currency' => $this->bridge->getCurrency(),
                'complete_quote_required' => true,
            ];
            $results[] = $row;
        }

        return [
            'check_in' => $checkIn,
            'check_out' => $checkOut,
            'adults' => $adults,
            'children' => $children,
            'results' => $results,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function resultRow(
        int $accomId,
        bool $available,
        string $reason = '',
        string $message = '',
        ?string $locale = null
    ): array {
        $accommodation = $this->bridge->getAccommodation($accomId, $locale);
        return [
            'accommodation_id' => $accomId,
            'title' => $accommodation['title'] ?? '',
            'available' => $available,
            'unavailable_reason' => $available ? null : $reason,
            'message' => $message !== '' ? $message : null,
        ];
    }
}
