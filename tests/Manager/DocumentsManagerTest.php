<?php

declare(strict_types=1);

$autoload = dirname(__DIR__, 2) . '/vendor/autoload.php';
require is_file($autoload) ? $autoload : dirname(__DIR__, 4) . '/autoload.php';

use Brix\Tax\Manager\DocumentsManager;
use Brix\Tax\Tax;

$manager = new ReflectionClass(DocumentsManager::class);
foreach (['paymentsTable', 'receivables', 'outboundBookings'] as $property) {
    assert(!$manager->hasProperty($property), "Document scan still owns $property");
}
assert(!$manager->hasMethod('connectPayments'));
assert($manager->getMethod('scan')->getNumberOfParameters() === 0);
assert((new ReflectionMethod(Tax::class, 'scan'))->getNumberOfParameters() === 0);
echo "DocumentsManagerTest OK\n";
