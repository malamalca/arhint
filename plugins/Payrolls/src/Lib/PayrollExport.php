<?php
declare(strict_types=1);

namespace Payrolls\Lib;

use App\Lib\LilPdfFactory;
use Cake\Core\Configure;
use Cake\Event\EventManager;
use Cake\ORM\TableRegistry;
use Cake\View\View;

/**
 * Exports Payroll documents (payslips, payment orders, signature lists) as PDF,
 * like the invoice export: the template is rendered to HTML and converted with
 * the configured PDF engine, using the default header and footer templates of
 * the company (Documents.DocumentsTemplates, kind header/footer).
 */
class PayrollExport
{
    /**
     * @var string|null $lastError
     */
    public ?string $lastError = null;

    /**
     * Render a PDF for the current authorized response only.
     *
     * @param string $template Template name within the PayrollRuns templates.
     * @param array<string, mixed> $vars View variables for the template.
     * @param string $ownerId Company (owner) id for the header/footer templates.
     * @return string|null PDF bytes or null on error.
     */
    public function export(string $template, array $vars, string $ownerId): ?string
    {
        $view = new View(null, null, EventManager::instance(), []);
        $view->setTemplatePath('PayrollRuns');
        $view->setPlugin('Payrolls');
        $view->loadHelper('Html');
        $view->loadHelper('Number');
        $view->loadHelper('Lil');
        $view->set($vars);
        $content = $view->render($template, false);

        // Margins/typography like the global report engine config: pdf.css + #print-area
        $css = (string)file_get_contents(WWW_ROOT . 'css' . DS . 'pdf.css');
        // The payment orders table is wide: landscape page with a wider print area
        $landscape = $template === 'payments';
        // The engine config can attach pdf.css as a user style sheet, whose
        // '#print-area { width: 18cm !important; }' beats author rules, so the
        // table width is set directly instead of widening the print area.
        $overrides = '*, #print-area * { font-size: 11pt; }'
            // headings stay larger than the text
            . ' #print-area h2 { font-size: 16pt; } #print-area h3 { font-size: 14pt; }'
            // payment orders and signature lists: table across the whole page width
            . (in_array($template, ['payments', 'signatures'], true) ? ' #print-area table { width: 100%; }' : '')
            . ($landscape ? ' #print-area table { width: 25.7cm; }' : '');
        $html = sprintf(
            '<html><head><meta charset="utf-8"><style>%s</style>'
                . '<style>%s</style>'
                . '</head><body><div id="print-area">%s</div></body></html>',
            $css,
            $overrides,
            $content,
        );

        $pdfEngine = (string)Configure::read('Pdf.pdfEngine');
        $engineOptions = (array)Configure::read('Pdf.' . $pdfEngine);
        if ($landscape) {
            $engineOptions['orientation'] = 'Landscape';
        }
        // without it wkhtmltopdf scales the content down (like the engine config in app.php)
        if (!in_array('disable-smart-shrinking', $engineOptions, true)) {
            $engineOptions[] = 'disable-smart-shrinking';
        }
        $pdf = LilPdfFactory::create($pdfEngine, $engineOptions);

        foreach ($this->headerFooter($ownerId) as $kind => $body) {
            if (empty($body)) {
                continue;
            }
            // like InvoicesExport: data-uri images are passed as json; only plain text gets
            // paragraphs, HTML templates are passed as is (autop would double the spacing)
            if (substr($body, 0, 5) === 'data:') {
                $body = json_encode(['image' => substr($body, strpos($body, ',') + 1)]);
            } elseif (strip_tags($body) === $body) {
                $body = $view->Lil->autop($body);
            }
            if ($kind === 'header') {
                $pdf->setHeaderHtml((string)$body);
            } else {
                $pdf->setFooterHtml((string)$body);
            }
        }

        $pdf->newPage($html);

        // Never create a .pdf that the shared Pages controller could serve.
        $path = tempnam(constant('TMP'), 'payroll-');
        if ($path === false) {
            return null;
        }
        try {
            if (!$pdf->saveAs($path)) {
                $this->lastError = (string)$pdf->getError();

                return null;
            }
            $contents = file_get_contents($path);

            return $contents ?: null;
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    /**
     * Default header and footer templates of the company.
     *
     * @param string $ownerId Company (owner) id.
     * @return array<string, string> Body of the header and footer template, keyed by kind.
     */
    private function headerFooter(string $ownerId): array
    {
        /** @var \Documents\Model\Table\DocumentsTemplatesTable $DocumentsTemplates */
        $DocumentsTemplates = TableRegistry::getTableLocator()->get('Documents.DocumentsTemplates');

        $result = ['header' => '', 'footer' => ''];
        $templates = $DocumentsTemplates->find()
            ->select(['kind', 'body'])
            ->where(['owner_id' => $ownerId, 'kind IN' => ['header', 'footer']])
            ->orderBy(['kind' => 'ASC', 'title' => 'ASC'])
            ->all();
        foreach ($templates as $template) {
            $kind = (string)$template->get('kind');
            if (isset($result[$kind]) && $result[$kind] === '') {
                $result[$kind] = (string)$template->get('body');
            }
        }

        return $result;
    }
}
