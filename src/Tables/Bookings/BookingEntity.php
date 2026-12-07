<?php

declare(strict_types=1);

namespace Brix\Tax\Tables\Bookings;

final class BookingEntity
{
    public const AUTOMATIC = 'automatic';
    public const MANUAL = 'manual';
    public const ROUNDING = 'ROUNDING';
    public const BAD_DEBT = 'BAD_DEBT';

    public function __construct(
        public string $bookingId,
        public string $invoiceNumber,
        public string $paymentId = '',
        public string $internalAccount = '',
        public int $amountCents = 0,
        public string $bookingDate = '',
        public string $origin = self::MANUAL,
        public string $comment = '',
    ) {
    }
}
