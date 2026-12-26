<?php
declare(strict_types=1);

namespace Documents\Test\TestCase\Lib;

use Cake\Core\Configure;
use Cake\TestSuite\TestCase;
use Documents\Lib\DocumentsExport;
use Documents\Model\Entity\Document;
use Documents\Model\Entity\DocumentsClient;

class DocumentsExportTest extends TestCase
{
    /**
     * @return void
     */
    public function testEditorPageBreaksOnlyAffectPrintedOutput(): void
    {
        $document = new Document([
            'title' => 'Preizkus',
            'location' => 'Ljubljana',
            'descript' => '<p>Prva</p><hr /><p>Črta</p><!-- pagebreak --><h2>Druga</h2><!-- pagebreak --><p>Tretja</p>',
        ]);
        $document->issuer = new DocumentsClient(['kind' => 'II', 'title' => 'Test']);
        $export = new DocumentsExport();

        $html = $export->export('html', [$document]);
        $this->assertSame(2, substr_count($html, 'page-break-before:always'));
        $this->assertStringContainsString('<hr />', $html);
        $this->assertStringNotContainsString('<!-- pagebreak -->', $html);
        $this->assertSame(2, substr_count($export->export('xml', [$document]), '<!-- pagebreak -->'));

        Configure::write('Pdf.pdfEngine', 'TCPDF');
        $pdf = $export->export('pdf', [$document]);
        $this->assertSame(3, preg_match_all('~/Type\s*/Page\b~', $pdf));
    }
}
