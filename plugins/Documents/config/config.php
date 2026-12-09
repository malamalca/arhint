<?php

use Cake\I18n\I18n;

$banks = [];
$banksFile = dirname(__FILE__) . DS . I18n::getLocale() . DS . 'banks.php';
if (file_exists($banksFile)) {
    include $banksFile;
}

$sepaTypes = [];
$sepaTypesFile = dirname(__FILE__) . DS . I18n::getLocale() . DS . 'sepa_types.php';
if (file_exists($sepaTypesFile)) {
    include $sepaTypesFile;
}

$documentTypes = [];
$documentTypesFile = dirname(__FILE__) . DS . I18n::getLocale() . DS . 'document_types.php';
if (file_exists($documentTypesFile)) {
    include $documentTypesFile;
} else {
    include dirname(__FILE__) . DS . 'document_types.php';
}

return ['Documents' => [
    'uploadFolder' => dirname(APP) . DS . 'uploads' . DS . 'Documents',
    'enableScan' => false,
    // Import of unread e-mails as received documents (Documents\Lib\MailFetch), hourly from `bin/cake hourly`
    // or by hand with `bin/cake documents mail_fetch`. Set the mailbox in config/app_local.php.
    'mailFetch' => [
        'enabled' => false,
        'host' => null,
        'port' => 993,
        // 'SSL', 'TLS' (STARTTLS) or false
        'ssl' => 'SSL',
        'folder' => 'INBOX',
        'username' => null,
        'password' => null,
        // false accepts any certificate (imap `novalidate-cert`)
        'verifyCert' => true,
        'timeout' => 30,
        // counter of kind Documents for the new documents
        'counterId' => null,
        // user whose company receives the mail and owns the documents
        'userId' => null,
        // most messages in one run
        'limit' => 50,
    ],
    'banks' => $banks,
    'sepaTypes' => $sepaTypes,
    'documentTypes' => $documentTypes,
    'pdfEngine' => 'WKHTML2PDF',
    'WKHTML2PDF' => [
        'binary' => 'C:\bin\wkhtmltopdf\bin\wkhtmltopdf.exe',
    ],
    // FURS tax confirmation of invoices (override in config/app_local.php)
    'furs' => [
        'production' => false,
        // total request timeout in seconds
        'timeout' => 30,
        'urls' => [
            'test' => 'https://blagajne-test.fu.gov.si:9002/v1/cash_registers',
            'production' => 'https://blagajne.fu.gov.si:9003/v1/cash_registers',
        ],
        // tax number of the software supplier prefilled on new business premises
        'vendorTaxNo' => null,
        'caFiles' => [
            dirname(__FILE__) . DS . 'furs' . DS . 'si-trust-root.crt',
            dirname(__FILE__) . DS . 'furs' . DS . 'sigov-ca2.crt',
        ],
    ],
]];
