<?php
declare(strict_types=1);

namespace Documents\Lib;

use Cake\ORM\TableRegistry;
use Documents\Model\Entity\Invoice;
use Endroid\QrCode\Encoding\Encoding;
use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\QrCode;
use LogicException;

class DocumentsUpnQr
{
    /**
     * Generates UpnQr code for specified document
     *
     * @param \Documents\Model\Entity\Invoice|string $invoice Invoice with issuer and receiver, or its ID.
     * @param float|null $amount Current payable amount, including unsaved edits in a preview.
     * @return string
     */
    public static function generateUpnQr(Invoice|string $invoice, ?float $amount = null): string
    {
        if (is_string($invoice)) {
            $invoice = TableRegistry::getTableLocator()->get('Documents.Invoices')
                ->get($invoice, contain: ['Receivers', 'Issuers']);
        }
        if (!$invoice instanceof Invoice) {
            throw new LogicException('Expected an invoice for the payment code.');
        }
        $amount ??= $invoice->outstanding();
        if ($amount <= 0) {
            return '';
        }
        $qrDelim = chr(10);
        $qrData = [
            'vodilni_slog' => 'UPNQR',
            'iban_placnika' => '',
            'polog' => '',
            'dvig' => '',
            'referenca_placnika' => '',
            'ime_placnika' => mb_substr($invoice->receiver->title ?? '', 0, 33),
            'ulica_placnika' => mb_substr($invoice->receiver->street ?? '', 0, 33),
            'kraj_placnika' => mb_substr($invoice->receiver->city ?? '', 0, 33),
            'znesek' => sprintf('%011d', round($amount * 100)),
            'datum_placila' => '',
            'nujno' => '',
            'koda_namena' => $invoice->pmt_sepa_type,
            'namen_placila' => mb_substr($invoice->title ?? '', 0, 42),
            'rok_placila' => $invoice->dat_expire?->i18nFormat('dd.MM.yyyy') ?? '',
            'iban_prejemnika' => $invoice->issuer->iban,
            // SI: prefix, two digit model and up to 22 characters of content (26 in total)
            'referenca_prejemnika' => mb_substr(
                ($invoice->pmt_type ?? '') . ($invoice->pmt_module ?? '') . ($invoice->pmt_ref ?? ''),
                0,
                SiReference::MAX_LENGTH,
            ),
            'ime_prejemnika' => mb_substr($invoice->issuer->title ?? '', 0, 33),
            'ulica_prejemnika' => mb_substr($invoice->issuer->street ?? '', 0, 33),
            'kraj_prejemnika' => mb_substr($invoice->issuer->city ?? '', 0, 33),
        ];

        $checksum = 0;
        foreach ($qrData as $field) {
            $checksum += mb_strlen($field . $qrDelim);
        }
        $qrData['kontrolna_vsota'] = sprintf('%03d', $checksum) . $qrDelim;

        // Combine data to single string
        $qrString = implode($qrDelim, $qrData);

        // Endroid accepts UTF-8 and converts the payload to ISO-8859-2 with ECI 4.
        $qrCode = new QrCode(
            data: $qrString,
            encoding: new Encoding('ISO-8859-2'),
            errorCorrectionLevel: ErrorCorrectionLevel::Medium,
            size: 77,
            margin: 0,
        );

        return (new UpnQrGifWriter())->write($qrCode)->getString();
    }
}
