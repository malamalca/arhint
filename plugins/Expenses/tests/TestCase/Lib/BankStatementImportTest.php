<?php
declare(strict_types=1);

namespace Expenses\Test\TestCase\Lib;

use Cake\ORM\TableRegistry;
use Cake\TestSuite\TestCase;
use Expenses\Lib\BankStatementImport;
use RuntimeException;
use ZipArchive;

/**
 * Expenses\Lib\BankStatementImport Test Case
 */
class BankStatementImportTest extends TestCase
{
    /**
     * @var array<string>
     */
    public array $fixtures = [
        'app.Users',
        'plugin.Expenses.BankStatements',
        'plugin.Expenses.BankStatementEntries',
    ];

    /**
     * The sample statement, optionally with another number.
     *
     * @param string $no Statement number.
     * @return string
     */
    public static function sample(string $no = 'TEST-2026-00042'): string
    {
        $xml = (string)file_get_contents(dirname(__DIR__, 2) . '/Fixture/Files/camt053_sample.xml');

        return str_replace('TEST-2026-00042', $no, $xml);
    }

    /**
     * ZIP archive of the given files.
     *
     * @param array<string, string> $files Name => content; a name ending in / is a folder.
     * @return string
     */
    public static function zip(array $files): string
    {
        $path = (string)tempnam(sys_get_temp_dir(), 'ztest');
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::OVERWRITE);
        foreach ($files as $name => $content) {
            str_ends_with($name, '/') ? $zip->addEmptyDir($name) : $zip->addFromString($name, $content);
        }
        $zip->close();
        $content = (string)file_get_contents($path);
        unlink($path);

        return $content;
    }

    /**
     * Purpose code and structured remittance information are read.
     *
     * @return void
     */
    public function testParseReadsPurposeAndDescription(): void
    {
        $parsed = (new BankStatementImport())->parse(self::sample());

        $this->assertSame(['SALA', null, 'SUPP'], array_column($parsed['entries'], 'purpose'));
        $this->assertSame('Plača NOVEMBER 2026', $parsed['entries'][0]['descript']);
        $this->assertSame('SI002511', $parsed['entries'][0]['ref']);
        $this->assertSame('ODLIVNA PROVIZIJA', $parsed['entries'][1]['descript']);
        $this->assertSame('600.00', $parsed['entries'][2]['credit']);
        $this->assertSame(42, $parsed['statement']['seq_no']);
    }

    /**
     * An XML file is returned as it is.
     *
     * @return void
     */
    public function testXmlFilesPlain(): void
    {
        $xml = self::sample();

        $this->assertSame(['izpisek.xml' => $xml], (new BankStatementImport())->xmlFiles($xml, 'izpisek.xml'));
    }

    /**
     * A ZIP gives its XML files sorted by name, without folders and other files.
     *
     * @return void
     */
    public function testXmlFilesZip(): void
    {
        $zip = self::zip([
            'isoxml_10_x.xml' => self::sample('B'),
            'isoxml_9_x.xml' => self::sample('A'),
            'podmapa/' => '',
            'podmapa/isoxml_11_x.XML' => self::sample('C'),
            'readme.txt' => 'ni izpisek',
        ]);

        $files = (new BankStatementImport())->xmlFiles($zip, 'izpiski.zip');

        $this->assertSame(['isoxml_9_x.xml', 'isoxml_10_x.xml', 'isoxml_11_x.XML'], array_keys($files));
        $this->assertStringContainsString('<Id>A</Id>', $files['isoxml_9_x.xml']);
    }

    /**
     * A ZIP without XML files is refused.
     *
     * @return void
     */
    public function testXmlFilesZipWithoutXml(): void
    {
        $this->expectException(RuntimeException::class);

        (new BankStatementImport())->xmlFiles(self::zip(['readme.txt' => 'x']));
    }

    /**
     * Statements are imported once; a repeated number and an unreadable file are reported.
     *
     * @return void
     */
    public function testImportFilesSkipsImported(): void
    {
        $importer = new BankStatementImport();
        $files = [
            'a.xml' => self::sample('ZIP-1'),
            'b.xml' => self::sample('ZIP-2'),
            'c.xml' => self::sample('ZIP-1'),
            'd.xml' => '<not-camt/>',
        ];

        $result = $importer->importFiles($files, COMPANY_FIRST, USER_ADMIN);

        $this->assertSame(['ZIP-1', 'ZIP-2'], array_map(fn($s) => $s->no, $result['imported']));
        $this->assertSame(['ZIP-1'], array_column($result['skipped'], 'no'));
        $this->assertSame(['d.xml'], array_column($result['errors'], 'file'));

        $entries = TableRegistry::getTableLocator()->get('Expenses.BankStatementEntries')->find()
            ->where(['statement_id' => $result['imported'][0]->id])
            ->orderBy(['no' => 'ASC'])
            ->all()
            ->extract('purpose')
            ->toList();
        $this->assertSame(['SALA', null, 'SUPP'], $entries);

        $again = $importer->importFiles(['a.xml' => self::sample('ZIP-1')], COMPANY_FIRST, USER_ADMIN);
        $this->assertSame([], $again['imported']);
        $this->assertCount(1, $again['skipped']);
    }
}
