<?php
declare(strict_types=1);

namespace Documents\Lib;

use App\Lib\LilPdfFactory;
use Cake\Core\Configure;
use Cake\Core\Plugin;
use Cake\Event\Event;
use Cake\Event\EventManager;
use Cake\Http\Response;
use Cake\ORM\Query\SelectQuery;
use Cake\ORM\TableRegistry;
use Cake\View\View;
use Cake\View\XmlView;
use Documents\Model\Entity\Invoice;
use DOMDocument;
use InvalidArgumentException;
use XSLTProcessor;

class InvoicesExport
{
    /**
     * @var string $lastError
     */
    public ?string $lastError = null;

    /**
     * @var \Cake\View\View $view
     */
    private View $view;

    /**
     * Constructor
     *
     * @return void
     */
    public function __construct()
    {
        $viewClass = XmlView::class;

        $this->view = new $viewClass(null, null, EventManager::instance(), []);
        $this->view->setTemplatePath('Invoices');
        $this->view->setPlugin('Documents');
        $this->view->loadHelper('Lil');
    }

    /**
     * Find documents for expodrt
     *
     * @param array<string, mixed> $filter Array of options
     * @return \Cake\ORM\Query\SelectQuery<\Cake\Datasource\EntityInterface>
     */
    public function find(array $filter): SelectQuery
    {
        $conditions = [];
        //if (!empty($filter['id'])) {
        //    $conditions['Invoices.id IN'] = (array)$filter['id'];
        //}

        /** @var \Documents\Model\Table\InvoicesTable $Invoices */
        $Invoices = TableRegistry::getTableLocator()->get('Documents.Invoices');
        $params = $Invoices->filter($filter);

        $defaultParams = [
            'conditions' => $conditions,
            'contain' => [
                'InvoicesItems',
                'DocumentsCounters',
                'InvoicesTaxes',
                'Receivers',
                'Buyers',
                'Issuers',
                'Attachments',
                'DocumentsLinks' => ['Invoices'],
                'TplHeaders', 'TplBodies', 'TplFooters',
            ],
            'order' => ['Invoices.counter'],
        ];

        $params = array_merge_recursive($defaultParams, $params);
        $documents = $Invoices
            ->find()
            ->where($params['conditions'])
            ->contain($params['contain'])
            ->orderBy($params['order']);

        return $documents;
    }

    /**
     * export method
     *
     * @param string $ext Export extension.
     * @param array<\Cake\Datasource\EntityInterface|array<string, mixed>|null> $invoices Array of invoices
     * @return mixed
     */
    public function export(string $ext, array $invoices): mixed
    {
        $result = null;
        if ($ext === 'sepa') {
            $invoices = array_values(array_filter(
                $invoices,
                static fn($invoice): bool => $invoice instanceof Invoice
                    && (int)$invoice->pmt_kind === 0 && $invoice->outstanding() > 0,
            ));
            if (!$invoices) {
                $this->lastError = 'No outstanding payments.';

                return false;
            }
        }
        if (count($invoices) > 1 && in_array($ext, ['xml', 'eslog', 'eslog20', 'html'], true)) {
            return BatchExport::render($ext, $invoices, fn($invoice) => $this->export($ext, [$invoice]));
        }

        switch ($ext) {
            case 'html':
            case 'pdf':
            case 'xml':
                $pdf = null;

                if ($ext == 'pdf') {
                    $pdfEngine = Configure::read('Pdf.pdfEngine');
                    $pdfOptions = Configure::read('Pdf.' . $pdfEngine);
                    $pdf = LilPdfFactory::create($pdfEngine, (array)$pdfOptions);
                }

                if (!$pdf && $ext == 'pdf') {
                    $this->lastError = 'PDF engine not found';

                    return false;
                }

                $responseHtml = '';

                foreach ($invoices as $invoice) {
                    if (!is_object($invoice)) {
                        continue;
                    }
                    $this->view->set('invoices', [0 => $invoice]);

                    $this->view->setTemplate('generic');
                    if (get_class($invoice) == Invoice::class) {
                        $this->view->setTemplate('eslog');
                    }

                    $outputHtml = $this->view->render();

                    if (in_array($ext, ['html', 'xml', 'eslog'])) {
                        $responseHtml .= $outputHtml;
                    }
                    if ($ext == 'pdf') {
                        // PDF
                        $pageOptions = [];
                        if (!empty($invoice->tpl_header)) {
                            $templateBody = $invoice->tpl_header->body;
                            if (substr($templateBody, 0, 5) == 'data:') {
                                $templateBody = json_encode([
                                    'image' => substr($templateBody, strpos($templateBody, ',') + 1),
                                ]);
                            } else {
                                $templateBody = $this->_autop($templateBody);
                            }

                            $pdf->setHeaderHtml((string)$templateBody);
                        }
                        if (!empty($invoice->tpl_footer)) {
                            $templateBody = $invoice->tpl_footer->body;
                            if (substr($templateBody, 0, 5) == 'data:') {
                                $templateBody = json_encode([
                                    'image' => substr($templateBody, strpos($templateBody, ',') + 1),
                                ]);
                            } else {
                                $templateBody = $this->_autop($templateBody);
                            }

                            $pdf->setFooterHtml((string)$templateBody);
                        }
                        $pdf->newPage($this->toHtml($invoice, $outputHtml), $pageOptions);
                    }
                }

                if (in_array($ext, ['html', 'xml', 'eslog'])) {
                    if ($ext == 'html') {
                        $firstInvoice = $invoices[0] ?? null;
                        if (is_object($firstInvoice)) {
                            $result = $this->toHtml($firstInvoice, $responseHtml);
                        }
                    } else {
                        $result = $responseHtml;
                    }
                } else {
                    $tmpFilename = constant('TMP') . uniqid('xml2pdf') . '.pdf';
                    if (!$pdf->saveAs($tmpFilename)) {
                        $this->lastError = $pdf->getError();

                        return false;
                    }
                    $result = file_get_contents($tmpFilename);
                    unlink($tmpFilename);
                }
                break;
            case 'eslog20':
                $responseHtml = '';
                foreach ($invoices as $invoice) {
                    $responseHtml .= $this->exportEslog20($invoice);
                }

                $result = $responseHtml;
                break;
            default:
                $this->view->set(compact('invoices'));
                $viewCtp = 'eslog';
                if ($ext == 'sepa') {
                    $viewCtp = 'sepa';
                }
                $result = $this->view->render($viewCtp);
        }

        return $result;
    }

    /**
     * Export a single invoice as eSlog 2.0 XML.
     *
     * With `$signed` the stored eSlog 2.0 signature is returned together with the document, but only
     * while it still covers the current data. A document changed after signing is exported unsigned.
     *
     * @param \Cake\Datasource\EntityInterface|array<string, mixed>|null $invoice Invoice.
     * @param bool $signed Return the signed document when available.
     * @return string
     */
    public function exportEslog20(mixed $invoice, bool $signed = true): string
    {
        if (
            $signed && $invoice instanceof Invoice
            && !$invoice->isDirty('signed_eslog20') && $invoice->signed_eslog20
        ) {
            // Persisted signatures cover the original bytes, regardless of later template changes.
            return (string)$invoice->signed_eslog20;
        }
        $this->view->set('invoices', [0 => $invoice]);
        $this->view->setTemplate('eslog20');

        $xml = $this->view->render();

        if ($signed && is_object($invoice) && !empty($invoice->signed_eslog20)) {
            try {
                $signatureInfo = new DocumentsSignatureInfo((string)$invoice->signed_eslog20);
                $currentDigest = $signatureInfo->calculateDataDigest($xml);
                if ($currentDigest !== null && $currentDigest === $signatureInfo->getSignedDataDigest()) {
                    return $signatureInfo->getXml();
                }
            } catch (InvalidArgumentException) {
                // unreadable signed XML: fall back to the unsigned document
            }
        }

        return $xml;
    }

    /**
     * Returns Cake response object
     *
     * @param string $ext Export extension.
     * @param string $data Result of Export funtion.
     * @param array<string, mixed> $options Export options
     * @return \Cake\Http\Response
     */
    public function response(string $ext, string $data, array $options = []): Response
    {
        $defaults = ['download' => false, 'filename' => 'documents'];
        $options = array_merge($defaults, $options);

        $result = new Response();
        $result = $result->withStringBody($data);
        if (str_starts_with($data, "PK\x03\x04")) {
            return $result->withType('application/zip')->withDownload($options['filename'] . '.zip');
        }

        switch ($ext) {
            case 'html':
                $result = $result->withType('html');
                break;
            case 'xml':
            case 'eslog':
                $ext = 'eslog.xml';
                break;
            case 'eslog20':
                $ext = 'eslog20.xml';
                $result = $result->withType('xml');
                break;
            case 'sepa':
                $ext = 'sepa.xml';
                $result = $result->withType('xml');
                break;
            case 'pdf':
                $result = $result->withType('pdf');
                break;
        }

        if ($options['download']) {
            $result = $result->withDownload($options['filename'] . '.' . $ext);
        }

        return $result;
    }

    /**
     * Convert XML document to HTML
     *
     * @param object|array<string, mixed> $document Document entity.
     * @param string $eslogXml Document XML in eSlog format.
     * @return mixed
     */
    private function toHtml(object|array $document, string $eslogXml): mixed
    {
        // load stylesheet for specified document
        $xsl = new DOMDocument();
        if (!empty($document->tpl_body)) {
            $xsl->loadXml($document->tpl_body->body, LIBXML_NOCDATA);
        } else {
            $xsltTpl = Plugin::path('Documents') . DS . 'webroot' . DS . 'doc_default.xslt';
            if (is_object($document) && get_class($document) == Invoice::class) {
                $xsltTpl = Plugin::path('Documents') . DS . 'webroot' . DS . 'doc_eslog.xslt';
            }
            $xsl->load($xsltTpl, LIBXML_NOCDATA);
        }

        $xslt = new XSLTProcessor();
        $xslt->importStylesheet($xsl);

        $xml = new DOMDocument();
        $xml->loadXML($eslogXml);

        $result = $xslt->transformToXml($xml);
        if (
            $document instanceof Invoice && $document->inversed_tax &&
            !empty($document->tpl_body) && is_string($result)
        ) {
            $result = $this->ensureReverseChargeNotice($document, $result);
        }
        if (is_object($document)) {
            $event = new Event(
                'Documents.Invoices.Export.Html',
                $document,
                [$result],
            );
            EventManager::instance()->dispatch($event);
            $eventResult = $event->getResult();
            if (!empty($eventResult)) {
                $result = $eventResult;
            }
        }

        return is_string($result) ? DocumentsExport::renderPageBreaks($result) : $result;
    }

    /**
     * Older custom stylesheets may omit DAVCNI_TEKST or the recipient's VAT breakdown.
     */
    private function ensureReverseChargeNotice(Invoice $invoice, string $html): string
    {
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $lines = [];
        $issuerId = '';
        if (!empty($invoice->issuer->tax_no) && !str_contains($text, $invoice->issuer->tax_no)) {
            $issuerId = 'ID za DDV izdajatelja ' . h($invoice->issuer->tax_no);
        }
        $notice = h(Invoice::REVERSE_CHARGE_NOTICE);
        $position = strpos($html, $notice);
        if (!str_contains($text, Invoice::REVERSE_CHARGE_NOTICE)) {
            $lines[] = '<strong>' . $notice . ($issuerId !== '' ? '<br>' . $issuerId : '') . '</strong>';
        } elseif ($issuerId !== '' && $position !== false) {
            // Keep the ID inside the template's styled notice cell, before the signature.
            $html = substr_replace($html, '<br>' . $issuerId, $position + strlen($notice), 0);
        } elseif ($issuerId !== '') {
            $lines[] = $issuerId;
        }
        if (!empty($invoice->buyer->tax_no) && !str_contains($text, $invoice->buyer->tax_no)) {
            $lines[] = 'ID za DDV kupca ' . h($invoice->buyer->tax_no);
        }
        $groups = $invoice->reverseChargeBreakdown();
        foreach ($groups as $group) {
            $base = number_format($group['base'], 2, ',', '.');
            $vat = number_format($group['amount'], 2, ',', '.');
            $rate = str_replace('.', ',', (string)$group['percent']);
            if (!str_contains($text, $base) || !str_contains($text, $vat) || !str_contains($text, $rate)) {
                $lines[] = sprintf('Osnova %s € · DDV prejemnika (%s %%) %s €', $base, $rate, $vat);
            }
        }
        $total = number_format(array_sum(array_column($groups, 'base')), 2, ',', '.');
        if (!str_contains($text, $total)) {
            $lines[] = '<strong>Za plačilo ' . $total . ' €</strong>';
        }
        if (!$lines) {
            return $html;
        }
        $block = '<div style="page-break-inside:avoid">' . implode('<br>', $lines) . '</div>';
        $end = strripos($html, '</body>');

        return $end === false ? $html . $block : substr_replace($html, $block, $end, 0);
    }

    /**
     * Replaces double line-breaks with paragraph elements.
     *
     * A group of regex replaces used to identify text formatted with newlines and
     * replace double line-breaks with HTML paragraph tags. The remaining
     * line-breaks after conversion become <<br />> tags, unless $br is set to '0'
     * or 'false'.
     *
     * @since 0.71
     * @param string $pee The text which has to be formatted.
     * @param int|bool $br Optional. If set, this will convert all remaining line-breaks after paragraphing. Default true.
     * @return string Text which has been converted into correct paragraph tags.
     */
    private function _autop(string $pee, int|bool $br = 1): string
    {
        if (trim($pee) === '') {
            return '';
        }
        $pee = $pee . "\n"; // just to make things a little easier, pad the end
        $pee = (string)preg_replace('|<br />\s*<br />|', "\n\n", $pee);
        // Space things out a little
        $allblocks = '(?:table|thead|tfoot|caption|col|colgroup|tbody|tr|td|th|div|dl|dd|dt|ul|ol|li|pre|select|form' .
            '|map|area|blockquote|address|math|style|input|p|h[1-6]|hr)';
        $pee = (string)preg_replace('!(<' . $allblocks . '[^>]*>)!', "\n$1", $pee);
        $pee = (string)preg_replace('!(</' . $allblocks . '>)!', "$1\n\n", $pee);
        $pee = str_replace(["\r\n", "\r"], "\n", $pee); // cross-platform newlines
        if (strpos($pee, '<object') !== false) {
            $pee = (string)preg_replace('|\s*<param([^>]*)>\s*|', '<param$1>', $pee); // no pee inside object/embed
            $pee = (string)preg_replace('|\s*</embed>\s*|', '</embed>', $pee);
        }
        $pee = (string)preg_replace("/\n\n+/", "\n\n", $pee); // take care of duplicates
        // make paragraphs, including one at the end
        $pees = preg_split('/\n\s*\n/', $pee, -1, PREG_SPLIT_NO_EMPTY);
        $pee = '';
        if (is_array($pees)) {
            foreach ($pees as $tinkle) {
                $pee .= '<p>' . trim($tinkle, "\n") . "</p>\n";
            }
        }
        $pee = (string)preg_replace('|<p>\s*</p>|', '', $pee); // under certain strange conditions it could create a P of entirely whitespace
        $pee = (string)preg_replace('!<p>([^<]+)</(div|address|form)>!', '<p>$1</p></$2>', $pee);
        $pee = (string)preg_replace('!<p>\s*(</?' . $allblocks . '[^>]*>)\s*</p>!', '$1', $pee); // don't pee all over a tag
        $pee = (string)preg_replace('|<p>(<li.+?)</p>|', '$1', $pee); // problem with nested lists
        $pee = (string)preg_replace('|<p><blockquote([^>]*)>|i', '<blockquote$1><p>', $pee);
        $pee = str_replace('</blockquote></p>', '</p></blockquote>', $pee);
        $pee = (string)preg_replace('!<p>\s*(</?' . $allblocks . '[^>]*>)!', '$1', $pee);
        $pee = (string)preg_replace('!(</?' . $allblocks . '[^>]*>)\s*</p>!', '$1', $pee);
        if ($br) {
            $pee = (string)preg_replace_callback(
                '/<(script|style).*?<\/\\1>/s',
                fn($matches) => str_replace("\n", '<PreserveNewline />', $matches[0]),
                $pee,
            );
            $pee = (string)preg_replace('|(?<!<br />)\s*\n|', "<br />\n", $pee); // optionally make line breaks
            $pee = (string)str_replace('<PreserveNewline />', "\n", $pee);
        }
        $pee = (string)preg_replace('!(</?' . $allblocks . '[^>]*>)\s*<br />!', '$1', $pee);
        $pee = (string)preg_replace('!<br />(\s*</?(?:p|li|div|dl|dd|dt|th|pre|td|ul|ol)[^>]*>)!', '$1', $pee);
        $pee = (string)preg_replace("|\n</p>$|", '</p>', $pee);

        return $pee;
    }
}
