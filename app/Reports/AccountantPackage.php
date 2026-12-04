<?php

namespace App\Reports;

use App\Models\Company;
use App\Models\ReceivedInvoice;
use App\Pdf\InvoicePdf;
use App\Pdf\InvoiceView;
use B4x\Ksef\Exception\KsefException;
use Carbon\CarbonImmutable;
use ZipArchive;

/**
 * Everything an accountant needs for a period in one ZIP: the sales and purchase registers (with KSeF numbers, for the
 * JPK_V7 file), the invoices as KSeF XML and, when asked, as PDF.
 */
final class AccountantPackage
{
    public function __construct(private readonly InvoiceView $view, private readonly InvoicePdf $pdf) {}

    /** Writes the ZIP to a temporary file and returns its path; the caller deletes it. */
    public function build(Company $company, CarbonImmutable $from, CarbonImmutable $to, bool $withPdf, string $locale): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'ksef-package');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);

        $sales = new SalesReport($company);
        $zip->addFromString('sprzedaz.csv', $sales->registerCsv($from, $to));
        $names = [];
        foreach ($sales->invoices($from, $to) as $invoice) {
            if ($invoice->xml === null || $invoice->number === null) {
                continue;
            }
            $base = 'sprzedaz/'.self::unique($names, self::safe($invoice->number));
            $zip->addFromString($base.'.xml', $invoice->xml);
            if ($withPdf) {
                $zip->addFromString($base.'.pdf', $this->pdf->render($this->view->sales($invoice), $locale, $invoice->printSettings()));
            }
        }

        $purchases = $company->receivedInvoices()->whereDate('issue_date', '>=', $from->toDateString())->whereDate('issue_date', '<=', $to->toDateString())->orderBy('issue_date')->orderBy('id')->get();
        $zip->addFromString('zakupy.csv', $this->purchasesCsv($purchases->all()));
        foreach ($purchases as $purchase) {
            $base = 'zakupy/'.self::unique($names, self::safe($purchase->ksef_number));
            $zip->addFromString($base.'.xml', $purchase->xml);
            if ($withPdf) {
                try {
                    $zip->addFromString($base.'.pdf', $this->pdf->render($this->view->purchase($purchase), $locale, $company->defaultTemplateSettings()));
                } catch (KsefException) {
                    // A document this version cannot draw still has its XML in the package.
                }
            }
        }
        $zip->close();

        return $path;
    }

    /**
     * @param  list<ReceivedInvoice>  $purchases
     */
    private function purchasesCsv(array $purchases): string
    {
        $rows = [];
        foreach ($purchases as $p) {
            $rows[] = [$p->number, $p->issue_date->toDateString(), $p->seller_name, $p->seller_nip, $p->currency, $p->gross, $p->due_date?->toDateString(), $p->paid_on?->toDateString(), $p->ksef_number, $p->category];
        }

        return CsvWriter::render(['Number', 'Issue date', 'Seller', 'Seller NIP', 'Currency', 'Gross', 'Due date', 'Paid on', 'KSeF number', 'Category'], $rows);
    }

    private static function safe(string $name): string
    {
        return trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '-', $name), '-');
    }

    /**
     * Two invoices must never land on one file name.
     *
     * @param  array<string, true>  $taken
     */
    private static function unique(array &$taken, string $name): string
    {
        $candidate = $name;
        for ($n = 2; isset($taken[$candidate]); $n++) {
            $candidate = $name.'-'.$n;
        }
        $taken[$candidate] = true;

        return $candidate;
    }
}
