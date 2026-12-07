<?php
/**
 * Booking flow error with a stable machine-readable code.
 *
 * Thrown by the quote/booking services; the REST layer maps it onto the
 * documented error envelope ({code, message, data:{status, details[]}}) and
 * merges payload() into the error data (e.g. price-drift totals).
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

namespace HBookAiApi;

final class BookingException extends \RuntimeException
{
    private string $errorCode;
    private int $httpStatus;

    /** @var array<string, mixed> */
    private array $payload;

    /**
     * @param array<string, mixed> $payload extra data merged into the error
     */
    public function __construct(string $errorCode, string $message, int $httpStatus, array $payload = [])
    {
        parent::__construct($message);
        $this->errorCode = $errorCode;
        $this->httpStatus = $httpStatus;
        $this->payload = $payload;
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }

    public function httpStatus(): int
    {
        return $this->httpStatus;
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        return $this->payload;
    }
}
