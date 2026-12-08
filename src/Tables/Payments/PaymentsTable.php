<?php

namespace Brix\Tax\Tables\Payments;

use Brix\Tax\Helper\CSVEntityTable;
use Brix\Tax\Tables\Bookings\BookingsTable;

class PaymentsTable extends CSVEntityTable
{

    public function __construct(string $classString, ?string $filePath = null, private ?BookingsTable $otherBookings = null)
    {
        parent::__construct($classString, $filePath);
    }

    /** Summe beider Buchungstabellen in vorzeichenbehafteten Bank-Cent. */
    public function assignedCents(BookingsTable $bookings, string $paymentId): int
    {
        return $bookings->paymentCents($paymentId) + ($this->otherBookings?->paymentCents($paymentId) ?? 0);
    }

    public function assignments(BookingsTable $bookings, string $paymentId): array
    {
        return [
            ...$bookings->query(['paymentId' => $paymentId]),
            ...($this->otherBookings?->query(['paymentId' => $paymentId]) ?? []),
        ];
    }

    /**
     * Verfügbare EUR-Zahlungen inklusive Teilzuordnungen und Rückzahlungen.
     * Legacy-Zuordnungen zu Eingangsrechnungen bleiben reserviert.
     *
     * @return list<array{payment: PaymentsEntity, assignedCents: int, remainingCents: int}>
     * @see BookingsTable::paymentCents()
     * @example $payments->getUnassignedPayments($bookings)
     */
    public function getUnassignedPayments(BookingsTable $bookings): array
    {
        $result = [];
        foreach ($this->getGenerator() as $payment) {
            if ($payment->currency !== 'EUR' || $payment->paymentId === null
                || $payment->paymentId === '') {
                continue;
            }
            $total = BookingsTable::cents($payment->amount);
            $assigned = $this->assignedCents($bookings, $payment->paymentId);
            foreach ($this->assignments($bookings, $payment->paymentId) as $row) {
                if ((BookingsTable::parseAmountCents($row->amount) > 0) !== ($total > 0)) {
                    throw new \RuntimeException("Invalid booking direction for payment '{$payment->paymentId}'");
                }
            }
            if ($assigned < min(0, $total) || $assigned > max(0, $total)
                || ($payment->invoiceFile !== '' && $assigned !== 0)) {
                throw new \RuntimeException("Conflicting booking balance for payment '{$payment->paymentId}'");
            }
            if ($payment->invoiceFile !== '') {
                continue;
            }
            $remaining = $total - $assigned;
            if (($total > 0 && $remaining > 0) || ($total < 0 && $remaining < 0)) {
                $result[] = [
                    'payment' => $payment,
                    'assignedCents' => $assigned,
                    'remainingCents' => $remaining,
                ];
            }
        }
        return $result;
    }

    public function getNextId(string $date)
    {
        $rand = strtoupper(phore_random_str(5));
        $year = date("Y", strtotime($date));
        $key =  "P-$rand-$year";
        if ($this->select(["paymentId" => $key]) !== null) {
            return $this->getNextId($date);
        }
        return $key;

    }

    public function addPayment(PaymentsEntity $payment) {
        $orig = $this->select(["date" => $payment->date, "amount" => $payment->amount, "currency" => $payment->currency, "references"=>$payment->references]);
        if ($orig !== null) {
            return;
        }
        $payment->paymentId = $this->getNextId($payment->date);
        $this->addObject($payment);
        $this->sort("date", "desc");
        $this->save();
    }

}
