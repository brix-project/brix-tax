<?php

namespace Brix\Tax\Manager;
use Brix\Core\Type\BrixEnv;
use Brix\Tax\Tables\AccountsSuppliers\AccountsSuppliersEntity;
use Brix\Tax\Tables\AccountsSuppliers\AccountsSuppliersTable;
use Brix\Tax\Tables\Bookings\BookingsTable;
use Brix\Tax\Tables\Payments\PaymentsEntity;
use Brix\Tax\Tables\Payments\PaymentsTable;
use Brix\Tax\Type\T_TaxConfig;
use Brix\Tax\Type\T_TaxMeta;
use Lack\Keystore\KeyStore;
use Lack\OpenAi\LackOpenAiFacet;
use Micx\SDK\Docfusion\DocfusionClient;
use Micx\SDK\Docfusion\DocfusionFacade;
use Phore\Cli\Output\Out;
use Phore\FileSystem\PhoreDirectory;
use Phore\FileSystem\PhoreFile;
use Smalot\PdfParser\Parser;

class DocumentsManager
{

    private PhoreDirectory $documentsDir;
    private DocfusionClient $docfusionClient;
    private T_TaxConfig $config;
    private PaymentsTable $paymentsTable;
    private ReceivableBookingsManager $receivables;
    private ?BookingsTable $outboundBookings = null;

    public function __construct(
        private BrixEnv $brixEnv,
        private AccountsSuppliersTable $accountsSuppliersTable
    )
    {

        $this->config = $this->brixEnv->brixConfig->get("tax", T_TaxConfig::class);
        $this->docfusionClient = new DocfusionClient(KeyStore::Get()->getAccessKey("docfusion_subscription"), KeyStore::Get()->getAccessKey("docfusion"));
        $this->documentsDir = $this->brixEnv->rootDir->withRelativePath($this->config->documents_dir)->assertDirectory(true);
        $this->paymentsTable = new PaymentsTable(PaymentsEntity::class, $this->brixEnv->rootDir->withFileName("payments.csv")->touch());
        $this->receivables = new ReceivableBookingsManager(
            $this->documentsDir,
            (string) $this->brixEnv->rootDir->withFileName('payments.csv'),
            (string) $this->brixEnv->rootDir->withFileName(BookingsTable::FILE_NAME),
        );
    }


    private function removeEmptyDirectories($rootDir) {
        foreach (phore_dir($rootDir)->genWalk() as $dir) {
            if ( ! $dir->isDirectory())
                continue;
            if (count($dir->asDirectory()->getListSorted()) === 0) {
                $dir->asDirectory()->rmDir();
                continue;
            }
            $this->removeEmptyDirectories($dir);
        }
    }


    private function idGen(string $input) :string {
        return strtoupper(preg_replace('/[\s\-_.\/]/', '', $input));
    }


    private function connectPayments(T_TaxMeta $meta): void
    {
        if ($meta->direction !== 'inbound') {
            return;
        }
        foreach ($this->paymentsTable->getGenerator() as $curPayment) {
            /* @var $curPayment PaymentsEntity */
            if (($this->outboundBookings?->paymentCents((string) $curPayment->paymentId) ?? 0) !== 0) {
                continue;
            }
            if ($curPayment->date < $meta->invoiceDate) {
                continue;
            }
            if (strlen(trim ($meta->invoiceNumber)) < 4)
                continue; // Invoice number too short

            if ($meta->direction === "inbound" && $curPayment->amount > 0)
                continue;

            if ($meta->direction === "outbound" && $curPayment->amount < 0)
                continue;



            if (strpos($this->idGen($curPayment->references), $this->idGen($meta->invoiceNumber)) === false)
                continue;

            if ($curPayment->invoiceFile !== "" && $curPayment->invoiceFile !== $meta->file)
                continue; // Payment assigned to another invoice

            if ($curPayment->invoiceFile === "") {
                Out::TextSuccess("New Payment found for: $meta->file: " . $curPayment->amount);
            }
            $curPayment->invoiceFile = $meta->file;
            $curPayment->invoiceDiff = $curPayment->amount - $meta->invoiceTotal;
            $this->paymentsTable->save();

        }
    }


    private function indexDocument(string $yamlFile) {
        $origFile = preg_replace("/\.tax\.yml$/", "", $yamlFile);
        $origFileExt = pathinfo($origFile, PATHINFO_EXTENSION);

        $yamlFile = phore_file($yamlFile);


        $data = $yamlFile->get_yaml(T_TaxMeta::class);
        // Determine direction
        if ($this->config->my_vat_id === $data->senderVatNumber) {
            $data->direction = "outbound";
        } else {
            $data->direction = "inbound";
        }

        // Validate Sums
        $sum = $data->invoiceNet + $data->invoiceVatTotal;
        if (number_format($sum, 2) != number_format($data->invoiceTotal, 2)) {
            Out::TextDanger("Sum mismatch: $sum != {$data->invoiceTotal} for **$yamlFile**");
        }


        // Query for VAT ID
        $supplier = $this->accountsSuppliersTable->getSupplierByVatNr($data->senderVatNumber);
        if ($supplier === null) {
            $supplier = new AccountsSuppliersEntity(supplierId: null, name: $data->senderName, vatId: $data->senderVatNumber, lastSeen: date("Y-m-d", strtotime($data->invoiceDate)));
            $supplier->supplierId = $supplier->getNewSupplierId($this->accountsSuppliersTable, $data->senderName);
            $this->accountsSuppliersTable->addObject($supplier);
            $this->accountsSuppliersTable->sort("supplierId");
            $this->accountsSuppliersTable->save();
            Out::TextSuccess("Added new supplier: " . $supplier->supplierId);
        }
        $origFileExt = strtolower($origFileExt);
        $invYear = date("Y", strtotime($data->invoiceDate));
        $invDate = date("Y-m-d", strtotime($data->invoiceDate));
        $invoiceNumberSlug = preg_replace("/[^a-zA-Z0-9]/", "", $data->invoiceNumber);
        $relTargetOrigFile = "{$invYear}/{$supplier->supplierId}/{$invDate}__{$invoiceNumberSlug}.{$origFileExt}";
        $targetOrigFile = "{$this->brixEnv->rootDir}/{$this->config->documents_dir}/{$relTargetOrigFile}";
        $targetMetaFile = $targetOrigFile . ".tax.yml";

        //Out::TextInfo("Moving: $origFile -> $targetOrigFile");
        phore_file($targetOrigFile)->getDirname()->assertDirectory(true);
        phore_file($origFile)->rename($targetOrigFile);

        $data->file = $relTargetOrigFile;
        if ($data->direction === 'inbound') {
            $this->connectPayments($data);
        }
        $yamlFile->set_yaml((array) $data);

        phore_file($yamlFile)->rename($targetMetaFile);


    }

    public function scan(bool $resetConnections = false) {

        $this->outboundBookings = $this->receivables->bookings();
        if ($resetConnections) {
            Out::TextWarning("Resetting inbound legacy connections.");
            $inboundFiles = [];
            foreach ($this->documentsDir->genWalk('*.tax.yml', true) as $file) {
                $meta = phore_file($file)->get_yaml(T_TaxMeta::class);
                if ($meta->senderVatNumber !== $this->config->my_vat_id) {
                    $inboundFiles[$meta->file] = true;
                }
            }
            foreach ($this->paymentsTable->getGenerator() as $curPayment) {
                if (isset($inboundFiles[$curPayment->invoiceFile])) {
                    $curPayment->invoiceFile = "";
                    $curPayment->invoiceDiff = null;
                }
            }
            $this->paymentsTable->save();
        }

        Out::TextInfo("Scanning documents in: " . $this->documentsDir);
        $i = 0;
        $iNew = 0;
        foreach ($this->documentsDir->genWalk("*.*", true) as $file) {
            if ( ! preg_match("/\.(pdf|docx|doc|jpg|png|jpeg)$/i", $file)) {
                continue;
            }
            $metaFile = phore_file($file . ".tax.yml");
            if ($metaFile->exists()) {
                $this->indexDocument($metaFile);
                $i++;
                continue;
            }

            Out::TextInfo("Scanning: $file");
            $data = $this->scanSingleFile($file);

            if ($data === null) {
                Out::TextDanger("No meta data found for: $file");
                continue;
            }
            $iNew++;
            $this->indexDocument($metaFile);

        }
        Out::TextSuccess("Scanned $i documents. Found $iNew new documents.");
        $this->accountsSuppliersTable->sort("supplierId");
        $this->accountsSuppliersTable->save();
        $this->removeEmptyDirectories($this->brixEnv->rootDir->withRelativePath($this->config->documents_dir));
        $result = $this->receivables->scanAutomatic();
        Out::TextSuccess(count($result['added']) . ' automatic outbound bookings added.');
    }


    private function scanSingleFile(string|PhoreFile $file) : ?T_TaxMeta
    {
        $file = phore_file($file);

        $metaFile = phore_file($file . ".tax.yml");
        if ($metaFile->exists()) {
            return null;
        }


        $docfusionFacade = new DocfusionFacade($this->docfusionClient);



        $taxConfig = $docfusionFacade->promptFileWithCast($file->getUri(), cast: T_TaxMeta::class);


        // Stornos werden ausschließlich durch den Operator gesetzt, nicht durch Docfusion.
        $taxConfig->cancelledAt = null;
        $taxConfig->cancellationReason = null;
        $taxConfig->file = $file->getUri();

        $metaFile->set_yaml((array)$taxConfig);
        return $taxConfig;
    }


    public function getJournalManager(?string $from = null, ?string $till = null) : JournalManager {
        $j =  new JournalManager();
        foreach ($this->documentsDir->genWalk("*.tax.yml", true) as $doc) {
            $meta = phore_file($doc)->get_yaml(T_TaxMeta::class);
            $j->addEntry($meta, $from, $till);
        }
        return $j;
    }


    public function createExport(PhoreDirectory $exportDir, $fromDate, $tillDate) {
        $targetOutbound = $exportDir->withRelativePath("outbound")->assertDirectory(true);
        $targetInbound = $exportDir->withRelativePath("inbound")->assertDirectory(true);
        $targetCancellations = $exportDir->withRelativePath('stornos')->assertDirectory(true);
        $cancellations = [];
        foreach ($this->documentsDir->genWalk("*.tax.yml", true) as $doc) {
            $meta = phore_file($doc)->get_yaml(T_TaxMeta::class);
            // Stornobelege nach Stornodatum exportieren, auch wenn die Rechnung aus einem Vorjahr stammt.
            if ($meta->cancelledAt !== null
                && $meta->cancelledAt >= $fromDate && $meta->cancelledAt <= $tillDate) {
                $source = $this->documentsDir->withRelativePath($meta->file)->asFile();
                $name = $meta->invoiceDate . '__' . phore_slugify($meta->invoiceNumber)
                    . '__' . substr(sha1($meta->file), 0, 12);
                $target = $targetCancellations->withFileName($name, phore_file($meta->file)->getExtension());
                $source->copyTo($target);
                $cancellations[] = [
                    'invoiceNumber' => $meta->invoiceNumber,
                    'invoiceDate' => $meta->invoiceDate,
                    'cancelledAt' => $meta->cancelledAt,
                    'recipient' => $meta->recipientName,
                    'net' => -$meta->invoiceNet,
                    'vat' => -$meta->invoiceVatTotal,
                    'gross' => -$meta->invoiceTotal,
                    'currency' => $meta->invoiceCurrency,
                    'reason' => $meta->cancellationReason,
                    'originalFile' => 'stornos/' . basename((string) $target),
                ];
            }

            if ($meta->invoiceDate < $fromDate || $meta->invoiceDate > $tillDate)
                continue;            
            $targetDir = $targetInbound;
            if ($meta->direction === "outbound")
                $targetDir = $targetOutbound;
            
            $targetFileName = $meta->invoiceDate . "__" . phore_slugify($meta->invoiceNumber);
            
            $this->documentsDir->withRelativePath($meta->file)->asFile()->copyTo($targetDir->withFileName($targetFileName, phore_file($meta->file)->getExtension()));
        }
        usort($cancellations, static fn (array $a, array $b): int =>
            [$a['cancelledAt'], $a['invoiceNumber']] <=> [$b['cancelledAt'], $b['invoiceNumber']]);
        $exportDir->withFileName('stornos.csv')->set_csv($cancellations, [
            'invoiceNumber', 'invoiceDate', 'cancelledAt', 'recipient', 'net', 'vat',
            'gross', 'currency', 'reason', 'originalFile',
        ]);
    }


}
