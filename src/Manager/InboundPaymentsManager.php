<?php

namespace Brix\Tax\Manager;

use Brix\Tax\Tables\Bookings\BookingsTable;
use Brix\Tax\Type\T_TaxMeta;
use Phore\FileSystem\PhoreDirectory;

class InboundPaymentsManager
{
    public function __construct(
        private PhoreDirectory $documentDir,
        private ?ReceivableBookingsManager $receivables = null,
    ) {
    }

    /** EUR-Zahlungsstatus aus den getrennten Buchungstabellen; Fremdwährungen weiterhin Legacy. */
    public function getList(string $direction = "outbound", ?string $year = null, bool $onlyOpen = false): array
    {
        if ($this->receivables === null) {
            throw new \LogicException('Payment list requires ReceivableBookingsManager');
        }
        $manager = $this->receivables->forDirection($direction);
        $bookings = $manager->bookings();
        $documents = $direction === 'outbound' ? $manager->documents() : $this->legacyDocuments($direction);
        $legacyPayments = [];
        if ($direction === 'inbound') {
            foreach ($manager->payments()->getGenerator() as $payment) {
                if ($payment->invoiceFile !== '') {
                    $legacyPayments[$payment->invoiceFile][] = $payment;
                }
            }
        }
        $full = [];
        foreach ($documents as $data) {
            if ($year !== null && date('Y', strtotime($data->invoiceDate)) !== $year) {
                continue;
            }
            $ret = [
                'Invoice Id' => $data->invoiceNumber,
                'Recipient' => $data->recipientName,
                'Sender' => $data->senderName,
                'Invoice Date' => $data->invoiceDate,
                'Due Date' => $data->invoiceDueDate,
                'Invoice Amount' => $data->invoiceTotal,
                'Amount Paid' => 0,
                'Payment Date' => '',
            ];
            $legacy = $legacyPayments[$data->file] ?? [];
            if ($data->invoiceCurrency === 'EUR' && $direction === 'inbound') {
                foreach ($legacy as $payment) {
                    if ($payment->currency === 'EUR') {
                        throw new \RuntimeException("Legacy inbound invoice '{$data->file}': run brix tax upgrade");
                    }
                }
            }
            if ($data->invoiceCurrency === 'EUR' && $legacy === []) {
                $balance = $manager->balance($data, $bookings);
                if ($onlyOpen && ($balance['remainingCents'] <= 0 || $balance['totalCents'] <= 0
                    || strtolower((string) $data->type) === 'credit note')) {
                    continue;
                }
                $ret['Amount Paid'] = $direction === 'inbound' ? $balance['bankCents'] / 100.0 : $balance['bankCents'] / 100;
                $ret['Payment Date'] = $balance['lastPaymentDate'];
                $ret['Open'] = $balance['remainingCents'] / 100;
                if ($direction === 'outbound') {
                    $ret['Internal Amount'] = $balance['internalCents'] / 100;
                    $ret['Amount Settled'] = $balance['settledCents'] / 100;
                    $ret['Status'] = $balance['status'];
                }
            } else {
                // Fremdwährungsbelege behalten die bisherige Darstellung ohne
                // Umrechnung; bereits migrierte EUR-Zahlungen gehen nicht verloren.
                $paidCents = 0;
                if ($data->invoiceCurrency === 'EUR') {
                    $balance = $manager->balance($data, $bookings);
                    $paidCents = $balance['bankCents'];
                    $ret['Payment Date'] = $balance['lastPaymentDate'];
                }
                foreach ($legacy as $payment) {
                    $paidCents += BookingsTable::cents($payment->amount);
                    if ($ret['Payment Date'] === ''
                        || strtotime($payment->date) > strtotime($ret['Payment Date'])) {
                        $ret['Payment Date'] = $payment->date;
                    }
                }
                // Eingangsrechnungen haben positive Rechnungsbeträge und negative Zahlungen.
                $totalCents = BookingsTable::cents($data->invoiceTotal);
                $remainingCents = $totalCents + $paidCents;
                if ($onlyOpen && ($remainingCents <= 0 || $totalCents <= 0
                    || strtolower((string) $data->type) === 'credit note')) {
                    continue;
                }
                $ret['Amount Paid'] = $paidCents / 100.0;
                $ret['Open'] = $remainingCents / 100;
            }
            $full[] = $ret;
        }
        usort($full, fn ($a, $b) => strtotime((string) $a['Due Date']) <=> strtotime((string) $b['Due Date']));
        return $full;
    }

    /** Alle offenen EUR-Ausgangsrechnungen ohne Jahres- oder Fälligkeitsfilter. */
    public function getOpenInvoices(): array
    {
        $rows = [];
        $today = new \DateTimeImmutable('today');
        foreach ($this->getList('outbound', onlyOpen: true) as $row) {
            $due = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $row['Due Date']);
            $overdue = $due !== false && $due->format('Y-m-d') === $row['Due Date']
                ? max(0, (int) $due->diff($today)->format('%r%a')) : '';
            $rows[] = [
                'Invoice Id' => $row['Invoice Id'],
                'Recipient' => $row['Recipient'],
                'Invoice Date' => $row['Invoice Date'],
                'Due Date' => $row['Due Date'],
                'Invoice Amount' => $row['Invoice Amount'],
                'Amount Paid' => $row['Amount Paid'],
                'Internal Amount' => $row['Internal Amount'],
                'Amount Settled' => $row['Amount Settled'],
                'Open' => $row['Open'],
                'Days Overdue' => $overdue,
            ];
        }
        return $rows;
    }

    private function legacyDocuments(string $direction): \Generator
    {
        foreach ($this->documentDir->genWalk('*.tax.yml', true) as $docs) {
            $data = $docs->get_yaml(T_TaxMeta::class);
            if ($data->direction === $direction) {
                yield $data;
            }
        }
    }
}
