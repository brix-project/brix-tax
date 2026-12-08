<?php

namespace Brix\Tax\Tables\Payments;

use Brix\Tax\Helper\CSVEntityTable;
use Brix\Tax\Tables\Bookings\BookingsTable;

class PaymentsTable extends CSVEntityTable
{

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
            $assigned = $bookings->paymentCents($payment->paymentId);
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
