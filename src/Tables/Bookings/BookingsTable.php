<?php

declare(strict_types=1);

namespace Brix\Tax\Tables\Bookings;

use Brix\Tax\Helper\CSVEntityTable;

final class BookingsTable extends CSVEntityTable
{
    public const FILE_NAME = 'buchung_ausgangsrechnungen.csv';

    public const INBOUND_FILE_NAME = 'buchung_eingangsrechnungen.csv';

    public function __construct(string $filePath, private bool $inbound = false)
    {
        parent::__construct(BookingEntity::class, $filePath);
        $this->addKeyDefinition(['bookingId']);
        $ids = [];
        foreach ($this->getData() as $row) {
            $amountCents = self::parseAmountCents($row->amount);
            if ($row->bookingId === '' || isset($ids[$row->bookingId])
                || $row->invoiceNumber === '' || $amountCents === 0
                || ($this->inbound && $row->invoiceFile === '')
                || !in_array($row->origin, [BookingEntity::AUTOMATIC, BookingEntity::MANUAL], true)
                || ($row->paymentId === '') === ($row->internalAccount === '')
                || ($row->internalAccount !== '' && !in_array(
                    $row->internalAccount, [
                        BookingEntity::ROUNDING, BookingEntity::BAD_DEBT, BookingEntity::PAYMENT_DIFFERENCE,
                    ], true,
                ))
                || ($row->origin === BookingEntity::AUTOMATIC && $row->internalAccount !== '')) {
                throw new \RuntimeException("Invalid booking '{$row->bookingId}' in '$filePath'");
            }
            $row->amount = self::formatAmount($amountCents);
            $ids[$row->bookingId] = true;
        }
    }

    /** Geldbeträge in EUR-Cent; keine Float-Arithmetik bei Buchungen. */
    public static function cents(float $amount): int
    {
        return (int) round($amount * 100);
    }

    /** EUR-Dezimalbetrag ohne Rundung in Integer-Cent umwandeln. */
    public static function parseAmountCents(mixed $amount): int
    {
        if (is_float($amount)) {
            if (!is_finite($amount) || round($amount, 2) !== $amount) {
                throw new \InvalidArgumentException('Booking amount must have at most two decimal places');
            }
            $amount = sprintf('%.2F', $amount);
        } elseif (is_int($amount)) {
            $amount = (string) $amount;
        }
        if (!is_string($amount) || !preg_match('/^(-?)([0-9]+)(?:\.([0-9]{1,2}))?$/D', $amount, $parts)) {
            throw new \InvalidArgumentException('Booking amount must be a signed EUR decimal with at most two decimal places');
        }

        $digits = ltrim($parts[2] . str_pad($parts[3] ?? '', 2, '0'), '0');
        $limit = (string) PHP_INT_MAX;
        if (strlen($digits) > strlen($limit)
            || (strlen($digits) === strlen($limit) && strcmp($digits, $limit) > 0)) {
            throw new \InvalidArgumentException('Booking amount exceeds integer-cent range');
        }
        return ($parts[1] === '-' ? -1 : 1) * (int) $digits;
    }

    /** Integer-Cent ohne Float-Arithmetik als EUR-Dezimalstring formatieren. */
    public static function formatAmount(int $cents): string
    {
        return ($cents < 0 ? '-' : '') . abs(intdiv($cents, 100))
            . '.' . str_pad((string) abs($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    /** @return list<BookingEntity> */
    public function forInvoice(string $invoiceNumber): array
    {
        return array_values(array_filter(
            $this->getData(),
            fn (BookingEntity $row): bool => ($this->inbound ? $row->invoiceFile : $row->invoiceNumber) === $invoiceNumber,
        ));
    }

    public function invoiceCents(string $invoiceNumber): int
    {
        return array_sum(array_map(
            static fn (BookingEntity $row): int => self::parseAmountCents($row->amount),
            $this->forInvoice($invoiceNumber),
        ));
    }

    public function paymentCents(string $paymentId): int
    {
        if ($paymentId === '') {
            return 0;
        }
        return array_sum(array_map(
            static fn (BookingEntity $row): int => self::parseAmountCents($row->amount),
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
