<?php
declare(strict_types=1);

namespace Cde\Lib;

use GdImage;
use RuntimeException;

final class ImagePreview
{
    /**
     * Only raster images are decoded. Never render user-supplied markup in the portal.
     */
    public static function supports(string $path): bool
    {
        return in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), [
            'jpg', 'jpeg', 'jfif', 'png', 'gif', 'webp', 'bmp', 'avif',
        ], true);
    }

    /**
     * Decode a bounded local File Station download. Larger files use the browser decoder.
     *
     * @param resource $stream
     */
    public static function thumbnail($stream, int $size): string
    {
        if (!function_exists('imagecreatefromstring') || $size > 24 * 1024 * 1024) {
            throw new RuntimeException('Use browser preview');
        }
        $bytes = stream_get_contents($stream);
        $info = self::read(getimagesizefromstring(...), $bytes);
        $limit = ini_parse_quantity(ini_get('memory_limit'));
        if (
            !$info || !$info[0] || !$info[1] || !in_array($info[2], [
                IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_GIF, IMAGETYPE_WEBP, IMAGETYPE_BMP, IMAGETYPE_AVIF,
            ], true) || $info[0] * $info[1] > 40000000 ||
            ($limit > 0 && $limit - memory_get_usage(true) < 6 * $info[0] * $info[1] + 8 * 1024 * 1024)
        ) {
            throw new RuntimeException('Use browser preview');
        }
        $image = self::read(imagecreatefromstring(...), $bytes);
        if (!$image) {
            throw new RuntimeException('Invalid image');
        }
        $orientation = 1;
        if ($info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
            rewind($stream);
            $orientation = (int)(self::read(exif_read_data(...), $stream)['Orientation'] ?? 1);
        }
        $scale = min(1, 480 / max($info[0], $info[1]));
        $width = max(1, (int)round($info[0] * $scale));
        $height = max(1, (int)round($info[1] * $scale));
        $thumb = imagecreatetruecolor($width, $height);
        imagealphablending($thumb, false);
        imagesavealpha($thumb, true);
        imagecopyresampled($thumb, $image, 0, 0, 0, 0, $width, $height, $info[0], $info[1]);
        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($thumb, IMG_FLIP_HORIZONTAL);
        }
        $angle = match ($orientation) {
            3, 4 => 180, 5, 8 => 90, 6, 7 => -90, default => 0,
        };
        if ($angle) {
            $thumb = imagerotate($thumb, $angle, 0);
        }

        return self::encode($thumb);
    }

    /**
     * Re-encode browser captures before caching them. Reject large, invalid or non-PNG uploads.
     */
    public static function capture(string $bytes): string
    {
        $info = self::read(getimagesizefromstring(...), $bytes);
        if (
            !$info || $info[2] !== IMAGETYPE_PNG || min($info[0], $info[1]) < 1 ||
            max($info[0], $info[1]) > 480 || !function_exists('imagecreatefromstring')
        ) {
            throw new RuntimeException('Invalid capture');
        }
        $image = self::read(imagecreatefromstring(...), $bytes);
        if (!$image) {
            throw new RuntimeException('Invalid capture');
        }

        return self::encode($image);
    }

    /**
     * Malformed images and missing EXIF data can emit warnings before returning false.
     * Keep those diagnostics out of binary responses.
     */
    private static function read(callable $decoder, mixed $source): mixed
    {
        set_error_handler(static fn() => true, E_NOTICE | E_WARNING);
        try {
            return $decoder($source);
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Produce the bounded PNG payload for the thumbnail cache.
     */
    private static function encode(GdImage $thumb): string
    {
        ob_start();
        try {
            if (!imagepng($thumb)) {
                throw new RuntimeException('Cannot encode thumbnail');
            }

            return ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }
}
