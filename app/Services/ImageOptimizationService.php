<?php

namespace App\Services;

use Illuminate\Support\Facades\Storage;

class ImageOptimizationService
{
    public const MAX_DIMENSION = 1600;

    public const THUMB_DIMENSION = 300;

    public static function thumbnailPathFor(string $relativePath): string
    {
        $normalized = ltrim(str_replace('\\', '/', trim($relativePath)), '/');
        if ($normalized === '') {
            return '';
        }

        $info = pathinfo($normalized);
        $dir = isset($info['dirname']) && $info['dirname'] !== '.' ? $info['dirname'].'/' : '';
        $name = $info['filename'] ?? 'image';

        return $dir.$name.'_thumb.webp';
    }

    /**
     * Resize to max 1600px, strip EXIF via canvas re-encode, convert to WebP,
     * and generate a 300px WebP thumbnail on the same disk.
     *
     * @return array{path: string, thumb_path: string, bytes_before: int, bytes_after: int}|null
     */
    public function optimizeDiskImage(string $diskName, string $relativePath): ?array
    {
        $path = ltrim(str_replace('\\', '/', trim($relativePath)), '/');
        if ($path === '' || str_contains($path, '..')) {
            return null;
        }

        if (str_ends_with(strtolower($path), '.svg') || str_ends_with(strtolower($path), '.pdf')) {
            return null;
        }

        $disk = Storage::disk($diskName);
        if (! $disk->exists($path) || ! function_exists('imagewebp')) {
            return null;
        }

        $raw = $disk->get($path);
        if (! is_string($raw) || $raw === '') {
            return null;
        }

        $bytesBefore = strlen($raw);
        $source = @imagecreatefromstring($raw);
        if (! $source) {
            return null;
        }

        $source = $this->applyExifOrientationIfNeeded($source, $raw);

        $info = pathinfo($path);
        $dir = isset($info['dirname']) && $info['dirname'] !== '.' ? $info['dirname'].'/' : '';
        $baseName = $info['filename'] ?? 'image';

        // Strip _thumb suffix if mistakenly passed
        if (str_ends_with($baseName, '_thumb')) {
            imagedestroy($source);

            return null;
        }

        $webpPath = $dir.$baseName.'.webp';
        $thumbPath = $dir.$baseName.'_thumb.webp';

        $fullResized = $this->resizeToMaxDimension($source, self::MAX_DIMENSION);
        $thumbResized = $this->resizeToMaxDimension($source, self::THUMB_DIMENSION);

        $fullBytes = $this->encodeWebp($fullResized, 82);
        $thumbBytes = $this->encodeWebp($thumbResized, 76);

        if ($fullResized !== $source) {
            imagedestroy($fullResized);
        }
        if ($thumbResized !== $source) {
            imagedestroy($thumbResized);
        }
        imagedestroy($source);

        if ($fullBytes === null || $thumbBytes === null) {
            return null;
        }

        $disk->put($webpPath, $fullBytes);
        $disk->put($thumbPath, $thumbBytes);

        if ($webpPath !== $path && $disk->exists($webpPath)) {
            $disk->delete($path);
        }

        return [
            'path' => $webpPath,
            'thumb_path' => $thumbPath,
            'bytes_before' => $bytesBefore,
            'bytes_after' => strlen($fullBytes),
        ];
    }

    private function resizeToMaxDimension(\GdImage $source, int $maxDim): \GdImage
    {
        $srcW = imagesx($source);
        $srcH = imagesy($source);

        if ($srcW <= 0 || $srcH <= 0) {
            return $source;
        }

        if ($srcW <= $maxDim && $srcH <= $maxDim) {
            // Re-draw onto a fresh canvas so EXIF metadata is always stripped
            $canvas = imagecreatetruecolor($srcW, $srcH);
            imagealphablending($canvas, false);
            imagesavealpha($canvas, true);
            $transparent = imagecolorallocatealpha($canvas, 0, 0, 0, 127);
            imagefill($canvas, 0, 0, $transparent);
            imagecopy($canvas, $source, 0, 0, 0, 0, $srcW, $srcH);

            return $canvas;
        }

        $ratio = min($maxDim / $srcW, $maxDim / $srcH);
        $dstW = max(1, (int) round($srcW * $ratio));
        $dstH = max(1, (int) round($srcH * $ratio));

        $canvas = imagecreatetruecolor($dstW, $dstH);
        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        $transparent = imagecolorallocatealpha($canvas, 0, 0, 0, 127);
        imagefill($canvas, 0, 0, $transparent);
        imagecopyresampled($canvas, $source, 0, 0, 0, 0, $dstW, $dstH, $srcW, $srcH);

        return $canvas;
    }

    private function encodeWebp(\GdImage $image, int $quality): ?string
    {
        ob_start();
        $ok = @imagewebp($image, null, $quality);
        $data = ob_get_clean();

        return $ok && is_string($data) && $data !== '' ? $data : null;
    }

    private function applyExifOrientationIfNeeded(\GdImage $image, string $raw): \GdImage
    {
        if (! function_exists('exif_read_data')) {
            return $image;
        }

        $tmp = @fopen('php://temp', 'r+');
        if (! $tmp) {
            return $image;
        }

        fwrite($tmp, $raw);
        rewind($tmp);
        $exif = @exif_read_data($tmp);
        fclose($tmp);

        $orientation = (int) ($exif['Orientation'] ?? 1);
        $rotated = match ($orientation) {
            3 => @imagerotate($image, 180, 0),
            6 => @imagerotate($image, -90, 0),
            8 => @imagerotate($image, 90, 0),
            default => null,
        };

        if ($rotated instanceof \GdImage) {
            imagedestroy($image);

            return $rotated;
        }

        return $image;
    }
}
