<?php

declare(strict_types=1);

namespace Brix\Tax\Manager;

use Brix\Tax\Helper\CSVEntityTable;
use Brix\Tax\Tables\Bookings\BookingEntity;
use Brix\Tax\Tables\Bookings\BookingsTable;
use Phore\FileSystem\PhoreDirectory;

/** Einmaliger Cleanup der alten Zuordnungen; keine ORM-Migration. */
final class ReceivableUpgrade
{
    public function __construct(
        private PhoreDirectory $documentsDir,
        private string $paymentsPath,
        private string $myVatId,
    ) {
    }

    /** Fail before typed document hydration if any legacy YAML key remains. */
    public static function assertUpgraded(PhoreDirectory $documentsDir): void
    {
        foreach ($documentsDir->genWalk('*.tax.yml', true) as $file) {
            $data = phore_file($file)->get_yaml();
            if (!is_array($data)) {
                throw new \RuntimeException("Invalid document metadata in $file");
            }
            if (array_key_exists('payments', $data)) {
                throw new \RuntimeException(
                    "Legacy payments in '$file': run brix tax upgrade before this command."
                );
            }
        }
    }

    /** @return array{documents: int, payments: int, unresolved: int} */
    public function run(): array
    {
        $outboundFiles = $protectedFiles = $outboundIds = $protectedIds = [];
        $documents = [];
        $inboundFiles = [];
        foreach ($this->documentsDir->genWalk('*.tax.yml', true) as $file) {
            $yaml = phore_file($file);
            $data = $yaml->get_yaml();
            if (!is_array($data)) {
                throw new \RuntimeException("Invalid document metadata in $file");
            }
            $direction = $data['direction'] ?? null;
            $outbound = ($direction === 'outbound'
                || ($direction === null && ($data['senderVatNumber'] ?? '') === $this->myVatId))
                && ($data['invoiceCurrency'] ?? '') === 'EUR';
            $relativeFile = $data['file'] ?? '';
            if ($relativeFile !== '') {
                if (!$outbound && ($data['invoiceCurrency'] ?? '') === 'EUR'
                    && ($direction === 'inbound' || ($direction === null && ($data['senderVatNumber'] ?? '') !== $this->myVatId))) {
                    if (isset($inboundFiles[$relativeFile])) {
                        throw new \RuntimeException("Duplicate inbound document '$relativeFile'");
                    }
                    $inboundFiles[$relativeFile] = $data;
                }
                if ($outbound) {
                    $outboundFiles[$relativeFile] = true;
                } else {
                    $protectedFiles[$relativeFile] = true;
                }
            }
            foreach ($data['payments'] ?? [] as $payment) {
                $id = $payment['paymentId'] ?? '';
                if ($id === '') {
                    continue;
                }
                if ($outbound) {
                    $outboundIds[$id] = true;
                } else {
                    $protectedIds[$id] = true;
                }
            }
            if (array_key_exists('payments', $data)) {
                unset($data['payments']);
                $documents[] = [$yaml, $data];
            }
        }

        // Raw CSV: Fremdwährungslinks und fremde Spalten bleiben unverändert.
        // EUR-Eingangslinks werden in die Buchungstabelle übernommen.
        [$count, $unresolved] = $this->clearPaymentLinks(
            $outboundFiles, $protectedFiles, $outboundIds, $protectedIds, $inboundFiles,
        );
        foreach ($documents as [$yaml, $data]) {
            $yaml->set_yaml($data);
        }
        return ['documents' => count($documents), 'payments' => $count, 'unresolved' => $unresolved];
    }

    /** @return array{int, int} */
    private function clearPaymentLinks(
        array $outboundFiles,
        array $protectedFiles,
        array $outboundIds,
        array $protectedIds,
        array $inboundFiles,
    ): array {
        if (!is_file($this->paymentsPath)) {
            return [0, 0];
        }
        $handle = fopen($this->paymentsPath, 'r');
        if ($handle === false) {
            throw new \RuntimeException("Cannot read {$this->paymentsPath}");
        }
        $rows = [];
        $count = $unresolved = 0;
        $inbound = new BookingsTable(dirname($this->paymentsPath) . '/' . BookingsTable::INBOUND_FILE_NAME, true);
        $outbound = new BookingsTable(dirname($this->paymentsPath) . '/' . BookingsTable::FILE_NAME);
        $changed = false;
        $usedIds = array_fill_keys(array_column($inbound->getData(), 'bookingId'), true);
        try {
            $header = fgetcsv($handle, escape: "\\");
            if ($header === false) {
                return [0, 0];
            }
            $fileColumn = array_search('invoiceFile', $header, true);
            $diffColumn = array_search('invoiceDiff', $header, true);
            $idColumn = array_search('paymentId', $header, true);
            if ($fileColumn === false) {
                return [0, 0];
            }
            while (($row = fgetcsv($handle, escape: "\\")) !== false) {
                $file = $row[$fileColumn] ?? '';
                $id = $idColumn === false ? '' : ($row[$idColumn] ?? '');
                if (isset($inboundFiles[$file])) {
                    $payment = array_combine($header, $row);
                } else {
                    $payment = [];
                }
                if (isset($inboundFiles[$file]) && ($payment['currency'] ?? '') === 'EUR') {
                    $meta = $inboundFiles[$file];
                    $amount = BookingsTable::parseAmountCents($payment['amount'] ?? null);
                    $date = strtotime($payment['date'] ?? '');
                    $number = (string) ($meta['invoiceNumber'] ?? '');
                    if ($id === '' || $number === '' || $date === false || $amount === 0
                        || $outbound->paymentCents($id) !== 0) {
                        throw new \RuntimeException("Cannot migrate inbound payment '$id' for '$file'");
                    }
                    // Erst Buchungen sichern, danach Legacy-Link löschen. Bei erneutem
                    // Upgrade nach einem Abbruch die bereits übernommene Zeile erkennen.
                    $existing = $inbound->query(['paymentId' => $id]);
                    if ($existing !== []) {
                        if (count($existing) !== 1 || $existing[0]->invoiceFile !== $file
                            || $existing[0]->invoiceNumber !== $number
                            || BookingsTable::parseAmountCents($existing[0]->amount) !== $amount) {
                            throw new \RuntimeException("Conflicting inbound migration for payment '$id'");
                        }
                    } else {
                        for ($attempt = 0; ; ++$attempt) {
                            $hash = hash('sha256', $file . "\0" . $id . "\0" . $attempt);
                            $bookingId = strtoupper(substr(str_pad(base_convert(substr($hash, 0, 10), 16, 36), 6, '0', STR_PAD_LEFT), -6));
                            if (!isset($usedIds[$bookingId])) {
                                break;
                            }
                        }
                        $usedIds[$bookingId] = true;
                        $booking = new BookingEntity(
                            bookingId: $bookingId,
                            invoiceNumber: $number,
                            paymentId: $id,
                            amount: BookingsTable::formatAmount($amount),
                            bookingDate: date('Y-m-d', $date),
                            origin: BookingEntity::AUTOMATIC,
                            comment: 'Legacy payment assignment',
                        );
                        $booking->invoiceFile = $file;
                        $inbound->addObject($booking);
                        $changed = true;
                    }
                    $row[$fileColumn] = '';
                    if ($diffColumn !== false && array_key_exists($diffColumn, $row)) {
                        $row[$diffColumn] = '';
                    }
                    ++$count;
                } elseif ($file !== '' && !isset($protectedFiles[$file]) && !isset($protectedIds[$id])) {
                    if (isset($outboundFiles[$file]) || isset($outboundIds[$id])) {
                        $row[$fileColumn] = '';
                        if ($diffColumn !== false && array_key_exists($diffColumn, $row)) {
                            $row[$diffColumn] = '';
                        }
                        ++$count;
                    } else {
                        ++$unresolved;
                    }
                }
                $rows[] = $row;
            }
        } finally {
            fclose($handle);
        }
        if ($changed) {
            $inbound->save();
        }
        if ($count > 0) {
            CSVEntityTable::writeRowsAtomic($this->paymentsPath, $header, $rows);
        }
        return [$count, $unresolved];
    }
}
