<?php

namespace Brix\Tax;

use Brix\Core\AbstractBrixCommand;
use Brix\Tax\Analytics\AccountOverview;
use Brix\Tax\Analytics\BwaGenerator;
use Brix\Tax\Analytics\TaxOverview;
use Brix\Tax\Analytics\UstWertblatt;
use Brix\Tax\Manager\BookingConsole;
use Brix\Tax\Manager\DocumentsManager;
use Brix\Tax\Manager\ReceivableBookingsManager;
use Brix\Tax\Manager\ReceivableUpgrade;
use Brix\Tax\Tables\Bookings\BookingsTable;
use Brix\Tax\Manager\InboundPaymentsManager;
use Brix\Tax\Manager\JournalManager;
use Brix\Tax\Manager\ScanManager;
use Brix\Tax\Tables\AccountsSuppliers\AccountsSuppliersEntity;
use Brix\Tax\Tables\AccountsSuppliers\AccountsSuppliersTable;
use Brix\Tax\Tables\Payments\PaymentsScanManager;
use Brix\Tax\Type\T_TaxConfig;
use Brix\Tax\Type\T_TaxMeta;
use Lack\Keystore\KeyStore;
use Micx\SDK\Docfusion\DocfusionClient;
use Phore\Cli\Output\Out;
use Phore\FileSystem\PhoreDirectory;

class Tax extends AbstractBrixCommand
{

    public T_TaxConfig $config;

    public PhoreDirectory $scanDir;

    public AccountsSuppliersTable $accountsSuppliersTable;

    public function __construct()
    {
        parent::__construct();
        $this->config = $this->brixEnv->brixConfig->get(
            "tax",
            T_TaxConfig::class,
            file_get_contents(__DIR__ . "/config_tpl.yml")
        );
        $this->scanDir = $this->brixEnv->rootDir->withRelativePath($this->config->documents_dir)->assertDirectory(true);
        $this->accountsSuppliersTable = new AccountsSuppliersTable($this->brixEnv->rootDir->withFileName("accounts-suppliers.csv")->touch());
    }


    private function assertUpgraded(): void
    {
        ReceivableUpgrade::assertUpgraded($this->scanDir);
    }

    public function scan() {
        $this->assertUpgraded();
        $scanManager = new DocumentsManager($this->brixEnv, $this->accountsSuppliersTable);
        $scanManager->scan();
    }


    public function payments_scan() {
        $this->assertUpgraded();
        $paymentsScanManager = new PaymentsScanManager($this->brixEnv);
        $paymentsScanManager->scanPayments();
    }


    public function update_journal(?string $year = null) {
        $this->assertUpgraded();
        if ($year === null) {
            $year = date("Y");
        }

        $journalManager = new JournalManager($this->config->my_vat_id);
        foreach($this->scanDir->genWalk("*.tax.yml", true) as $file) {
            $meta = phore_file($file)->get_yaml(T_TaxMeta::class);
            $journalManager->addEntry($meta);
        }

        $journalFile = phore_file($this->brixEnv->rootDir . "/journal-$year.csv");

        $journalManager->updateJournal($journalFile, $year);

    }

    public function analytics (?int $year = null) {
        $this->assertUpgraded();
        if ($year === null) {
            $year = date("Y");
        }
        $journalManager = new JournalManager($this->config->my_vat_id);
        foreach($this->scanDir->genWalk("*.tax.yml", true) as $file) {
            $meta = phore_file($file)->get_yaml(T_TaxMeta::class);
            $journalManager->addEntry($meta);
        }

        $analytics = new TaxOverview();

        Out::Table($analytics->process($journalManager, $year));

    }
    public function bwa(?int $year = null) {
        $this->assertUpgraded();
        if ($year === null) {
            $year = (int)date("Y");
        }

        $journalManager = new JournalManager();
        foreach ($this->scanDir->genWalk("*.tax.yml", true) as $file) {
            $meta = phore_file($file)->get_yaml(T_TaxMeta::class);
            $journalManager->addEntry($meta);
        }

        $endDate = sprintf('%d-12-31', $year);
        if ($year === (int)date('Y')) {
            $endDate = date('Y-m-t', strtotime('first day of last month'));
        }

        $costTypesFile = (string)$this->brixEnv->rootDir->withFileName("accounts-kostenarten.csv");
        $generator = new BwaGenerator($this->accountsSuppliersTable, $costTypesFile);
        $rows = $generator->process($journalManager, (string)$year, $endDate);
        $amountWidth = max(array_map(fn(array $row): int => mb_strwidth($row['Nettobetrag']), $rows));
        foreach ($rows as &$row) {
            $row['Nettobetrag'] = str_repeat(' ', $amountWidth - mb_strwidth($row['Nettobetrag'])) . $row['Nettobetrag'];
        }
        unset($row);

        $formattedEndDate = date('d.m.Y', strtotime($endDate));
        echo "BWA-Export vom 01.01.$year bis $formattedEndDate\n\n";
        Out::Table($rows);
    }

    public function account_overview (?int $year = null) {
        $this->assertUpgraded();
        if ($year === null) {
            $year = date("Y");
        }
        $journalManager = new JournalManager($this->config->my_vat_id);
        foreach($this->scanDir->genWalk("*.tax.yml", true) as $file) {
            $meta = phore_file($file)->get_yaml(T_TaxMeta::class);
            $journalManager->addEntry($meta);
        }

        $analytics = new AccountOverview();

        Out::Table($analytics->process($journalManager, $year));

    }
    
    public function export(string $from, string $to) {
        $this->assertUpgraded();

        $exportDir = $this->brixEnv->rootDir->withRelativePath($this->config->export_dir)->withRelativePath("{$from}__{$to}")->assertDirectory(true);
        $scanManager = new DocumentsManager($this->brixEnv, $this->accountsSuppliersTable);
        $scanManager->createExport($exportDir, $from, $to);
        $exportDir->withFileName('zahlungsdifferenzen.csv')->set_csv(
            $this->receivables()->paymentDifferenceExport($from, $to),
            ['bookingId', 'invoiceNumber', 'bookingDate', 'internalAccount', 'amount', 'comment'],
        );
        
        $journalManager = $scanManager->getJournalManager($from, $to);
        
        $journalFile = $exportDir->withFileName("journal.csv");
        $journalManager->updateJournal($journalFile);
        
        $accountOverview = new AccountOverview();
        $exportDir->withFileName("account_overview.csv")->set_csv($accountOverview->process($journalManager, date("Y", strtotime($from))));
        
        $taxOverview = new TaxOverview();
        $exportDir->withFileName("tax_overview.csv")->set_csv($taxOverview->process($journalManager, date("Y", strtotime($from))));
        
        $ustWertblatt = new UstWertblatt();
        $exportDir->withFileName("ust_wertblatt.csv")->set_csv($ustWertblatt->process($journalManager, "outbound"));
        
        $exportDir->withFileName("vorsteueraufstellung.csv")->set_csv($ustWertblatt->process($journalManager, "inbound"));
        
    }
    
    
    private function receivables(): ReceivableBookingsManager
    {
        return new ReceivableBookingsManager(
            $this->scanDir,
            (string) $this->brixEnv->rootDir->withFileName('payments.csv'),
            (string) $this->brixEnv->rootDir->withFileName(BookingsTable::FILE_NAME),
        );
    }

    /** Legacy-Payments aus allen Beleg-YAMLs entfernen; danach bookings_scan ausführen. */
    public function upgrade(): void
    {
        $upgrade = new ReceivableUpgrade(
            $this->scanDir,
            (string) $this->brixEnv->rootDir->withFileName('payments.csv'),
            $this->config->my_vat_id,
        );
        $result = $upgrade->run();
        Out::TextSuccess(sprintf(
            'Upgrade: %d Belegdateien, %d alte Zahlungszuordnungen bereinigt.',
            $result['documents'], $result['payments'],
        ));
        if ($result['unresolved'] > 0) {
            Out::TextWarning(sprintf('%d legacy payment links could not be classified; left unchanged.', $result['unresolved']));
        }
    }

    /** Zahlungszuordnungen ohne Belegscan aufbauen; optional nur eine Richtung. */
    public function bookings_scan(bool $reconnect = false, ?string $direction = null, array $argv = []): void
    {
        if (count($argv) > 1 || ($argv !== [] && $direction !== null)) {
            throw new \InvalidArgumentException('bookings_scan: specify at most one direction.');
        }
        $direction ??= $argv[0] ?? 'both';
        if (!in_array($direction, ['both', 'inbound', 'outbound'], true)) {
            throw new \InvalidArgumentException("Invalid booking direction '$direction'");
        }
        $this->assertUpgraded();
        foreach ($direction === 'both' ? ['inbound', 'outbound'] : [$direction] as $scope) {
            $label = strtoupper($scope);
            $manager = $this->receivables()->forDirection($scope);
            Out::TextInfo("[$label] Scanning invoice bookings");
            $result = $manager->scanAutomatic($reconnect);
            foreach (['removed' => 'Removed', 'added' => 'Added'] as $key => $action) {
                foreach ($result[$key] as $row) {
                    $invoice = $row['invoiceFile'] ?: $row['invoiceNumber'];
                    Out::TextInfo("[$label] $action: $invoice / {$row['paymentId']} / {$row['amount']} EUR");
                }
            }
            foreach ($result['warnings'] as $warning) {
                Out::TextWarning("[$label] $warning");
            }
            Out::TextSuccess(sprintf(
                '[%s] %d invoices; %d added, %d removed, %d unchanged; %d payments without match.',
                $label, $result['invoices'], count($result['added']), count($result['removed']),
                $result['unchanged'], $result['unmatched'],
            ));
        }
    }

    /** Alle offenen Rechnungen, ein Rechnungsjahr oder eine einzelne Rechnung prüfen. */
    public function autobuchung(?string $year = null, array $argv = []): void
    {
        if (count($argv) !== ($year === null ? 1 : 0)) {
            throw new \InvalidArgumentException('autobuchung: specify exactly one invoice number or --year YYYY.');
        }
        $invId = $argv[0] ?? null;
        if ($year !== null && preg_match('/^[1-9][0-9]{3}$/D', $year) !== 1) {
            throw new \InvalidArgumentException("autobuchung: invalid --year '$year'; expected a four-digit year.");
        }
        if ($invId !== null && trim($invId) === '') {
            throw new \InvalidArgumentException('autobuchung: invoice number must not be empty.');
        }

        $this->assertUpgraded();
        $manager = $this->receivables();
        $console = new BookingConsole($manager);
        if ($invId !== null) {
            $console->run($invId);
            return;
        }
        $list = new InboundPaymentsManager($this->scanDir, $manager);
        $console->runBatch($list->getList('outbound', $year, onlyOpen: true), $year);
    }

    /** Storno einer unbezahlten EUR-Ausgangsrechnung mit Pflichtgrund. */
    public function cancel(string $invoiceNumber, string $reason): void
    {
        $this->assertUpgraded();
        $this->receivables()->cancel($invoiceNumber, $reason);
        Out::TextSuccess("Rechnung $invoiceNumber storniert.");
    }

    /** Rücknahme einer Kleinbetragsausbuchung mit Pflichtgrund; danach Zahlung neu zuordnen. */
    public function undo_payment_difference(string $invoiceNumber, string $reason): void
    {
        $this->assertUpgraded();
        $this->receivables()->undoPaymentDifference($invoiceNumber, $reason);
        Out::TextSuccess("Zahlungsdifferenz für $invoiceNumber zurückgenommen.");
    }

    public function unassigned_payments(): void
    {
        $this->assertUpgraded();
        $manager = $this->receivables();
        $rows = [];
        foreach ($manager->payments()->getUnassignedPayments($manager->bookings()) as $entry) {
            $payment = $entry['payment'];
            $rows[] = [
                'Payment Id' => $payment->paymentId,
                'Date' => $payment->date,
                'Partner' => $payment->partnerName,
                'References' => $payment->references,
                'Amount' => $payment->amount,
                'Assigned' => $entry['assignedCents'] / 100,
                'Open' => $entry['remainingCents'] / 100,
            ];
        }
        if ($rows === []) {
            Out::TextInfo('No unassigned EUR payments.');
            return;
        }
        Out::Table($rows);
    }

    /** Exportiert offene Ausgangsrechnungen des laufenden und vorherigen Kalenderjahres. */
    public function export_open_invoices(): void
    {
        $this->assertUpgraded();
        $manager = new InboundPaymentsManager($this->scanDir, $this->receivables());
        $year = (int) date('Y');
        $previousYear = $year - 1;
        $rows = array_values(array_filter($manager->getOpenInvoices(), static function (array $row) use ($year, $previousYear): bool {
            $date = strtotime((string) $row['Invoice Date']);
            return $date !== false && in_array((int) date('Y', $date), [$previousYear, $year], true);
        }));
        $exportDir = $this->brixEnv->rootDir
            ->withRelativePath($this->config->export_dir)->assertDirectory(true);
        $file = $exportDir->withFileName('open_invoices.csv');
        $file->set_csv($rows, [
            'Invoice Id', 'Recipient', 'Invoice Date', 'Due Date', 'Invoice Amount',
            'Amount Paid', 'Internal Amount', 'Amount Settled', 'Open', 'Days Overdue',
        ]);
        Out::TextSuccess(sprintf('%d offene Rechnungen exportiert (Jahre %d - %d): %s', count($rows), $previousYear, $year, $file));
    }

    public function payment_list(string $direction = 'outbound', ?string $year = null, string $onlyOpen = ''): void
    {
        $this->assertUpgraded();
        $year ??= date('Y');
        $manager = new InboundPaymentsManager($this->scanDir, $this->receivables());
        $list = $manager->getList($direction, $year, onlyOpen: $onlyOpen === 'yes');
        if ($list === []) {
            Out::TextInfo("No $direction invoices for $year.");
            return;
        }
        Out::Table($list);
        $outByMonth = [];
        foreach ($list as $item) {
            $month = date('Y-m', strtotime($item['Invoice Date']));
            if (!isset($outByMonth[$month])) {
                $outByMonth[$month] = [
                    'Month' => $month, 'Invoices' => 0, 'Amount' => 0,
                    'Paid' => 0, 'Open' => 0,
                ];
                if ($direction === 'outbound') {
                    $outByMonth[$month]['Internal'] = 0;
                    $outByMonth[$month]['Settled'] = 0;
                }
            }
            $row = &$outByMonth[$month];
            ++$row['Invoices'];
            $row['Amount'] += BookingsTable::cents($item['Invoice Amount']);
            $row['Paid'] += BookingsTable::cents($item['Amount Paid']);
            $row['Open'] += BookingsTable::cents(
                $item['Open'] ?? ($item['Invoice Amount'] - $item['Amount Paid']),
            );
            if ($direction === 'outbound') {
                $row['Internal'] += BookingsTable::cents($item['Internal Amount']);
                $row['Settled'] += BookingsTable::cents($item['Amount Settled']);
            }
            unset($row);
        }
        ksort($outByMonth);
        // Summe vor der Umrechnung in EUR bilden, damit Cent-Beträge exakt bleiben.
        $total = ['Month' => 'Total'];
        foreach ($outByMonth as $row) {
            foreach ($row as $column => $value) {
                if ($column !== 'Month') {
                    $total[$column] = ($total[$column] ?? 0) + $value;
                }
            }
        }
        $outByMonth['Total'] = $total;
        foreach ($outByMonth as &$row) {
            foreach (['Amount', 'Paid', 'Open', 'Internal', 'Settled'] as $column) {
                if (isset($row[$column])) {
                    $row[$column] /= 100;
                }
            }
        }
        unset($row);
        Out::Table($outByMonth);
    }
}
