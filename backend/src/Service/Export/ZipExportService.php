<?php

namespace App\Service\Export;

use App\Entity\Invoice;
use App\Service\InvoiceXmlResolver;
use App\Service\PdfGeneratorService;
use League\Flysystem\FilesystemOperator;

class ZipExportService
{
    public function __construct(
        private readonly FilesystemOperator $defaultStorage,
        private readonly PdfGeneratorService $pdfGenerator,
        private readonly InvoiceXmlResolver $xmlResolver,
    ) {}

    /**
     * @param Invoice[] $invoices
     */
    public function generate(array $invoices): string
    {
        $tmpFile = $this->generateToFile($invoices);

        $content = file_get_contents($tmpFile);
        unlink($tmpFile);

        return $content === false ? '' : $content;
    }

    /**
     * Writes the archive to a temporary file and returns its path, so a caller can stream
     * it instead of holding it in memory. The caller deletes the file.
     *
     * @param iterable<Invoice> $invoices
     */
    public function generateToFile(iterable $invoices): string
    {
        $base = tempnam(sys_get_temp_dir(), 'invoice_export_');
        $tmpFile = $base . '.zip';
        @unlink($base);
        $zip = new \ZipArchive();

        if ($zip->open($tmpFile, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('Failed to create ZIP archive');
        }

        foreach ($invoices as $invoice) {
            $prefix = $this->sanitizeFilename($invoice->getNumber() ?? (string) $invoice->getId());

            // Add XML
            $xml = $this->getXmlContent($invoice);
            if ($xml) {
                $zip->addFromString("{$prefix}/{$prefix}.xml", $xml);
            }

            // Add the ANAF signature, under the extension it was stored with (the e-Factura
            // download holds an XML signature, archived as .sig.xml).
            $sigPath = $invoice->getSignaturePath();
            if ($sigPath && $this->defaultStorage->fileExists($sigPath)) {
                $sigExt = str_ends_with(strtolower($sigPath), '.xml') ? 'sig.xml' : 'p7s';
                $zip->addFromString("{$prefix}/{$prefix}.{$sigExt}", $this->defaultStorage->read($sigPath));
            }

            // Add PDF (generate from XML if not cached)
            $pdf = $this->getPdfContent($invoice, $xml);
            if ($pdf) {
                $zip->addFromString("{$prefix}/{$prefix}.pdf", $pdf);
            }
        }

        $zip->close();

        // ZipArchive writes nothing for an archive without entries.
        if (!file_exists($tmpFile)) {
            touch($tmpFile);
        }

        return $tmpFile;
    }

    private function getXmlContent(Invoice $invoice): ?string
    {
        return $this->xmlResolver->resolve($invoice);
    }

    private function getPdfContent(Invoice $invoice, ?string $xml): ?string
    {
        // Try cached PDF first
        $pdfPath = $invoice->getPdfPath();
        if ($pdfPath && $this->defaultStorage->fileExists($pdfPath)) {
            return $this->defaultStorage->read($pdfPath);
        }

        // Generate from XML
        if ($xml) {
            try {
                return $this->pdfGenerator->generatePdf($xml);
            } catch (\Throwable) {
                return null;
            }
        }

        return null;
    }

    private function sanitizeFilename(string $name): string
    {
        return preg_replace('/[^a-zA-Z0-9_\-]/', '_', $name);
    }
}
