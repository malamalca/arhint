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
use DOMDocument;
use XSLTProcessor;

class DocumentsExport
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
        $this->view->setTemplatePath('Documents');
        $this->view->setPlugin('Documents');
        $this->view->loadHelper('Lil');
    }

    /**
     * Find documents for expodrt
     *
     * @param array<string, mixed> $filter Array of options
     * @param string $model Model name
     * @return \Cake\ORM\Query\SelectQuery
     */
    public function find(array $filter, string $model = 'Documents'): SelectQuery
    {
        $conditions = [];

        /** @var \Documents\Model\Table\DocumentsTable $DocumentsTable */
        $DocumentsTable = TableRegistry::getTableLocator()->get('Documents.' . $model);
        $params = $DocumentsTable->filter($filter);

        $defaultParams = [
            'conditions' => $conditions,
            'contain' => [
                'DocumentsCounters',
                'Receivers',
                'Issuers',
                'Attachments',
                'DocumentsLinks' => ['Invoices'],
                'TplHeaders', 'TplBodies', 'TplFooters',
            ],
            'order' => [$model . '.counter'],
        ];

        $params = array_merge_recursive($defaultParams, $params);
        $documents = $DocumentsTable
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
     * @param array<\Cake\Datasource\EntityInterface|array<string, mixed>|null> $data Array of documents
     * @return mixed
     */
    public function export(string $ext, array $data): mixed
    {
        $result = null;

        if (count($data) > 1 && in_array($ext, ['xml', 'html'], true)) {
            return BatchExport::render($ext, $data, fn($document) => $this->export($ext, [$document]));
        }

        $pdf = null;
        if ($ext == 'pdf') {
            $pdfEngine = Configure::read('Pdf.pdfEngine');
            $pdfOptions = Configure::read('Pdf.' . $pdfEngine);
            $pdf = LilPdfFactory::create($pdfEngine, (array)$pdfOptions);
        }

        $responseHtml = '';

        foreach ($data as $document) {
            if (!is_object($document)) {
                continue;
            }
            $this->view->set('documents', [0 => $document]);
            $this->view->setTemplate('generic');

            $outputHtml = $this->view->render();

            if (in_array($ext, ['html', 'xml'])) {
                $responseHtml .= $outputHtml;
            }

            if ($pdf !== null) {
                // PDF
                $pageOptions = [];
                if (!empty($document->tpl_header)) {
                    $templateBody = $document->tpl_header->body ?? '';
                    if (substr($templateBody, 0, 5) == 'data:') {
                        $templateBody = json_encode([
                            'image' => substr($templateBody, strpos($templateBody, ',') + 1),
                        ]);
                    } else {
                        $templateBody = $this->_autop($templateBody);
                    }
                    $pdf->setHeaderHtml((string)$templateBody);
                }
                if (!empty($document->tpl_footer)) {
                    $templateBody = $document->tpl_footer->body ?? '';
                    if (substr($templateBody, 0, 5) == 'data:') {
                        $templateBody = json_encode([
                            'image' => substr($templateBody, strpos($templateBody, ',') + 1),
                        ]);
                    } else {
                        $templateBody = $this->_autop($templateBody);
                    }

                    $pdf->setFooterHtml((string)$templateBody);
                }
                $pdf->newPage($this->toHtml($document, $outputHtml), $pageOptions);
            }
        }

        switch ($ext) {
            case 'html':
                $firstDoc = $data[0] ?? null;
                if (is_object($firstDoc)) {
                    $result = $this->toHtml($firstDoc, $responseHtml);
                }
                break;
            case 'xml':
                $result = $responseHtml;
                break;
            default:
                if ($pdf !== null) {
                    $tmpFilename = constant('TMP') . uniqid('xml2pdf') . '.pdf';
                    if (!$pdf->saveAs($tmpFilename)) {
                        $this->lastError = $pdf->getError();

                        return false;
                    }
                    $result = file_get_contents($tmpFilename);
                    unlink($tmpFilename);
                }
        }

        return $result;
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
                $result = $result->withType('xml');
                $ext = 'xml';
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
            $xsl->load($xsltTpl, LIBXML_NOCDATA);
        }

        $xslt = new XSLTProcessor();
        $xslt->importStylesheet($xsl);

        $xml = new DOMDocument();

        $xml->loadXML($eslogXml);

        $result = $xslt->transformToXml($xml);

        if (is_object($document)) {
            $event = new Event('Documents.Documents.Export.Html', $document, [$result]);
            EventManager::instance()->dispatch($event);
            $eventResult = $event->getResult();
            if (!empty($eventResult)) {
                $result = $eventResult;
            }
        }

        return is_string($result) ? self::renderPageBreaks($result) : $result;
    }

    /**
     * Convert editor comments after XSLT so the original XML stays intact.
     *
     * @param string $html Printable document or invoice.
     * @return string
     */
    public static function renderPageBreaks(string $html): string
    {
        return preg_replace('/<!--\s*pagebreak\s*-->/i', '<div style="page-break-before:always"></div>', $html)
            ?? $html;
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
        $pee = (string)str_replace(["\r\n", "\r"], "\n", $pee); // cross-platform newlines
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
            $pee = str_replace('<PreserveNewline />', "\n", $pee);
        }
        $pee = (string)preg_replace('!(</?' . $allblocks . '[^>]*>)\s*<br />!', '$1', $pee);
        $pee = (string)preg_replace('!<br />(\s*</?(?:p|li|div|dl|dd|dt|th|pre|td|ul|ol)[^>]*>)!', '$1', $pee);
        $pee = (string)preg_replace("|\n</p>$|", '</p>', $pee);

        return $pee;
    }
}
