<?php

declare(strict_types=1);

namespace Brix\Tax\Manager;

use Brix\Tax\Tables\Bookings\BookingEntity;
use Brix\Tax\Tables\Bookings\BookingsTable;
use Brix\Tax\Tables\Payments\PaymentsEntity;
use Phore\AiHarness\ToolType\AiToolSet;
use Phore\AiHarness\ToolType\CallbackTool;

final class BookingToolSet implements AiToolSet
{
    private array $tools;
    private array $proposal = [];
    private bool $allowBadDebt = false;

    public function __construct(
        private ReceivableBookingsManager $manager,
        private string $invoiceNumber,
    ) {
        $this->tools = [
            new CallbackTool(
                [$this, 'getDocument'], 'get_document',
                'Return current invoice details and signed amounts in EUR (decimal point, two fractional digits).',
            ),
            new CallbackTool(
                [$this, 'searchPayments'], 'search_payments',
                'Search EUR bank transactions by ISO date range, PCRE expressions, exact amount and available balance. '
                . 'Use empty dates, patternsJson="[]", amount=0 for no corresponding filter. '
                . 'matchAll selects AND vs OR. openOnly includes partially assigned payments. '
                . 'Use offset=0 initially and follow nextOffset.',
            ),
            new CallbackTool(
                [$this, 'getPayment'], 'get_payment',
                'Look up one exact payment ID including its available amount and assignments.',
            ),
            new CallbackTool(
                [$this, 'getBookings'], 'get_bookings',
                'List the current confirmed bookings of this invoice.',
            ),
            new CallbackTool(
                [$this, 'getInternalAccounts'], 'get_internal_accounts',
                'List permitted internal accounts; BAD_DEBT needs explicit operator authorization.',
            ),
            new CallbackTool(
                [$this, 'setBookingProposal'], 'set_booking_proposal',
                'Replace the entire unsaved proposal with a JSON array of objects. '
                . 'Each row has paymentId or internalAccount (other field empty), amount '
                . '(signed EUR decimal, at most two fractional digits), and comment (required for internal accounts). '
                . 'Use [] if no reliable match. This tool NEVER commits or changes files.',
            ),
        ];
    }

    public function getTools(): array
    {
        return $this->tools;
    }

    public function beginTurn(bool $allowBadDebt): void
    {
        $this->proposal = [];
        $this->allowBadDebt = $allowBadDebt;
    }

    public function proposal(): array
    {
        return $this->proposal;
    }

    public function allowsBadDebt(): bool
    {
        return $this->allowBadDebt;
    }

    public function getDocument(): string
    {
        $meta = $this->manager->document($this->invoiceNumber);
        $balance = $this->manager->balance($meta, $this->manager->bookings());
        return $this->json([
            'invoiceNumber' => $meta->invoiceNumber,
            'customerNumber' => $meta->customerNumber,
            'recipient' => $meta->recipientName,
            'invoiceDate' => $meta->invoiceDate,
            'dueDate' => $meta->invoiceDueDate,
            'balance' => [
                'total' => BookingsTable::formatAmount($balance['totalCents']),
                'bank' => BookingsTable::formatAmount($balance['bankCents']),
                'internal' => BookingsTable::formatAmount($balance['internalCents']),
                'settled' => BookingsTable::formatAmount($balance['settledCents']),
                'remaining' => BookingsTable::formatAmount($balance['remainingCents']),
                'lastPaymentDate' => $balance['lastPaymentDate'],
                'status' => $balance['status'],
            ],
        ]);
    }

    public function getBookings(): string
    {
        return $this->json($this->manager->bookings()->forInvoice($this->invoiceNumber));
    }

    public function getInternalAccounts(): string
    {
        return $this->json([
            BookingEntity::ROUNDING => 'Minor rounding differences; reason required.',
            BookingEntity::PAYMENT_DIFFERENCE => 'Application-generated preview only; do not propose this account yourself.',
            BookingEntity::BAD_DEBT => $this->allowBadDebt
                ? 'Explicitly authorized for this turn; reason required.'
                : 'Not authorized. Do not propose this account.',
        ]);
    }

    /**
     * @param string $fromDate Inclusive ISO date (YYYY-MM-DD) or empty.
     * @param string $toDate Inclusive ISO date (YYYY-MM-DD) or empty.
     * @param string $patternsJson JSON array of PHP PCRE expressions with delimiters.
     * @param bool $matchAll Require all expressions instead of any expression.
     * @param bool $openOnly Only transactions with unassigned amounts.
     * @param float $amount Exact original amount in EUR; zero disables filter.
     * @param int $offset Zero-based result offset.
     */
    public function searchPayments(
        string $fromDate,
        string $toDate,
        string $patternsJson,
        bool $matchAll,
        bool $openOnly,
        float $amount,
        int $offset,
    ): string {
        $amountCents = BookingsTable::parseAmountCents($amount);
        try {
            $patterns = json_decode($patternsJson, true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw new \Phore\AiHarness\ToolType\RecoverableToolException(
                'No search performed. Retry with patternsJson as a valid JSON array string of PCRE expressions; escape control characters and backslashes as required by JSON.',
                previous: $error,
            );
        }
        if (!is_array($patterns) || !array_is_list($patterns) || count($patterns) > 20) {
            throw new \InvalidArgumentException('patternsJson must be an array of up to 20 PCRE expressions');
        }
        foreach ($patterns as $index => $pattern) {
            if (!is_string($pattern) || @preg_match($pattern, '') === false) {
                throw new \Phore\AiHarness\ToolType\RecoverableToolException(
                    "No search performed. Retry with patternsJson[$index] (zero-based) as a valid PHP PCRE string with delimiters, for example /invoice/i.",
                );
            }
        }
        $from = $this->parseDateFilter($fromDate);
        $to = $this->parseDateFilter($toDate);
        if ($offset < 0 || ($from !== '' && $to !== '' && $from > $to)) {
            throw new \InvalidArgumentException('Invalid date range or result offset');
        }

        $payments = $this->manager->payments();
        $bookings = $this->manager->bookings();
        $candidates = $openOnly
            ? array_column($payments->getUnassignedPayments($bookings), 'payment')
            : $payments->getData();
        $matches = [];
        foreach ($candidates as $payment) {
            if ($payment->currency !== 'EUR') {
                continue;
            }
            $timestamp = strtotime($payment->date);
            if ($timestamp === false) {
                continue;
            }
            $date = date('Y-m-d', $timestamp);
            if (($from !== '' && $date < $from) || ($to !== '' && $date > $to)
                || ($amountCents !== 0 && BookingsTable::cents($payment->amount) !== $amountCents)) {
                continue;
            }
            $text = $payment->partnerName . "\n" . $payment->references;
            $matched = 0;
            foreach ($patterns as $pattern) {
                $result = preg_match($pattern, $text);
                if ($result === false) {
                    throw new \InvalidArgumentException('PCRE expression failed on payment search data');
                }
                $matched += $result;
            }
            if ($patterns !== [] && ($matchAll ? $matched !== count($patterns) : $matched === 0)) {
                continue;
            }
            $matches[] = $this->paymentInfo($payment, $bookings, $payments);
        }
        $limit = 50;
        return $this->json([
            'matches' => array_slice($matches, $offset, $limit),
            'totalMatches' => count($matches),
            'nextOffset' => $offset + $limit < count($matches) ? $offset + $limit : null,
        ]);
    }

    public function getPayment(string $paymentId): string
    {
        $bookings = $this->manager->bookings();
        $payments = $this->manager->payments();
        foreach ($payments->getGenerator() as $payment) {
            if ($payment->paymentId === $paymentId && $payment->currency === 'EUR') {
                return $this->json([
                    ...$this->paymentInfo($payment, $bookings, $payments),
                    'bookings' => $payments->assignments($bookings, $paymentId),
                ]);
            }
        }
        throw new \InvalidArgumentException("EUR payment '$paymentId' not found");
    }

    public function setBookingProposal(string $proposalJson): string
    {
        $this->proposal = [];
        $rows = json_decode($proposalJson, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($rows) || !array_is_list($rows)) {
            throw new \InvalidArgumentException('Booking proposal must be a JSON array');
        }
        foreach ($rows as $row) {
            if (is_array($row) && ($row['internalAccount'] ?? '') === BookingEntity::PAYMENT_DIFFERENCE) {
                throw new \InvalidArgumentException('PAYMENT_DIFFERENCE is calculated by the application, not the AI');
            }
        }
        $validated = $this->manager->validateManualProposal(
            $this->invoiceNumber, $rows, $this->allowBadDebt,
        );
        $this->proposal = $rows;
        return $this->json([
            'status' => 'preview_only',
            'rows' => $validated,
        ]);
    }

    private function paymentInfo(PaymentsEntity $payment, BookingsTable $bookings, \Brix\Tax\Tables\Payments\PaymentsTable $payments): array
    {
        $total = BookingsTable::cents($payment->amount);
        $assigned = $payment->invoiceFile !== ''
            ? $total : $payments->assignedCents($bookings, (string) $payment->paymentId);
        return [
            'paymentId' => $payment->paymentId,
            'date' => $payment->date,
            'partner' => $payment->partnerName,
            'references' => $payment->references,
            'amount' => BookingsTable::formatAmount($total),
            'assigned' => BookingsTable::formatAmount($assigned),
            'remaining' => BookingsTable::formatAmount($total - $assigned),
            'legacyAssigned' => $payment->invoiceFile !== '',
        ];
    }

    private function parseDateFilter(string $date): string
    {
        if ($date === '') {
            return '';
        }
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
            throw new \InvalidArgumentException("Invalid ISO date filter '$date'");
        }
        return $date;
    }

    private function json(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
