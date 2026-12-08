<?php

declare(strict_types=1);

namespace Brix\Tax\Manager;

use Brix\Tax\Tables\Bookings\BookingEntity;
use Brix\Tax\Tables\Bookings\BookingsTable;
use Brix\Tax\Tables\Payments\PaymentsEntity;
use Brix\Tax\Tables\Payments\PaymentsTable;
use Brix\Tax\Type\T_TaxMeta;
use Phore\FileSystem\PhoreDirectory;

/**
 * Gemeinsame Zahlungszuordnung für EUR-Rechnungen, unabhängig vom Steuerjournal.
 */
final class ReceivableBookingsManager
{
    public function __construct(
        private PhoreDirectory $documentsDir,
        private string $paymentsPath,
        private string $bookingsPath,
        private string $direction = 'outbound',
    ) {
        if (!in_array($direction, ['inbound', 'outbound'], true)) {
            throw new \InvalidArgumentException("Invalid booking direction '$direction'");
        }
    }

    public function forDirection(string $direction): self
    {
        return new self($this->documentsDir, $this->paymentsPath, $this->bookingsPath, $direction);
    }

    private function documentKey(T_TaxMeta $meta): string
    {
        return $this->direction === 'inbound' ? (string) $meta->file : (string) $meta->invoiceNumber;
    }

    private function invoiceBankCents(T_TaxMeta $meta): int
    {
        return BookingsTable::cents($meta->invoiceTotal) * ($this->direction === 'inbound' ? -1 : 1);
    }

    private function inboundPath(): string
    {
        return dirname($this->bookingsPath) . '/' . BookingsTable::INBOUND_FILE_NAME;
    }

    /** @return array<string, T_TaxMeta> */
    public function documents(): array
    {
        $documents = [];
        foreach ($this->documentsDir->genWalk('*.tax.yml', true) as $file) {
            $meta = phore_file($file)->get_yaml(T_TaxMeta::class);
            if ($meta->direction !== $this->direction || $meta->invoiceCurrency !== 'EUR') {
                continue;
            }
            $key = $this->documentKey($meta);
            if ($key === '' || (string) $meta->invoiceNumber === '' || isset($documents[$key])) {
                throw new \RuntimeException("Missing or duplicate {$this->direction} invoice key '$key' in $file");
            }
            $documents[$key] = $meta;
        }
        return $documents;
    }

    public function document(string $invoiceNumber): T_TaxMeta
    {
        return $this->documents()[$invoiceNumber]
            ?? throw new \InvalidArgumentException("EUR {$this->direction} invoice '$invoiceNumber' not found");
    }

    /** Vorschau ohne Schreibzugriff; cancel() prüft unter Lock erneut. */
    public function previewCancellation(string $invoiceNumber, string $reason): T_TaxMeta
    {
        $meta = $this->document($invoiceNumber);
        $this->assertCancellable($meta, $reason, $this->bookings());
        return $meta;
    }

    /** Vollständiges Storno einer ungebuchten positiven EUR-Ausgangsrechnung. */
    public function cancel(string $invoiceNumber, string $reason): void
    {
        $this->withLock(function () use ($invoiceNumber, $reason): void {
            $meta = $this->previewCancellation($invoiceNumber, $reason);
            $path = (string) $this->documentsDir->withRelativePath($meta->file . '.tax.yml');
            $data = phore_file($path)->get_yaml();
            if (($data['invoiceNumber'] ?? null) !== $meta->invoiceNumber) {
                throw new \RuntimeException("Cannot cancel invoice '$invoiceNumber': metadata mismatch in '$path'");
            }
            $data['cancelledAt'] = date('Y-m-d');
            $data['cancellationReason'] = trim($reason);

            // Original-Metadaten beibehalten; erst die vollständig geschriebene YAML ersetzen.
            $temporary = tempnam(dirname($path), '.storno-');
            if ($temporary === false) {
                throw new \RuntimeException("Cannot create cancellation temporary file for '$path'");
            }
            try {
                phore_file($temporary)->set_yaml($data);
                if (!chmod($temporary, fileperms($path) & 0777) || !rename($temporary, $path)) {
                    throw new \RuntimeException("Cannot save cancellation of '$invoiceNumber' to '$path'");
                }
            } finally {
                if (is_file($temporary)) {
                    unlink($temporary);
                }
            }
        });
    }

    private function assertCancellable(T_TaxMeta $meta, string $reason, BookingsTable $bookings): void
    {
        $number = $meta->invoiceNumber;
        if ($meta->cancelledAt !== null) {
            throw new \InvalidArgumentException("Invoice '$number' is already cancelled");
        }
        if ($meta->invoiceTotal <= 0 || strtolower((string) $meta->type) !== 'invoice') {
            throw new \InvalidArgumentException("Cannot cancel '$number': positive invoice required");
        }
        $invoiceDate = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $meta->invoiceDate);
        if ($invoiceDate === false || $invoiceDate->format('Y-m-d') !== $meta->invoiceDate
            || $meta->invoiceDate > date('Y-m-d') || trim($reason) === '') {
            throw new \InvalidArgumentException("Cannot cancel '$number': valid date and reason required");
        }
        if ($bookings->forInvoice((string) $number) !== []) {
            throw new \InvalidArgumentException("Cannot cancel '$number': existing bookings must be resolved first");
        }
    }

    public function bookings(): BookingsTable
    {
        return $this->direction === 'inbound'
            ? new BookingsTable($this->inboundPath(), true)
            : new BookingsTable($this->bookingsPath);
    }

    public function payments(): PaymentsTable
    {
        $other = $this->direction === 'inbound'
            ? new BookingsTable($this->bookingsPath)
            : new BookingsTable($this->inboundPath(), true);
        return new PaymentsTable(PaymentsEntity::class, $this->paymentsPath, $other);
    }

    /** Aktueller Ausgleich; Bankzahlungen und interne Buchungen getrennt. */
    public function balance(T_TaxMeta $meta, BookingsTable $bookings): array
    {
        $total = BookingsTable::cents($meta->invoiceTotal);
        $bank = 0;
        $internal = 0;
        $lastDate = '';
        foreach ($bookings->forInvoice($this->documentKey($meta)) as $row) {
            if ($row->paymentId !== '') {
                $bank += BookingsTable::parseAmountCents($row->amount);
                if ($lastDate === '' || strtotime($row->bookingDate) > strtotime($lastDate)) {
                    $lastDate = $row->bookingDate;
                }
            } else {
                $internal += BookingsTable::parseAmountCents($row->amount);
            }
        }
        $settled = ($bank + $internal) * ($this->direction === 'inbound' ? -1 : 1);
        $remaining = $meta->cancelledAt === null ? $total - $settled : 0;
        $status = match (true) {
            $meta->cancelledAt !== null => 'cancelled',
            $remaining === 0 => 'settled',
            ($total > 0 && $remaining < 0) || ($total < 0 && $remaining > 0) => 'overpaid',
            $settled === 0 => 'unpaid',
            default => 'partially_paid',
        };
        return [
            'totalCents' => $total,
            'bankCents' => $bank,
            'internalCents' => $internal,
            'settledCents' => $settled,
            'remainingCents' => $remaining,
            'lastPaymentDate' => $lastDate,
            'status' => $status,
        ];
    }

    /** Ergänzt validierte Bankbuchungen um einen Kleinbetragsvorschlag, ohne zu speichern. */
    public function suggestPaymentDifference(string $invoiceNumber, array $rows): array
    {
        $meta = $this->document($invoiceNumber);
        $bookings = $this->bookings();
        $validated = $this->validatedRows($meta, $rows, false, $bookings, $this->payments());
        $difference = $this->eligiblePaymentDifference($meta, $bookings, $validated);
        if ($difference === 0) {
            return $rows;
        }
        return [...$rows, [
            'internalAccount' => BookingEntity::PAYMENT_DIFFERENCE,
            'amount' => BookingsTable::formatAmount($difference),
            'comment' => 'Geringfügige Minderzahlung; Verzicht auf Resteinforderung.',
        ]];
    }

    private function eligiblePaymentDifference(T_TaxMeta $meta, BookingsTable $bookings, array $rows): int
    {
        $total = BookingsTable::cents($meta->invoiceTotal);
        if ($meta->cancelledAt !== null || $meta->type !== 'invoice' || $total <= 0) {
            return 0;
        }

        // Bestätigte und vorgeschlagene Bankzahlungen gemeinsam berücksichtigen.
        $bank = 0;
        $internal = 0;
        foreach ([...$bookings->forInvoice((string) $meta->invoiceNumber), ...$rows] as $row) {
            $amount = BookingsTable::parseAmountCents($row->amount);
            if ($row->paymentId !== '') {
                if ($amount < 0) {
                    return 0;
                }
                $bank += $amount;
            } elseif ($row->internalAccount === BookingEntity::PAYMENT_DIFFERENCE) {
                $internal += $amount;
            } else {
                return 0;
            }
        }

        $difference = $total - $bank;
        // Ganzzahl-Cent: difference * 20 < total, ohne Multiplikationsüberlauf.
        return $internal === 0 && $bank > 0 && $difference > 0
            && $difference <= 1000 && $difference <= intdiv($total - 1, 20)
            ? $difference : 0;
    }

    /** Rücknahme mit eigener negativer Buchung; Original und Exporthistorie bleiben erhalten. */
    public function undoPaymentDifference(string $invoiceNumber, string $reason): void
    {
        $this->withLock(function () use ($invoiceNumber, $reason): void {
            $meta = $this->document($invoiceNumber);
            $bookings = $this->bookings();
            $amount = 0;
            foreach ($bookings->forInvoice($invoiceNumber) as $row) {
                if ($row->internalAccount === BookingEntity::PAYMENT_DIFFERENCE) {
                    $amount += BookingsTable::parseAmountCents($row->amount);
                }
            }
            if ($meta->cancelledAt !== null || $amount <= 0 || trim($reason) === '') {
                throw new \InvalidArgumentException("Cannot reverse payment difference for '$invoiceNumber': active difference and reason required");
            }
            $usedIds = array_fill_keys(array_column($bookings->getData(), 'bookingId'), true);
            $bookings->addObject(new BookingEntity(
                bookingId: $this->nextBookingId($usedIds, bin2hex(random_bytes(16))),
                invoiceNumber: $invoiceNumber,
                internalAccount: BookingEntity::PAYMENT_DIFFERENCE,
                amount: BookingsTable::formatAmount(-$amount),
                bookingDate: date('Y-m-d'),
                origin: BookingEntity::MANUAL,
                comment: 'Rücknahme: ' . trim($reason),
            ));
            $bookings->save();
        });
    }

    /** @return list<array> Bestätigte Ausbuchungen und Rücknahmen im Buchungszeitraum. */
    public function paymentDifferenceExport(string $from, string $to): array
    {
        $rows = [];
        foreach ($this->bookings()->getData() as $row) {
            if ($row->internalAccount === BookingEntity::PAYMENT_DIFFERENCE
                && $row->bookingDate >= $from && $row->bookingDate <= $to) {
                $rows[] = [
                    'bookingId' => $row->bookingId,
                    'invoiceNumber' => $row->invoiceNumber,
                    'bookingDate' => $row->bookingDate,
                    'internalAccount' => $row->internalAccount,
                    'amount' => $row->amount,
                    'comment' => $row->comment,
                ];
            }
        }
        usort($rows, static fn (array $a, array $b): int =>
            [$a['bookingDate'], $a['invoiceNumber'], $a['bookingId']]
                <=> [$b['bookingDate'], $b['invoiceNumber'], $b['bookingId']]);
        return $rows;
    }

    private function normalizedReference(string $value): string
    {
        return strtoupper(preg_replace('/[\s\-_.\/]/', '', $value));
    }

    /** @return list<int> Startpositionen im normalisierten Verwendungszweck. */
    private function invoiceReferenceOffsets(string $rawReference, string $reference, string $number, string $needle): array
    {
        if (preg_match('/\AX-[0-9]+\z/i', $number) === 1) {
            $separated = strtr($rawReference, './|#', '    ');
            if (!preg_match_all('/(?<![^ ])' . preg_quote($number, '/') . '(?![^ ])/i', $separated, $hits, PREG_OFFSET_CAPTURE)) {
                return $this->referenceOffsets($reference, $needle);
            }
            // Use normalized offsets so overlap checks also work with legacy matches.
            $exact = array_map(fn (array $hit): int => strlen($this->normalizedReference(substr($rawReference, 0, $hit[1]))), $hits[0]);
            return array_values(array_unique(array_merge($exact, $this->referenceOffsets($reference, $needle))));
        }
        return $this->referenceOffsets($reference, $needle);
    }

    /** @return list<int> Startpositionen im normalisierten Verwendungszweck. */
    private function referenceOffsets(string $reference, string $needle): array
    {
        // X-1234 darf nicht auf die längere Nummer X-12345 matchen.
        $before = ctype_digit($needle[0]) ? '(?<![0-9])' : '';
        $after = ctype_digit($needle[strlen($needle) - 1]) ? '(?![0-9])' : '';
        // Der Lookahead findet auch überlappende Vorkommen.
        preg_match_all('/(?=' . $before . preg_quote($needle, '/') . $after . ')/', $reference, $hits, PREG_OFFSET_CAPTURE);
        return array_column($hits[0], 1);
    }

    /**
     * Automatik neu aufbauen; manuelle Zuordnungen bleiben erhalten.
     * Eindeutige Referenzen und vollständig abdeckbare Sammelzahlungen buchen.
     * Mehrdeutige Referenzen und nicht abdeckbare Sammelzahlungen bleiben offen.
     */
    public function rebuildAutomatic(): int
    {
        return $this->scanAutomatic(true)['count'];
    }

    public function scanAutomatic(bool $reconnect = false): array
    {
        return $this->withLock(function () use ($reconnect): array {
            $documents = $this->documents();
            $other = $this->forDirection($this->direction === 'inbound' ? 'outbound' : 'inbound');
            $otherDocuments = $other->documents();
            $bookings = $this->bookings();
            $snapshot = static function (BookingsTable $table): array {
                $rows = [];
                foreach ($table->getData() as $row) {
                    if ($row->origin === BookingEntity::AUTOMATIC) {
                        $rows[$row->bookingId] = [
                            'invoiceNumber' => $row->invoiceNumber,
                            'invoiceFile' => $row->invoiceFile,
                            'paymentId' => $row->paymentId,
                            'amount' => BookingsTable::formatAmount(BookingsTable::parseAmountCents($row->amount)),
                            'bookingDate' => $row->bookingDate,
                        ];
                    }
                }
                return $rows;
            };
            $before = $snapshot($bookings);
            $warnings = [];
            $unmatched = 0;
            $payments = $this->payments();
            $foreignLegacy = [];
            if ($this->direction === 'inbound') {
                foreach ($payments->getGenerator() as $payment) {
                    if (!isset($documents[$payment->invoiceFile])) {
                        continue;
                    }
                    if ($payment->currency === 'EUR') {
                        throw new \RuntimeException("Legacy inbound payment '{$payment->paymentId}': run brix tax upgrade");
                    }
                    $foreignLegacy[$payment->invoiceFile] = true;
                    $warnings[] = "{$payment->paymentId}: legacy foreign-currency assignment for {$payment->invoiceFile}; excluded from matching.";
                }
            }
            if ($reconnect) {
                foreach ($bookings->getData() as $row) {
                    if ($row->origin === BookingEntity::AUTOMATIC && !isset($foreignLegacy[$row->invoiceFile])) {
                        $bookings->removeObject($row);
                    }
                }
            }
            $usedIds = array_fill_keys(array_column($bookings->getData(), 'bookingId'), true);
            $this->assertStoredAssignments($documents, $bookings, $payments);
            $available = $payments->getUnassignedPayments($bookings);
            usort($available, static fn (array $a, array $b): int =>
                [strtotime($a['payment']->date), $a['payment']->paymentId]
                    <=> [strtotime($b['payment']->date), $b['payment']->paymentId]);

            $count = 0;
            foreach ($available as $entry) {
                $payment = $entry['payment'];
                $remaining = $entry['remainingCents'];
                $matches = [];
                $referenceOwners = [];
                $reference = $this->normalizedReference($payment->references);
                $date = strtotime($payment->date);
                if ($date === false || $payment->paymentId === null || $payment->paymentId === '') {
                    continue;
                }
                foreach ($documents as $key => $meta) {
                    $key = (string) $key;
                    $number = (string) $meta->invoiceNumber;
                    $needle = $this->normalizedReference($number);
                    $invoiceDate = strtotime($meta->invoiceDate);
                    if (strlen(trim($number)) < 4 || $needle === ''
                        || $invoiceDate === false || $invoiceDate > $date) {
                        continue;
                    }
                    $offsets = $this->invoiceReferenceOffsets($payment->references, $reference, $number, $needle);
                    if ($offsets === []) {
                        continue;
                    }
                    // Derselbe Teil des Verwendungszwecks darf nicht für zwei Rechnungen gelten,
                    // auch wenn eine davon bereits ausgeglichen ist.
                    $length = strlen($needle);
                    foreach ($offsets as $start) {
                        $end = $start + $length;
                        for ($offset = $start; $offset < $end; ++$offset) {
                            if (isset($referenceOwners[$offset]) && $referenceOwners[$offset] !== $key) {
                                $warnings[] = "{$payment->paymentId}: mehrdeutige Referenz ({$referenceOwners[$offset]}, $number).";
                                continue 4; // Zahlung unverändert zur manuellen Zuordnung lassen.
                            }
                            $referenceOwners[$offset] = $key;
                        }
                    }
                    // Zahlungen mit Stornoreferenz bleiben zur manuellen Klärung verfügbar.
                    if ($meta->cancelledAt !== null) {
                        $warnings[] = "{$payment->paymentId}: Stornoreferenz $number.";
                        continue 2;
                    }
                    // Fremdwährungs-Legacy-Links nicht durch zusätzliche EUR-Zuordnungen verändern.
                    if (isset($foreignLegacy[$key])) {
                        $warnings[] = "{$payment->paymentId}: invoice '$key' has a foreign-currency legacy assignment.";
                        continue 2;
                    }
                    // Nur offene Rechnungen passender Zahlungsrichtung automatisch buchen.
                    $total = $this->invoiceBankCents($meta);
                    $open = $total - $bookings->invoiceCents($key);
                    if (($remaining > 0 && $open > 0 && $total > 0)
                        || ($remaining < 0 && $open < 0 && $total < 0)) {
                        $matches[$key] = $open;
                    }
                }
                if ($matches === []) {
                    ++$unmatched;
                    continue;
                }
                // Derselbe Verwendungszweck darf nicht anhand der Scan-Reihenfolge
                // einer von zwei passenden Rechnungsrichtungen zugeordnet werden.
                foreach ($otherDocuments as $otherMeta) {
                    $otherNumber = (string) $otherMeta->invoiceNumber;
                    $needle = $this->normalizedReference($otherNumber);
                    $otherDate = strtotime($otherMeta->invoiceDate);
                    $otherTotal = $other->invoiceBankCents($otherMeta);
                    if (strlen(trim($otherNumber)) < 4 || $needle === ''
                        || $otherDate === false || $otherDate > $date
                        || !(($remaining > 0 && $otherTotal > 0) || ($remaining < 0 && $otherTotal < 0))) {
                        continue;
                    }
                    if ($this->invoiceReferenceOffsets($payment->references, $reference, $otherNumber, $needle) !== []) {
                        $warnings[] = "{$payment->paymentId}: ambiguous reference across inbound/outbound invoices ($otherNumber).";
                        continue 2;
                    }
                }
                if (count($matches) > 1 && abs(array_sum($matches)) > abs($remaining)) {
                    $warnings[] = "{$payment->paymentId}: Sammelzahlung deckt die offenen Beträge nicht vollständig.";
                    continue;
                }
                // Bei einer Überzahlung bleibt der nicht benötigte Betrag verfügbar.
                ksort($matches, SORT_STRING);
                foreach ($matches as $key => $open) {
                    $amount = $remaining > 0 ? min($remaining, $open) : max($remaining, $open);
                    $booking = new BookingEntity(
                        bookingId: $this->nextBookingId($usedIds, $key . "\0" . $payment->paymentId),
                        invoiceNumber: (string) $documents[$key]->invoiceNumber,
                        paymentId: $payment->paymentId,
                        amount: BookingsTable::formatAmount($amount),
                        bookingDate: date('Y-m-d', $date),
                        origin: BookingEntity::AUTOMATIC,
                    );
                    if ($this->direction === 'inbound') {
                        $booking->invoiceFile = (string) $key;
                    }
                    $bookings->addObject($booking);
                    $remaining -= $amount;
                    ++$count;
                }
            }
            $after = $snapshot($bookings);
            $diff = static fn (array $left, array $right): array => array_filter(
                $left, static fn (array $row, string $id): bool => $row !== ($right[$id] ?? null), ARRAY_FILTER_USE_BOTH,
            );
            $added = $diff($after, $before);
            $removed = $diff($before, $after);
            if ($added !== [] || $removed !== []) {
                $bookings->save();
            }
            $unchanged = count($after) - count($added);
            $invoices = count($documents);
            return compact('count', 'added', 'removed', 'warnings', 'unmatched', 'unchanged', 'invoices');
        });
    }

    /**
     * Validiert einen Vorschlag ohne Seiteneffekt. Beim Commit wird derselbe
     * Vorschlag unter Lock gegen den aktuellen Datenbestand erneut geprüft.
     *
     * @return list<BookingEntity>
     */
    public function validateManualProposal(
        string $invoiceNumber,
        array $rows,
        bool $allowBadDebt = false,
    ): array {
        return $this->validatedRows(
            $this->document($invoiceNumber),
            $rows,
            $allowBadDebt,
            $this->bookings(),
            $this->payments(),
        );
    }

    public function commitManual(
        string $invoiceNumber,
        array $rows,
        bool $allowBadDebt = false,
    ): int {
        return $this->withLock(function () use ($invoiceNumber, $rows, $allowBadDebt): int {
            $bookings = $this->bookings();
            $documents = $this->documents();
            $meta = $documents[$invoiceNumber]
                ?? throw new \InvalidArgumentException("EUR outbound invoice '$invoiceNumber' not found");
            $payments = $this->payments();
            $this->assertStoredAssignments($documents, $bookings, $payments);
            $validated = $this->validatedRows($meta, $rows, $allowBadDebt, $bookings, $payments);
            foreach ($validated as $row) {
                $bookings->addObject($row);
            }
            if ($validated !== []) {
                $bookings->save();
            }
            return count($validated);
        });
    }

    /** @return list<BookingEntity> */
    private function validatedRows(
        T_TaxMeta $meta,
        array $rows,
        bool $allowBadDebt,
        BookingsTable $bookings,
        PaymentsTable $payments,
    ): array {
        if ($meta->cancelledAt !== null) {
            throw new \InvalidArgumentException("Cannot book cancelled invoice '{$meta->invoiceNumber}'");
        }
        if (!array_is_list($rows)) {
            throw new \InvalidArgumentException('Booking proposal must be a list of rows');
        }
        $number = (string) $meta->invoiceNumber;
        $total = BookingsTable::cents($meta->invoiceTotal);
        $settled = $bookings->invoiceCents($number);
        $available = [];
        foreach ($payments->getUnassignedPayments($bookings) as $entry) {
            $available[$entry['payment']->paymentId] = $entry;
        }
        $result = [];
        $usedIds = array_fill_keys(array_column($bookings->getData(), 'bookingId'), true);
        $net = 0;
        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new \InvalidArgumentException('Each booking requires an amount in EUR');
            }
            $amount = BookingsTable::parseAmountCents($row['amount'] ?? null);
            if ($amount === 0) {
                throw new \InvalidArgumentException('Each booking requires a nonzero amount in EUR');
            }
            $paymentId = $row['paymentId'] ?? '';
            $account = $row['internalAccount'] ?? '';
            $comment = $row['comment'] ?? '';
            if (!is_string($paymentId) || !is_string($account) || !is_string($comment)
                || ($paymentId === '') === ($account === '')) {
                throw new \InvalidArgumentException('Exactly one paymentId or internalAccount is required');
            }
            $date = date('Y-m-d');
            if ($paymentId !== '') {
                $entry = $available[$paymentId] ?? null;
                $rest = $entry['remainingCents'] ?? 0;
                if (($amount > 0 && $rest < $amount) || ($amount < 0 && $rest > $amount)) {
                    throw new \InvalidArgumentException("Payment '$paymentId' has insufficient available balance");
                }
                $timestamp = strtotime($entry['payment']->date);
                if ($timestamp === false) {
                    throw new \InvalidArgumentException("Invalid payment date for '$paymentId'");
                }
                $date = date('Y-m-d', $timestamp);
                $available[$paymentId]['remainingCents'] -= $amount;
            } else {
                if (!in_array($account, [
                    BookingEntity::ROUNDING, BookingEntity::BAD_DEBT, BookingEntity::PAYMENT_DIFFERENCE,
                ], true)) {
                    throw new \InvalidArgumentException("Unknown internal account '$account'");
                }
                if ($account === BookingEntity::BAD_DEBT
                    && (!$allowBadDebt || $amount <= 0 || $total <= 0)) {
                    throw new \InvalidArgumentException('BAD_DEBT requires an explicit operator instruction for a positive receivable');
                }
                if (trim($comment) === '') {
                    throw new \InvalidArgumentException("Internal account '$account' requires a reason");
                }
            }
            $net += $amount;
            $result[] = new BookingEntity(
                bookingId: $this->nextBookingId($usedIds, bin2hex(random_bytes(16))),
                invoiceNumber: $number,
                paymentId: $paymentId,
                internalAccount: $account,
                amount: BookingsTable::formatAmount($amount),
                bookingDate: $date,
                origin: BookingEntity::MANUAL,
                comment: $comment,
            );
        }
        // Ausbuchung muss exakt den verbleibenden Kleinbetrag abdecken.
        $differenceRows = array_values(array_filter($result, static fn (BookingEntity $row): bool =>
            $row->internalAccount === BookingEntity::PAYMENT_DIFFERENCE));
        if ($differenceRows !== []) {
            $bankRows = array_values(array_filter($result, static fn (BookingEntity $row): bool =>
                $row->internalAccount !== BookingEntity::PAYMENT_DIFFERENCE));
            $difference = $this->eligiblePaymentDifference($meta, $bookings, $bankRows);
            if (count($differenceRows) !== 1 || $difference === 0
                || BookingsTable::parseAmountCents($differenceRows[0]->amount) !== $difference) {
                throw new \InvalidArgumentException("Invalid payment difference for '$number': exact remainder, less than 5% and at most EUR 10 required");
            }
        }
        $after = $settled + $net;
        if ($result !== [] && ($after < min(0, $total) || $after > max(0, $total))) {
            throw new \InvalidArgumentException("Proposal exceeds the invoice balance for '$number'");
        }
        return $result;
    }

    private function assertStoredAssignments(
        array $documents,
        BookingsTable $bookings,
        PaymentsTable $payments,
    ): void {
        $paymentById = [];
        foreach ($payments->getGenerator() as $payment) {
            $paymentById[$payment->paymentId] = $payment;
        }
        foreach ($bookings->getGenerator() as $row) {
            $key = $this->direction === 'inbound' ? $row->invoiceFile : $row->invoiceNumber;
            if (!isset($documents[$key]) || (string) $documents[$key]->invoiceNumber !== $row->invoiceNumber) {
                throw new \RuntimeException("Booking '{$row->bookingId}' refers to an unknown {$this->direction} invoice '$key'");
            }
            if ($row->paymentId === '') {
                continue;
            }
            $payment = $paymentById[$row->paymentId] ?? null;
            if ($payment === null || $payment->currency !== 'EUR'
                || (BookingsTable::parseAmountCents($row->amount) > 0) !== ($payment->amount > 0)) {
                throw new \RuntimeException("Booking '{$row->bookingId}' refers to an invalid payment '{$row->paymentId}'");
            }
        }
        // Auch direkt editierte CSV-Einträge dürfen Zahlungsbeträge nicht überschreiten.
        $payments->getUnassignedPayments($bookings);
    }

    /** Reserviert eine kurze ID; bei Kollision wird deterministisch weitergesucht. */
    private function nextBookingId(array &$usedIds, string $seed): string
    {
        for ($attempt = 0; ; ++$attempt) {
            $hash = hash('sha256', $seed . "\0" . $attempt);
            $id = strtoupper(substr(str_pad(base_convert(substr($hash, 0, 10), 16, 36), 6, '0', STR_PAD_LEFT), -6));
            if (!isset($usedIds[$id])) {
                $usedIds[$id] = true;
                return $id;
            }
        }
    }

    private function withLock(callable $callback): mixed
    {
        $lockPath = $this->bookingsPath . '.lock';
        while (true) {
            $handle = fopen($lockPath, 'c');
            if ($handle === false) {
                throw new \RuntimeException("Cannot open booking lock '$lockPath'");
            }
            try {
                if (!flock($handle, LOCK_EX)) {
                    throw new \RuntimeException("Cannot acquire booking lock '$lockPath'");
                }

                // Wartende Prozesse können noch einen bereits gelöschten Inode halten.
                clearstatcache(true, $lockPath);
                $opened = fstat($handle);
                $current = @stat($lockPath);
                if ($opened === false) {
                    throw new \RuntimeException("Cannot stat booking lock '$lockPath'");
                }
                if ($current === false || $opened['dev'] !== $current['dev']
                    || $opened['ino'] !== $current['ino']) {
                    continue;
                }

                try {
                    return $callback();
                } finally {
                    // Erst nach Ende der Verarbeitung und noch unter exklusivem Lock löschen.
                    unlink($lockPath);
                }
            } finally {
                fclose($handle);
            }
        }
    }
}
