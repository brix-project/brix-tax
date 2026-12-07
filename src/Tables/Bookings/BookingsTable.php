<?php

declare(strict_types=1);

namespace Brix\Tax\Tables\Bookings;

use Brix\Tax\Helper\CSVEntityTable;

final class BookingsTable extends CSVEntityTable
{
    public const FILE_NAME = 'buchung_ausgangsrechnungen.csv';

    public function __construct(string $filePath)
    {
        parent::__construct(BookingEntity::class, $filePath);
        $this->addKeyDefinition(['bookingId']);
        $ids = [];
        foreach ($this->getData() as $row) {
            if ($row->bookingId === '' || isset($ids[$row->bookingId])
                || $row->invoiceNumber === '' || $row->amountCents === 0
                || !in_array($row->origin, [BookingEntity::AUTOMATIC, BookingEntity::MANUAL], true)
                || ($row->paymentId === '') === ($row->internalAccount === '')
                || ($row->internalAccount !== '' && !in_array(
                    $row->internalAccount, [BookingEntity::ROUNDING, BookingEntity::BAD_DEBT], true,
                ))
                || ($row->origin === BookingEntity::AUTOMATIC && $row->internalAccount !== '')) {
                throw new \RuntimeException("Invalid booking '{$row->bookingId}' in '$filePath'");
            }
            $ids[$row->bookingId] = true;
        }
    }

    /** Geldbeträge in EUR-Cent; keine Float-Arithmetik bei Buchungen. */
    public static function cents(float $amount): int
    {
        return (int) round($amount * 100);
    }

    /** @return list<BookingEntity> */
    public function forInvoice(string $invoiceNumber): array
    {
        return array_values(array_filter(
            $this->getData(),
            static fn (BookingEntity $row): bool => $row->invoiceNumber === $invoiceNumber,
        ));
    }

    public function invoiceCents(string $invoiceNumber): int
    {
        return array_sum(array_map(
            static fn (BookingEntity $row): int => $row->amountCents,
            $this->forInvoice($invoiceNumber),
        ));
    }

    public function paymentCents(string $paymentId): int
    {
        if ($paymentId === '') {
            return 0;
        }
        return array_sum(array_map(
            static fn (BookingEntity $row): int => $row->amountCents,
            array_filter(
                $this->getData(),
                static fn (BookingEntity $row): bool => $row->paymentId === $paymentId,
            ),
        ));
    }

    public function removeAutomatic(): void
    {
        foreach ($this->getData() as $row) {
            if ($row->origin === BookingEntity::AUTOMATIC) {
                $this->removeObject($row);
            }
        }
    }
}
