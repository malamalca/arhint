<?php
declare(strict_types=1);

namespace Marketing\Lib;

use finfo;
use InvalidArgumentException;
use Psr\Http\Message\UploadedFileInterface;
use ZipArchive;

/**
 * Check the actual upload, including the package type of Office documents.
 */
class CampaignUpload
{
    public const MAX_FILES = 10;
    public const MAX_SIZE = 2 * 1024 * 1024;
    public const MAX_TOTAL = 6 * 1024 * 1024;
    public const TYPES = [
        'pdf' => 'application/pdf',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'gif' => 'image/gif',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
    ];
    private const OFFICE = [
        'docx' => 'word/document.xml', 'xlsx' => 'xl/workbook.xml', 'pptx' => 'ppt/presentation.xml',
    ];

    /**
     * @param array $existing Files remaining after removals.
     * @param array $uploads Submitted files.
     * @return array
     */
    public static function validate(array $existing, array $uploads): array
    {
        $names = [];
        $total = 0;
        foreach ($existing as $item) {
            self::checkLimits($names, $total, $item['filename'], $item['size']);
        }
        $files = [];
        foreach ($uploads as $file) {
            if (!$file instanceof UploadedFileInterface) {
                throw new InvalidArgumentException(__d('marketing', 'Invalid attachment.'));
            }
            if ($file->getError() === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            $filename = trim((string)$file->getClientFilename());
            self::checkLimits($names, $total, $filename, $file->getError() ? 0 : (int)$file->getSize());
            $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
            $mimetype = self::TYPES[$extension] ?? null;
            if (
                !$mimetype || mb_strlen($filename) > 180 ||
                !preg_match('/^[\pL\pN_][\pL\pM\pN ._()&,+\-]*$/uD', $filename)
            ) {
                throw new InvalidArgumentException(__d('marketing', 'Unsupported file type or invalid filename.'));
            }
            $data = (string)$file->getStream();
            $size = strlen($data);
            if ($size !== $file->getSize() || !self::matches($data, $extension, $mimetype)) {
                throw new InvalidArgumentException(__d(
                    'marketing',
                    'The file does not match its extension. Check {0}.',
                    $filename,
                ));
            }
            $files[] = compact('filename', 'mimetype', 'size', 'data');
        }

        return $files;
    }

    /**
     * @param array $names Names already used.
     * @param int $total Total bytes.
     * @param string $filename Original filename.
     * @param int $size Bytes.
     * @return void
     */
    private static function checkLimits(array &$names, int &$total, string $filename, int $size): void
    {
        $names[] = mb_strtolower($filename);
        $total += $size;
        if ($size <= 0 || $size > self::MAX_SIZE || count($names) > self::MAX_FILES || $total > self::MAX_TOTAL) {
            throw new InvalidArgumentException(__d(
                'marketing',
                'Upload failed. Use up to 10 non-empty files, 2 MB each and 6 MB in total.',
            ));
        }
        if (count(array_unique($names)) !== count($names)) {
            throw new InvalidArgumentException(__d('marketing', 'Attachment names must be unique.'));
        }
    }

    /**
     * @param string $data File bytes.
     * @param string $extension File extension.
     * @param string $mimetype Expected type.
     * @return bool
     */
    private static function matches(string $data, string $extension, string $mimetype): bool
    {
        if (!isset(self::OFFICE[$extension]) && (new finfo(FILEINFO_MIME_TYPE))->buffer($data) !== $mimetype) {
            return false;
        }
        if ($extension === 'pdf') {
            return str_starts_with($data, '%PDF-') && str_contains(substr($data, -1024), '%%EOF');
        }
        if (!isset(self::OFFICE[$extension])) {
            $info = getimagesizefromstring($data);

            return $info && $info['mime'] === $mimetype && $info[0] > 0 && $info[1] > 0;
        }

        // ZipArchive requires a path. Never extract the archive or follow its entries.
        $path = tempnam(TMP, 'marketing-');
        if (!$path) {
            return false;
        }
        $zip = new ZipArchive();
        try {
            if (file_put_contents($path, $data) !== strlen($data) || $zip->open($path, ZipArchive::RDONLY) !== true) {
                return false;
            }
            $types = $zip->getFromName('[Content_Types].xml', 262144);
            $main = self::OFFICE[$extension];

            return $zip->locateName($main) !== false && $types !== false &&
                str_contains($types, $mimetype . '.main+xml') && stripos($types, 'macroEnabled') === false;
        } finally {
            unset($zip);
            unlink($path);
        }
    }
}
