<?php

declare(strict_types=1);

$autoload = dirname(__DIR__, 2) . '/vendor/autoload.php';
require is_file($autoload) ? $autoload : dirname(__DIR__, 4) . '/autoload.php';

use Brix\Tax\Helper\CSVEntityTable;
use Brix\Tax\Manager\BookingConsole;
use Brix\Tax\Manager\BookingToolSet;
use Brix\Tax\Manager\InboundPaymentsManager;
use Brix\Tax\Manager\ReceivableBookingsManager;
use Brix\Tax\Manager\ReceivableUpgrade;
use Brix\Tax\Tables\Bookings\BookingEntity;
use Brix\Tax\Tables\Bookings\BookingsTable;
use Brix\Tax\Tables\Payments\PaymentsEntity;
use Brix\Tax\Tables\Payments\PaymentsTable;
use Brix\Tax\Tax;
use Phore\Cli\Types\T_Command;

function checkReceivable(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function expectInvalidReceivable(callable $fn, string $message): void
{
    try {
        $fn();
    } catch (InvalidArgumentException $exception) {
        return;
    }
    throw new RuntimeException($message);
}

$root = sys_get_temp_dir() . '/receivable-bookings-' . bin2hex(random_bytes(8));
mkdir($root);
mkdir("$root/documents");
$docs = phore_dir("$root/documents");
$paymentsPath = "$root/payments.csv";
$bookingsPath = "$root/" . BookingsTable::FILE_NAME;

try {
    $makeInvoice = static function (
        string $number,
        float $total,
        string $date = '2026-01-01',
        string $direction = 'outbound',
        string $currency = 'EUR',
        array $legacyPayments = [],
        ?string $file = null,
    ) use ($root): void {
        $file ??= "$number.pdf";
        $meta = [
            'type' => 'invoice', 'direction' => $direction,
            'senderName' => 'Sender', 'senderVatNumber' => $direction === 'outbound' ? 'DE123' : 'DE456',
            'recipientName' => 'Musterfirma', 'customerNumber' => 'K123',
            'invoiceNumber' => $number, 'invoiceDate' => $date, 'invoiceDueDate' => '2099-01-01',
            'invoiceCurrency' => $currency, 'invoiceTotal' => $total,
            'invoiceVatTotal' => 0.0, 'invoiceVatRate' => 0, 'invoiceNet' => $total,
            'classification' => 'services', 'description' => 'Test', 'file' => $file,
        ];
        if ($legacyPayments !== []) {
            $meta['payments'] = $legacyPayments;
        }
        phore_file("$root/documents/$file.tax.yml")->set_yaml($meta);
    };
    $makeInvoice('X-1000', 100);
    $makeInvoice('X-1001', 60);
    $makeInvoice('X-1002', 40);
    $makeInvoice('X-1003', 10);
    $emptyCancellationFile = phore_file("$root/documents/X-1003.pdf.tax.yml");
    $emptyCancellationFile->set_yaml(array_replace($emptyCancellationFile->get_yaml(), ['cancelledAt' => '']));
    $makeInvoice('X-1004', 50);
    $makeInvoice('X-1005', 20);
    $makeInvoice('X-1006', 30, legacyPayments: [[
        'paymentId' => 'P-LEGACY', 'paymentAmount' => 30, 'paymentDate' => '2026-01-07',
    ]]);
    $makeInvoice('X-0999', 25, '2024-01-01');
    $makeInvoice('AX-4100', 100);
    $makeInvoice('X-4100', 100);
    $makeInvoice('X-4200', 100);
    $makeInvoice('X_4200', 100);
    $makeInvoice('AX-4300', 100);
    $makeInvoice('X-4300', 100);
    $makeInvoice('IN-1007', 30, direction: 'inbound', legacyPayments: [[
        'paymentId' => 'P-INBOUND', 'paymentAmount' => -30, 'paymentDate' => '2026-01-07',
    ]]);
    $makeInvoice('X-USD', 90, currency: 'USD', legacyPayments: [[
        'paymentId' => 'P-FOREIGN', 'paymentAmount' => 90, 'paymentDate' => '2026-01-07',
    ]]);

    $payments = new PaymentsTable(PaymentsEntity::class, $paymentsPath);
    $add = static function (
        string $id,
        float $amount,
        string $references,
        string $date = '2026-01-07',
        string $currency = 'EUR',
        string $legacyFile = '',
    ) use ($payments): void {
        $payment = new PaymentsEntity(
            $id, 'BANK', $date, $amount, $currency, $amount, $currency,
            'Musterfirma', 'DE123', $references,
        );
        $payment->invoiceFile = $legacyFile;
        $payment->invoiceDiff = $legacyFile === '' ? null : 0.0;
        $payments->addObject($payment);
    };
    $add('P-PART-1', 60, 'Re X-1000', '2026-01-02');
    $add('P-PART-2', 39.98, 'Re X-1000', '2026-01-03');
    $add('P-BUNDLE', 100, 'Re X-1001 und X-1002');
    $add('P-OVER', 15, 'Re X-1003');
    $add('P-MANUAL', 30, 'Abweichender Text');
    $add('P-REFUND', -10, 'Rückzahlung');
    $add('P-AMBIG', 10, 'Re X-1004 X-1005');
    $add('P-INBOUND', -30, 'IN-1007', legacyFile: 'IN-1007.pdf');
    $add('P-FOREIGN', 90, 'Re X-USD', currency: 'USD', legacyFile: 'X-USD.pdf');
    $add('P-LEGACY', 30, 'Re X-1006', legacyFile: 'X-1006.pdf');
    $add('P-PREFIX', 100, 'Re X-10001');
    $add('P-OVERLAP', 200, 'Re AX-4100');
    $add('P-COLLISION', 200, 'Re X-4200');
    $add('P-OVERLAP-SETTLED', 200, 'Re AX-4300');
    $payments->save();
    // Fremde CSV-Spalten und unveränderte Bankwerte über den Cleanup erhalten.
    $raw = fopen($paymentsPath, 'r');
    $header = fgetcsv($raw, escape: "\\");
    $rows = [];
    while (($row = fgetcsv($raw, escape: "\\")) !== false) {
        $rows[] = [...$row, 'extra-' . $row[0]];
    }
    fclose($raw);
    CSVEntityTable::writeRowsAtomic($paymentsPath, [...$header, 'customColumn'], $rows);

    // Alle YAML-Payments entfernen; CSV-Links außerhalb des neuen Scopes erhalten.
    $upgrade = new ReceivableUpgrade($docs, $paymentsPath, 'DE123');
    $blocked = false;
    try {
        ReceivableUpgrade::assertUpgraded($docs);
    } catch (RuntimeException $exception) {
        $blocked = str_contains($exception->getMessage(), 'brix tax upgrade');
    }
    checkReceivable($blocked, 'Legacy YAML did not require upgrade');
    $expected = [];
    foreach (['X-1006', 'IN-1007', 'X-USD'] as $number) {
        $expected[$number] = phore_file("$root/documents/$number.pdf.tax.yml")->get_yaml();
        unset($expected[$number]['payments']);
    }
    checkReceivable($upgrade->run() === ['documents' => 3, 'payments' => 2, 'unresolved' => 0], 'Upgrade scope');
    ReceivableUpgrade::assertUpgraded($docs);
    checkReceivable($upgrade->run() === ['documents' => 0, 'payments' => 0, 'unresolved' => 0], 'Upgrade idempotence');
    foreach ($expected as $number => $metadata) {
        checkReceivable(phore_file("$root/documents/$number.pdf.tax.yml")->get_yaml() === $metadata,
            "Unexpected metadata change in $number");
    }
    checkReceivable(str_contains(file_get_contents($paymentsPath), 'extra-P-LEGACY'), 'Custom CSV column lost');
    $paymentHash = hash_file('sha256', $paymentsPath);
    $manager = new ReceivableBookingsManager($docs, $paymentsPath, $bookingsPath);
    $legacy = $manager->payments();
    checkReceivable($legacy->select(['paymentId' => 'P-LEGACY'])->invoiceFile === '', 'Legacy outbound link retained');
    checkReceivable($legacy->select(['paymentId' => 'P-INBOUND'])->invoiceFile === '', 'Inbound legacy link retained');
    checkReceivable($legacy->select(['paymentId' => 'P-FOREIGN'])->invoiceFile === 'X-USD.pdf', 'Foreign link lost');

    $inboundManager = $manager->forDirection('inbound');
    checkReceivable($inboundManager->bookings()->invoiceCents('IN-1007.pdf') === -3000, 'Inbound migration lost');
    $inboundManager->scanAutomatic();
    $inboundAvailable = array_column($manager->payments()->getUnassignedPayments($manager->bookings()), 'payment');
    checkReceivable(!in_array('P-INBOUND', array_column($inboundAvailable, 'paymentId'), true), 'Migrated payment available twice');

    // Auch eine bereits ausgeglichene Rechnung darf keinen zweiten Treffer verdecken.
    $manager->commitManual('AX-4300', [[
        'internalAccount' => 'BAD_DEBT', 'amount' => 100.00, 'comment' => 'Test: ausgeglichene Rechnung',
    ]], true);

    // Teilzahlungen, eindeutige Sammelzahlung, Überzahlung und Legacy-Neuaufbau.
    $initialScan = $manager->scanAutomatic();
    checkReceivable(count($initialScan['added']) === 6, 'Unexpected automatic booking count');
    checkReceivable(str_contains(implode(' ', $initialScan['warnings']), 'P-AMBIG'), 'Missing bundle warning');
    foreach ([false, true] as $reconnect) {
        $repeat = $manager->scanAutomatic($reconnect);
        checkReceivable($repeat['added'] === [] && $repeat['removed'] === [], 'Unchanged scan reported changes');
        checkReceivable($repeat['count'] === ($reconnect ? 6 : 0), 'Scan mode did not control rebuild');
    }
    $bookings = $manager->bookings();
    checkReceivable($bookings->invoiceCents('X-1000') === 9998, 'Partial payments not summed');
    checkReceivable($bookings->invoiceCents('X-1001') === 6000, 'Bundle first invoice');
    checkReceivable($bookings->invoiceCents('X-1002') === 4000, 'Bundle second invoice');
    checkReceivable($bookings->paymentCents('P-BUNDLE') === 10000, 'Bundle overallocated');
    checkReceivable($bookings->invoiceCents('X-1003') === 1000, 'Overpayment not capped');
    checkReceivable($bookings->paymentCents('P-AMBIG') === 0, 'Ambiguous payment auto-assigned');
    checkReceivable($bookings->paymentCents('P-PREFIX') === 0, 'Invoice-number prefix matched');
    checkReceivable($bookings->invoiceCents('X-1006') === 3000, 'Legacy assignment not rebuilt');
    $open = [];
    foreach ($manager->payments()->getUnassignedPayments($bookings) as $entry) {
        $open[$entry['payment']->paymentId] = $entry['remainingCents'];
    }
    checkReceivable(($open['P-OVER'] ?? null) === 500, 'Overpayment residual missing');
    foreach (['P-OVERLAP', 'P-COLLISION', 'P-OVERLAP-SETTLED'] as $id) {
        checkReceivable($bookings->paymentCents($id) === 0, "Ambiguous payment $id auto-assigned");
        checkReceivable(($open[$id] ?? null) === 20000, "Ambiguous payment $id residual lost");
    }
    foreach (['AX-4100', 'X-4100', 'X-4200', 'X_4200', 'X-4300'] as $number) {
        checkReceivable($bookings->invoiceCents($number) === 0, "Ambiguous reference settled $number");
    }

    // Vorschau und Bestätigung: kein Schreibzugriff bei Preview.
    $manual = [['paymentId' => 'P-MANUAL', 'amount' => 30.00]];
    $before = hash_file('sha256', $bookingsPath);
    $manager->validateManualProposal('X-1004', $manual);
    checkReceivable(hash_file('sha256', $bookingsPath) === $before, 'Preview modified CSV');
    expectInvalidReceivable(
        fn () => $manager->commitManual('X-1004', [['paymentId' => 'P-MANUAL', 'amount' => 30.01]]),
        'Overallocated payment accepted',
    );
    checkReceivable(hash_file('sha256', $bookingsPath) === $before, 'Rejected proposal modified CSV');
    checkReceivable($manager->commitManual('X-1004', $manual) === 1, 'Manual booking failed');
    $manager->commitManual('X-1000', [[
        'internalAccount' => 'ROUNDING', 'amount' => 0.02, 'comment' => 'Cent-Differenz',
    ]]);
    $badDebt = [[
        'internalAccount' => 'BAD_DEBT', 'amount' => 20.00, 'comment' => 'Uneinbringlich',
    ]];
    expectInvalidReceivable(fn () => $manager->commitManual('X-1004', $badDebt), 'Unauthorized BAD_DEBT');
    checkReceivable($manager->commitManual('X-1004', $badDebt, true) === 1, 'Explicit BAD_DEBT rejected');

    // Rückzahlung öffnet die Forderung wieder. Rebuild erhält manuelle Buchungen.
    $manager->commitManual('X-1004', [['paymentId' => 'P-REFUND', 'amount' => -10.00]]);
    $manager->rebuildAutomatic();
    $after = hash_file('sha256', $bookingsPath);
    $manager->rebuildAutomatic();
    checkReceivable(hash_file('sha256', $bookingsPath) === $after, 'Rebuild is not idempotent');
    $bookings = $manager->bookings();
    $balance = $manager->balance($manager->document('X-1004'), $bookings);
    checkReceivable($balance['bankCents'] === 2000 && $balance['internalCents'] === 2000, 'Internal balance mixed with bank payments');
    checkReceivable($balance['remainingCents'] === 1000, 'Refund did not reopen invoice');
    checkReceivable($manager->balance($manager->document('X-1000'), $bookings)['status'] === 'settled', 'Rounding did not settle invoice');
    $manualRows = array_filter($bookings->getData(), fn ($row) => $row->origin === BookingEntity::MANUAL);
    checkReceivable(count($manualRows) === 5, 'Manual entries lost during rebuild');

    // Offene Ausgangsrechnungen aller Jahre, keine bezahlten oder fremden Belege.
    $list = new InboundPaymentsManager($docs, $manager);
    $inbound = $list->getList('inbound');
    checkReceivable(count($inbound) === 1 && $inbound[0]['Amount Paid'] === -30.0
        && $inbound[0]['Payment Date'] === '2026-01-07', 'Inbound payment not read from booking CSV');
    $openInvoices = array_column($list->getOpenInvoices(), 'Invoice Id');
    sort($openInvoices);
    checkReceivable($openInvoices === ['AX-4100', 'X-0999', 'X-1004', 'X-1005', 'X-4100', 'X-4200', 'X-4300', 'X_4200'], 'Unexpected open invoice export scope');

    // Toolset-Suche ohne Provider-Call; AND/OR und offene Teilzahlungen.
    $tools = new BookingToolSet($manager, 'X-1004');
    $recoverable = false;
    try {
        $tools->searchPayments('', '', "[\"/Muster\nfirma/i\"]", true, true, 0, 0);
    } catch (\Phore\AiHarness\ToolType\RecoverableToolException $error) {
        $recoverable = $error->getPrevious() instanceof \JsonException;
    }
    checkReceivable($recoverable, 'Malformed search JSON did not produce a recoverable tool error');
    $recoverable = false;
    try {
        $tools->searchPayments('', '', '["/Muster/i","/[/"]', true, true, 0, 0);
    } catch (\Phore\AiHarness\ToolType\RecoverableToolException $error) {
        $recoverable = str_contains($error->getMessage(), 'patternsJson[1]');
    }
    checkReceivable($recoverable, 'Invalid PCRE did not identify the failing pattern in a recoverable tool error');
    $search = json_decode($tools->searchPayments(
        '2026-01-01', '2026-01-31', '["/Musterfirma/i","/X-1003/i"]', true, true, 0, 0,
    ), true, flags: JSON_THROW_ON_ERROR);
    checkReceivable($search['totalMatches'] === 1 && $search['matches'][0]['remaining'] === '5.00', 'Open regex search');
    $search = json_decode($tools->searchPayments(
        '', '', '["/X-1003/i","/X-10001/i"]', false, true, 0, 0,
    ), true, flags: JSON_THROW_ON_ERROR);
    checkReceivable($search['totalMatches'] === 2, 'OR regex search');
    $tools->beginTurn(false);
    expectInvalidReceivable(
        fn () => $tools->setBookingProposal('[{"internalAccount":"BAD_DEBT","amount":10.00,"comment":"Test"}]'),
        'AI tool allowed BAD_DEBT without authorization',
    );
    checkReceivable($tools->proposal() === [], 'Rejected AI proposal remained active');
    $tools->beginTurn(true);
    $before = hash_file('sha256', $bookingsPath);
    $tools->setBookingProposal('[{"internalAccount":"BAD_DEBT","amount":10.00,"comment":"Test"}]');
    checkReceivable(hash_file('sha256', $bookingsPath) === $before, 'AI tool wrote CSV');

    checkReceivable(hash_file('sha256', $paymentsPath) === $paymentHash, 'Booking modified raw payments');
    // Simulierter Fehler beim CSV-Aufbau: die Originaldatei bleibt unverändert.
    $before = hash_file('sha256', $bookingsPath);
    $brokenRows = (function (): Generator {
        yield ['partial'];
        throw new RuntimeException('Simulated write failure');
    })();
    $failed = false;
    try {
        CSVEntityTable::writeRowsAtomic($bookingsPath, ['test'], $brokenRows);
    } catch (RuntimeException $exception) {
        $failed = $exception->getMessage() === 'Simulated write failure';
    }
    checkReceivable($failed && hash_file('sha256', $bookingsPath) === $before, 'Non-atomic CSV write');

    // Storno eines unbezahlten Vorjahresbelegs, ohne Buchungs- oder Bankdaten zu ändern.
    $lastYear = (int) date('Y') - 1;
    $today = date('Y-m-d');
    $makeInvoice('X-CANCEL', 119.00, "$lastYear-12-31");
    $path = "$root/documents/X-CANCEL.pdf.tax.yml";
    $meta = phore_file($path)->get_yaml();
    $meta['invoiceNet'] = 100.00;
    $meta['invoiceVatTotal'] = 19.00;
    $meta['invoiceVatRate'] = 19;
    phore_file($path)->set_yaml($meta);
    $meta = phore_file($path)->get_yaml();
    file_put_contents("$root/documents/X-CANCEL.pdf", 'test original');
    $yamlBefore = hash_file('sha256', $path);
    $bookingBefore = hash_file('sha256', $bookingsPath);
    $manager->previewCancellation('X-CANCEL', 'Auftrag zurückgezogen');
    checkReceivable(hash_file('sha256', $path) === $yamlBefore, 'Cancellation preview wrote YAML');
    expectInvalidReceivable(fn () => $manager->cancel('X-CANCEL', ''), 'Empty reason accepted');
    expectInvalidReceivable(fn () => $manager->cancel('X-1000', 'Paid'), 'Paid invoice cancelled');
    expectInvalidReceivable(fn () => $manager->cancel('X-1004', 'Partial'), 'Partially paid invoice cancelled');
    $manager->cancel('X-CANCEL', 'Auftrag zurückgezogen');
    $cancelled = $manager->document('X-CANCEL');
    checkReceivable($cancelled->cancelledAt === $today, 'Cancellation date missing');
    checkReceivable($cancelled->cancellationReason === 'Auftrag zurückgezogen', 'Cancellation reason missing');
    $expectedMeta = [...$meta, 'cancelledAt' => $today, 'cancellationReason' => 'Auftrag zurückgezogen'];
    checkReceivable(phore_file($path)->get_yaml() === $expectedMeta, 'Original metadata changed');
    expectInvalidReceivable(fn () => $manager->cancel('X-CANCEL', 'Again'), 'Double cancellation accepted');
    expectInvalidReceivable(fn () => $manager->commitManual('X-CANCEL', $manual), 'Cancelled invoice booked');
    checkReceivable(hash_file('sha256', $bookingsPath) === $bookingBefore, 'Cancellation changed bookings');
    checkReceivable(hash_file('sha256', $paymentsPath) === $paymentHash, 'Cancellation changed bank data');
    $balance = $manager->balance($cancelled, $manager->bookings());
    checkReceivable($balance['status'] === 'cancelled' && $balance['remainingCents'] === 0
        && $balance['settledCents'] === 0, 'Cancelled invoice balance');
    checkReceivable(!in_array('X-CANCEL', array_column($list->getOpenInvoices(), 'Invoice Id'), true),
        'Cancelled invoice exported as open');
    $fullList = array_column($list->getList(), null, 'Invoice Id');
    checkReceivable($fullList['X-CANCEL']['Status'] === 'cancelled', 'Cancellation status not shown');

    // Journal und Export nach dem Datum der jeweiligen Buchung filtern.
    $reflection = new ReflectionClass(\Brix\Tax\Manager\DocumentsManager::class);
    $documents = $reflection->newInstanceWithoutConstructor();
    $reflection->getProperty('documentsDir')->setValue($documents, $docs);
    $oldJournal = $documents->getJournalManager("$lastYear-12-31", "$lastYear-12-31")->getJournal();
    $newJournal = $documents->getJournalManager($today, $today)->getJournal();
    $oldEntries = array_column($oldJournal, null, 'invoiceNumber');
    $newEntries = array_column($newJournal, null, 'invoiceNumber');
    checkReceivable(isset($oldEntries['X-CANCEL']) && $oldEntries['X-CANCEL']->net_amount_credit === 100.0,
        'Original invoice disappeared from prior year');
    checkReceivable(!isset($oldEntries['STORNO-X-CANCEL']) && !isset($newEntries['X-CANCEL']),
        'Wrong journal period');
    $entry = $newEntries['STORNO-X-CANCEL'];
    checkReceivable($entry->net_amount_credit === -100.0 && $entry->vat_credit === -19.0
        && $entry->file === 'X-CANCEL.pdf', 'Incorrect reversal journal entry');
    $combined = $documents->getJournalManager("$lastYear-12-31", $today)->getJournal();
    $cancelEntries = array_values(array_filter($combined, static fn ($row): bool =>
        in_array($row->invoiceNumber, ['X-CANCEL', 'STORNO-X-CANCEL'], true)));
    checkReceivable(count($cancelEntries) === 2
        && array_sum(array_column($cancelEntries, 'net_amount_credit')) === 0.0
        && array_sum(array_column($cancelEntries, 'vat_credit')) === 0.0, 'Reversal did not net to zero');
    $export = phore_dir("$root/export")->assertDirectory(true);
    $documents->createExport($export, $today, $today);
    $handle = fopen("$root/export/stornos.csv", 'r');
    $header = fgetcsv($handle, escape: '');
    $row = array_combine($header, fgetcsv($handle, escape: ''));
    fclose($handle);
    checkReceivable($row['invoiceNumber'] === 'X-CANCEL' && (float) $row['gross'] === -119.0,
        'Cancellation export missing');
    checkReceivable(file_get_contents("$root/export/" . $row['originalFile']) === 'test original',
        'Original document missing from cancellation export');

    // Eine spätere Zahlung zur stornierten Rechnung bleibt unzugeordnet.
    $latePayments = $manager->payments();
    $latePayments->addObject(new PaymentsEntity(
        'P-CANCELLED', 'BANK', $today, 119.0, 'EUR', 119.0, 'EUR', 'Musterfirma', 'DE123', 'Re X-CANCEL',
    ));
    $latePayments->save();
    $manager->rebuildAutomatic();
    $manager->rebuildAutomatic();
    checkReceivable($manager->bookings()->paymentCents('P-CANCELLED') === 0, 'Cancelled invoice auto-booked');

    // Kleinbetragsausbuchung: bereits gebuchte und neu vorgeschlagene Teilzahlungen.
    $makeInvoice('X-DIFF', 1000.00, $today);
    $makeInvoice('X-DIFF-5', 200.00, $today);
    $makeInvoice('X-DIFF-OVER', 1000.00, $today);
    $makeInvoice('X-DIFF-NONE', 1000.00, $today);
    $makeInvoice('X-DIFF-NEW', 100.00, $today);
    $makeInvoice('X-SMALL-AUTO', 200.00, $today);
    $payments = $manager->payments();
    foreach ([
        ['P-DIFF', 990.00, 'Re X-DIFF'],
        ['P-DIFF-5', 190.00, 'Re X-DIFF-5'],
        ['P-DIFF-OVER', 989.99, 'Re X-DIFF-OVER'],
        ['P-DIFF-NEW', 96.00, 'Abweichender Text'],
        ['P-SMALL-AUTO', 190.01, 'Re X-SMALL-AUTO'],
    ] as [$id, $amount, $reference]) {
        $payments->addObject(new PaymentsEntity(
            $id, 'BANK', $today, $amount, 'EUR', $amount, 'EUR', 'Musterfirma', 'DE123', $reference,
        ));
    }
    $payments->save();
    foreach ([
        ['X-DIFF', 'P-DIFF', 990.00],
        ['X-DIFF-5', 'P-DIFF-5', 190.00],
        ['X-DIFF-OVER', 'P-DIFF-OVER', 989.99],
    ] as [$number, $id, $amount]) {
        $manager->commitManual($number, [['paymentId' => $id, 'amount' => $amount]]);
    }
    $manager->rebuildAutomatic();
    $autoProposal = $manager->suggestPaymentDifference('X-SMALL-AUTO', []);
    checkReceivable(count($autoProposal) === 1 && $autoProposal[0]['amount'] === '9.99',
        'Automatic partial payment below 5% did not qualify');
    $before = hash_file('sha256', $bookingsPath);
    $proposal = $manager->suggestPaymentDifference('X-DIFF', []);
    checkReceivable(count($proposal) === 1 && $proposal[0]['amount'] === '10.00'
        && $proposal[0]['internalAccount'] === BookingEntity::PAYMENT_DIFFERENCE, 'EUR 10 boundary rejected');
    checkReceivable($manager->suggestPaymentDifference('X-DIFF-5', []) === [], 'Exactly 5% accepted');
    checkReceivable($manager->suggestPaymentDifference('X-DIFF-OVER', []) === [], 'EUR 10.01 accepted');
    checkReceivable($manager->suggestPaymentDifference('X-DIFF-NONE', []) === [], 'Unpaid invoice written off');
    expectInvalidReceivable(fn () => $manager->commitManual('X-DIFF-5', $proposal), 'Commit accepted 5%');
    expectInvalidReceivable(fn () => $manager->commitManual('X-DIFF-OVER', $proposal), 'Commit accepted partial write-off');
    expectInvalidReceivable(fn () => $manager->commitManual('X-DIFF-NONE', $proposal), 'Commit accepted unpaid invoice');
    expectInvalidReceivable(fn () => $manager->commitManual('X-DIFF', [
        [...$proposal[0], 'amount' => '9.99'],
    ]), 'Commit accepted inexact difference');
    $aiTools = new BookingToolSet($manager, 'X-DIFF');
    expectInvalidReceivable(fn () => $aiTools->setBookingProposal(json_encode($proposal, JSON_THROW_ON_ERROR)),
        'AI directly proposed payment difference');
    checkReceivable(hash_file('sha256', $bookingsPath) === $before, 'Preview or rejected proposal wrote CSV');

    $manager->commitManual('X-DIFF', $proposal);
    $manager->commitManual('X-SMALL-AUTO', $autoProposal);
    $balance = $manager->balance($manager->document('X-DIFF'), $manager->bookings());
    checkReceivable($balance['bankCents'] === 99000 && $balance['internalCents'] === 1000
        && $balance['remainingCents'] === 0, 'Difference mixed with bank or left open');
    checkReceivable($manager->suggestPaymentDifference('X-DIFF', []) === [], 'Repeated write-off suggested');
    expectInvalidReceivable(fn () => $manager->commitManual('X-DIFF', $proposal), 'Double write-off accepted');

    $new = $manager->suggestPaymentDifference('X-DIFF-NEW', [
        ['paymentId' => 'P-DIFF-NEW', 'amount' => 96.00],
    ]);
    checkReceivable(count($new) === 2 && $new[1]['amount'] === '4.00', 'New bank proposal not supplemented');
    $manager->commitManual('X-DIFF-NEW', $new);
    $manager->rebuildAutomatic();
    $manager->rebuildAutomatic();
    checkReceivable($manager->balance($manager->document('X-DIFF'), $manager->bookings())['remainingCents'] === 0,
        'Confirmed difference lost on scan');

    $autoBalance = $manager->balance($manager->document('X-SMALL-AUTO'), $manager->bookings());
    checkReceivable($autoBalance['bankCents'] === 19001 && $autoBalance['internalCents'] === 999
        && $autoBalance['remainingCents'] === 0, 'Automatic partial payment lost on rebuild');

    // Nachzahlung bleibt zunächst verfügbar; Rücknahme erhält die Exporthistorie.
    $payments = $manager->payments();
    $payments->addObject(new PaymentsEntity(
        'P-DIFF-LATE', 'BANK', $today, 10.00, 'EUR', 10.00, 'EUR', 'Musterfirma', 'DE123', 'Re X-DIFF',
    ));
    $payments->save();
    $manager->rebuildAutomatic();
    checkReceivable($manager->bookings()->paymentCents('P-DIFF-LATE') === 0, 'Late payment consumed before reversal');
    $manager->undoPaymentDifference('X-DIFF', 'Nachzahlung');
    expectInvalidReceivable(fn () => $manager->undoPaymentDifference('X-DIFF', 'Again'), 'Double reversal accepted');
    $manager->commitManual('X-DIFF', [['paymentId' => 'P-DIFF-LATE', 'amount' => 10.00]]);
    $balance = $manager->balance($manager->document('X-DIFF'), $manager->bookings());
    checkReceivable($balance['bankCents'] === 100000 && $balance['internalCents'] === 0
        && $balance['remainingCents'] === 0, 'Late payment not fully settled');
    $differences = $manager->paymentDifferenceExport($today, $today);
    checkReceivable(count($differences) === 4 && $manager->paymentDifferenceExport('1900-01-01', '1900-12-31') === [],
        'Difference export period or reversal missing');
    $amounts = array_column($differences, 'amount');
    sort($amounts, SORT_STRING);
    checkReceivable($amounts === ['-10.00', '10.00', '4.00', '9.99'], 'Incorrect exported signed differences');

    // CLI-Binding der tatsächlichen Action-Signatur, ohne Provider oder produktive Daten.
    $method = new ReflectionMethod(Tax::class, 'autobuchung');
    $command = T_Command::CreateFromReflection($method);
    $capture = new class {
        public array $received = [];

        public function autobuchung(?string $year, array $argv): void
        {
            $this->received = [$year, $argv];
        }
    };
    foreach ([
        [[], [null, []]],
        [['--year', '2026'], ['2026', []]],
        [['--year=2026'], ['2026', []]],
        [['X-12345'], [null, ['X-12345']]],
        [['2026'], [null, ['2026']]],
    ] as [$options, $expected]) {
        $arguments = [];
        $command->dispatch($options, $arguments, $capture);
        checkReceivable($capture->received === $expected, 'Incorrect autobuchung CLI argument binding');
    }
    // Ungültige Selektoren müssen vor Zugriff auf die Buchhaltungsdaten abgewiesen werden.
    $tax = (new ReflectionClass(Tax::class))->newInstanceWithoutConstructor();
    expectInvalidReceivable(fn () => $tax->autobuchung(), 'Missing selector accepted');
    expectInvalidReceivable(fn () => $tax->autobuchung(argv: ['X-1', 'X-2']), 'Multiple invoice selectors accepted');
    expectInvalidReceivable(fn () => $tax->autobuchung(year: '2026', argv: ['X-1']), 'Combined filters accepted');
    expectInvalidReceivable(fn () => $tax->autobuchung(year: '26'), 'Invalid year accepted');
    expectInvalidReceivable(fn () => $tax->autobuchung(year: ''), 'Empty year accepted');
    expectInvalidReceivable(fn () => $tax->autobuchung(argv: ['']), 'Empty invoice selector accepted');

    // Sammelmodus: Jahresfilter der Zahlungsliste, kein Dialog ohne Änderung.
    $makeInvoice('X-BATCH-NONE', 200.00, '2090-01-01');
    $makeInvoice('X-BATCH-ZERO', 200.00, '2090-01-01');
    $makeInvoice('X-BATCH-BOOK', 100.00, '2090-01-02');
    $makeInvoice('X-BATCH-SKIP', 100.00, '2090-01-03');
    $makeInvoice('X-BATCH-ABORT', 100.00, '2090-01-04');
    $makeInvoice('X-BATCH-AFTER', 100.00, '2090-01-05');
    $payments = $manager->payments();
    foreach (['BOOK', 'SKIP', 'ABORT'] as $suffix) {
        $payments->addObject(new PaymentsEntity(
            "P-BATCH-$suffix", 'BANK', '2090-02-01', 96.00, 'EUR', 96.00, 'EUR',
            'Musterfirma', 'DE123', 'Abweichender Text',
        ));
    }
    foreach ([['P-BATCH-ZERO-IN', 10.00], ['P-BATCH-ZERO-OUT', -10.00]] as [$id, $amount]) {
        $payments->addObject(new PaymentsEntity(
            $id, 'BANK', '2090-02-01', $amount, 'EUR', $amount, 'EUR',
            'Musterfirma', 'DE123', 'Abweichender Text',
        ));
    }
    $payments->save();
    $batchRows = $list->getList('outbound', '2090', onlyOpen: true);
    checkReceivable(count($batchRows) === 6, 'Batch year filter');
    $byNumber = array_column($batchRows, null, 'Invoice Id');
    $batchRows = array_map(static fn (string $suffix): array => $byNumber["X-BATCH-$suffix"],
        ['NONE', 'ZERO', 'BOOK', 'SKIP', 'ABORT', 'AFTER']);
    $searched = [];
    $prompts = [];
    $answers = ['', '/skip', '/abort'];
    $console = new BookingConsole(
        $manager,
        search: static function (BookingToolSet $tools, string $instruction) use (&$searched): string {
            $doc = json_decode($tools->getDocument(), true, flags: JSON_THROW_ON_ERROR);
            $number = $doc['invoiceNumber'];
            $searched[] = $number;
            if (in_array($number, ['X-BATCH-BOOK', 'X-BATCH-SKIP', 'X-BATCH-ABORT'], true)) {
                $tools->setBookingProposal(json_encode([[
                    'paymentId' => str_replace('X-', 'P-', $number), 'amount' => '96.00',
                ]], JSON_THROW_ON_ERROR));
            }
            if ($number === 'X-BATCH-ZERO') {
                $tools->setBookingProposal('[{"paymentId":"P-BATCH-ZERO-IN","amount":"10.00"},'
                    . '{"paymentId":"P-BATCH-ZERO-OUT","amount":"-10.00"}]');
            }
            return 'AI answer for ' . $number;
        },
        read: static function (string $prompt) use (&$prompts, &$answers): string|false {
            $prompts[] = $prompt;
            return array_shift($answers) ?? false;
        },
    );
    ob_start();
    try {
        $console->runBatch($batchRows, '2090');
        $output = ob_get_contents();
    } finally {
        ob_end_clean();
    }
    checkReceivable($searched === ['X-BATCH-NONE', 'X-BATCH-ZERO', 'X-BATCH-BOOK', 'X-BATCH-SKIP', 'X-BATCH-ABORT'],
        'Batch did not skip empty proposal or stop on abort');
    checkReceivable(count($prompts) === 3 && $answers === [], 'Batch opened a dialog without proposal');
    checkReceivable(str_contains($output, '[1/6] Checking X-BATCH-NONE | Musterfirma | 2090-01-01')
        && str_contains($output, 'Offen: 200.00 EUR -> Kein neuer Zahlungseingang festgestellt')
        && !str_contains($output, 'AI answer for X-BATCH-NONE')
        && !str_contains($output, 'AI answer for X-BATCH-ZERO')
        && str_contains($output, 'Abgebrochen: 5/6 geprüft | 1 gebucht | 2 unverändert | 1 übersprungen'),
        'Batch log is not compact or summary is incorrect');
    $batchBalance = $manager->balance($manager->document('X-BATCH-BOOK'), $manager->bookings());
    checkReceivable($batchBalance['remainingCents'] === 0 && $batchBalance['internalCents'] === 400,
        'Confirmed batch proposal did not include payment difference');
    foreach (['NONE', 'ZERO', 'SKIP', 'ABORT', 'AFTER'] as $suffix) {
        checkReceivable($manager->bookings()->forInvoice("X-BATCH-$suffix") === [],
            "Batch stored unconfirmed proposal $suffix");
    }
    checkReceivable(count($list->getList('outbound', '2090', onlyOpen: true)) === 5,
        'Settled batch invoice still in open list');

    // Eingangsrechnungen mit Teilzahlungen und getrenntem Zahlungsrest.
    $makeInvoice('IN-NEW-123', 50, direction: 'inbound');
    $makeInvoice('', 25, direction: 'inbound', file: 'inbound-without-number.pdf');
    checkReceivable($inboundManager->document('inbound-without-number.pdf')->invoiceNumber === '',
        'Numberless inbound invoice could not be loaded by path');
    $newPayments = $manager->payments();
    $newPayments->addObject(new PaymentsEntity(
        'P-IN-NEW', 'BANK', '2026-01-07', -20, 'EUR', -20, 'EUR',
        'Sender', 'DE456', 'Re IN-NEW-123',
    ));
    $newPayments->save();
    $inboundScan = $inboundManager->scanAutomatic();
    checkReceivable(count($inboundScan['added']) === 1, 'Inbound automatic booking missing');
    $inboundBalance = $inboundManager->balance(
        $inboundManager->document('IN-NEW-123.pdf'), $inboundManager->bookings(),
    );
    checkReceivable($inboundBalance['bankCents'] === -2000 && $inboundBalance['remainingCents'] === 3000,
        'Inbound partial payment balance incorrect');
    checkReceivable($inboundManager->scanAutomatic()['added'] === [], 'Inbound scan not idempotent');

    echo "ReceivableBookingsTest OK\n";
} finally {
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($iterator as $entry) {
        $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($root);
}
