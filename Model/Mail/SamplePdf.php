<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Mail;

use Magento\Framework\Exception\LocalizedException;
use Symfony\Component\Mime\Part\DataPart;

/** A single synthetic page. No template text or customer input enters the PDF stream. */
final class SamplePdf
{
    private const LABELS = [
        'invoice' => 'Invoice', 'shipment' => 'Packing slip', 'creditmemo' => 'Credit memo',
    ];

    public static function part(string $kind): DataPart
    {
        if (!isset(self::LABELS[$kind])) {
            throw new LocalizedException(__('Choose a sample document.'));
        }
        $title = self::LABELS[$kind];
        $line = match ($kind) {
            'shipment' => '2 x Canvas tote    SKU TOTE-01',
            'creditmemo' => '1 x Canvas tote    Refund USD 11.90',
            default => '2 x Canvas tote    USD 24.00    Grand total USD 28.80',
        };
        $stream = "BT /F1 23 Tf 52 740 Td (SAMPLE - $title) Tj /F1 13 Tf 0 -52 Td "
            . "(Example order 100000123) Tj 0 -38 Td ($line) Tj 0 -72 Td (For layout testing only. No payment is due.) Tj ET\n";
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Count 1 /Kids [3 0 R] >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>',
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
            '<< /Length ' . strlen($stream) . " >>\nstream\n" . $stream . 'endstream',
        ];
        $pdf = "%PDF-1.4\n";
        $index = "xref\n0 6\n0000000000 65535 f \n";
        foreach ($objects as $i => $object) {
            $index .= sprintf("%010d 00000 n \n", strlen($pdf));
            $pdf .= ($i + 1) . " 0 obj\n$object\nendobj\n";
        }
        $pdf .= $index . "trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n" . strlen($pdf) . "\n%%EOF\n";
        return new DataPart($pdf, 'sample-' . $kind . '.pdf', 'application/pdf');
    }
}
