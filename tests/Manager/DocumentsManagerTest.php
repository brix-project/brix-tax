<?php

declare(strict_types=1);

$autoload = dirname(__DIR__, 2) . '/vendor/autoload.php';
require is_file($autoload) ? $autoload : dirname(__DIR__, 4) . '/autoload.php';

use Brix\Tax\Manager\DocumentsManager;
use Brix\Tax\Tables\Payments\PaymentsEntity;
use Brix\Tax\Tables\Payments\PaymentsTable;
use Brix\Tax\Type\T_TaxMeta;

$paymentsFile = tempnam(sys_get_temp_dir(), 'documents-manager-test-');
unlink($paymentsFile);
$payments = new PaymentsTable(PaymentsEntity::class, $paymentsFile);

$assignedPayment = new PaymentsEntity('P-ASSIGNED-2026', 'TEST', '2026-07-14', -2591.82, 'EUR', -2591.82, 'EUR', 'Roland Distl', 'DE123', 'Re X-629 v. 07.07.26');
$assignedPayment->invoiceFile = '2026/_leuffen/2026-07-07__X629.pdf';
$payments->addObject($assignedPayment);

$otherPayment = new PaymentsEntity('P-OTHER-2026', 'TEST', '2026-07-15', -2591.82, 'EUR', -2591.82, 'EUR', 'Other', 'DE456', 'Re X-629');
$otherPayment->invoiceFile = '2026/other.pdf';
$payments->addObject($otherPayment);
$newPayment = new PaymentsEntity('P-NEW-2026', 'TEST', '2026-07-16', -10.0, 'EUR', -10.0, 'EUR', 'Roland Distl', 'DE123', 'Re X-629');
$payments->addObject($newPayment);
$payments->save();

$managerReflection = new ReflectionClass(DocumentsManager::class);
$manager = $managerReflection->newInstanceWithoutConstructor();
$paymentsProperty = $managerReflection->getProperty('paymentsTable');
$paymentsProperty->setValue($manager, $payments);

$meta = new T_TaxMeta();
$meta->invoiceNumber = 'X-629';
$meta->invoiceDate = '2026-07-07';
$meta->invoiceTotal = 2591.82;
$meta->direction = 'inbound';
$meta->file = '2026/_leuffen/2026-07-07__X629.pdf';

$connectPayments = $managerReflection->getMethod('connectPayments');
$connectPayments->invoke($manager, $meta);
$connectPayments->invoke($manager, $meta);

assert(!property_exists($meta, 'payments'));
assert($newPayment->invoiceFile === $meta->file);
assert($assignedPayment->invoiceFile === $meta->file);
assert($assignedPayment->amount === -2591.82);
assert($otherPayment->invoiceFile === '2026/other.pdf');

// Ausgangsrechnungen dürfen nicht mehr direkt im Beleg verknüpft werden.
$outbound = clone $meta;
$outbound->direction = 'outbound';
$outbound->file = '2026/outbound.pdf';
$connectPayments->invoke($manager, $outbound);
assert($newPayment->invoiceFile === $meta->file);

unlink($paymentsFile);
echo "DocumentsManagerTest OK\n";
