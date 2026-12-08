<?php

declare(strict_types=1);

namespace Brix\Tax\Manager;

use Brix\Tax\Helper\CSVEntityTable;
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

        // Raw CSV: Legacy-Spalten, Eingangsrechnungen, Fremdwährungen und
        // alle anderen Spalten/Werte bleiben unverändert erhalten.
        [$count, $unresolved] = $this->clearPaymentLinks(
            $outboundFiles, $protectedFiles, $outboundIds, $protectedIds,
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
                if ($file !== '' && !isset($protectedFiles[$file]) && !isset($protectedIds[$id])) {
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
        if ($count > 0) {
            CSVEntityTable::writeRowsAtomic($this->paymentsPath, $header, $rows);
        }
        return [$count, $unresolved];
    }
}
