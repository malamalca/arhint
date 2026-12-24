<?php
declare(strict_types=1);

namespace Marketing\Test\TestCase\Lib;

use Cake\TestSuite\TestCase;
use InvalidArgumentException;
use Laminas\Diactoros\Stream;
use Laminas\Diactoros\UploadedFile;
use Marketing\Lib\CampaignUpload;
use PHPUnit\Framework\Attributes\DataProvider;
use ZipArchive;

class CampaignUploadTest extends TestCase
{
    private function upload(string $name, string $data): UploadedFile
    {
        $stream = new Stream('php://temp', 'wb+');
        $stream->write($data);
        $stream->rewind();

        return new UploadedFile($stream, strlen($data), UPLOAD_ERR_OK, $name, 'image/png');
    }

    public static function invalidFiles(): array
    {
        return [
            ['file.php', 0, 0],
            ['script.svg', 0, 0],
            ['../offer.pdf', 0, 0],
            ['fake.png', 0, 0],
            ['fake.xlsx', 0, 0],
            ['offer.pdf', 10, 0],
            ['offer.pdf', 3, CampaignUpload::MAX_SIZE],
            ['DUPLICATE.pdf', 1, 200],
        ];
    }

    #[DataProvider('invalidFiles')]
    public function testRejectInvalid(string $name, int $count, int $size): void
    {
        $existing = array_fill(0, $count, ['filename' => 'duplicate.pdf', 'size' => $size]);
        $this->expectException(InvalidArgumentException::class);
        CampaignUpload::validate($existing, [$this->upload($name, "%PDF-1.7\n%%EOF")]);
    }

    public function testFileSize(): void
    {
        $this->expectException(InvalidArgumentException::class);
        CampaignUpload::validate([], [$this->upload('large.pdf', '%PDF-1.7' . str_repeat(' ', CampaignUpload::MAX_SIZE) . '%%EOF')]);
    }

    public function testOfficePackages(): void
    {
        $uploads = [];
        $office = ['docx' => 'word/document.xml', 'xlsx' => 'xl/workbook.xml', 'pptx' => 'ppt/presentation.xml'];
        foreach ($office as $ext => $main) {
            $path = tempnam(TMP, 'marketing');
            $zip = new ZipArchive();
            $zip->open($path, ZipArchive::OVERWRITE);
            $zip->addFromString($main, '<root/>');
            $zip->addFromString('[Content_Types].xml', '<Types><Override PartName="/' . $main .
                '" ContentType="' . CampaignUpload::TYPES[$ext] . '.main+xml"/></Types>');
            $zip->close();
            $uploads[] = $this->upload('file.' . $ext, file_get_contents($path));
            unlink($path);
        }
        $this->assertSame(
            array_values(array_intersect_key(CampaignUpload::TYPES, $office)),
            array_column(CampaignUpload::validate([], $uploads), 'mimetype'),
        );
    }
}
