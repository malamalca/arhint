<?php
declare(strict_types=1);

namespace Documents\Lib;

use RuntimeException;
use ZipArchive;

final class BatchExport
{
    /** Preserve each signed XML file intact. HTML documents keep their own styles. */
    public static function render(string $format, array $records, callable $render): string
    {
        if ($format === 'html') {
            $html = '<!doctype html><html><body>';
            foreach ($records as $record) {
                $html .= '<iframe sandbox style="width:100%;height:100vh" srcdoc="'
                    . h($render($record)) . '"></iframe>';
            }

            return $html . '</body></html>';
        }
        $path = tempnam(TMP, 'batch');
        if (!$path) {
            throw new RuntimeException('Cannot create export file.');
        }
        try {
            $archive = new ZipArchive();
            if ($archive->open($path, ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Cannot open export archive.');
            }
            $i = 0;
            foreach ($records as $record) {
                $xml = $render($record);
                if (!$xml || !$archive->addFromString(sprintf('%04d-%s.xml', ++$i, $format), $xml)) {
                    throw new RuntimeException('Cannot add document to archive.');
                }
            }
            $data = $archive->close() ? file_get_contents($path) : false;
            if ($data === false) {
                throw new RuntimeException('Cannot finish export archive.');
            }

            return $data;
        } finally {
            unset($archive);
            if (is_file($path)) {
                unlink($path);
            }
        }
    }
}
