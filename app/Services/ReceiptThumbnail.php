<?php

namespace App\Services;

use Illuminate\Support\Facades\File;

class ReceiptThumbnail
{
    // The scanner displays six square tiles per row, about 52 dp each.
    private const SIZE = 160;

    public function withThumbnail(array $image): array
    {
        try {
            $uri = $this->thumbnailUri($image);
            if ($uri !== null) {
                $image['thumbnailUri'] = $uri;
            }
        } catch (\Throwable $error) {
            // A missing or unwritable preview must never fail a saved upload.
            report($error);
        }

        return $image;
    }

    public function previewPath(string $path): ?string
    {
        if (! preg_match('~^/uploads/receipts/\d{4}/\d{2}/[a-f0-9-]{36}\.jpg$~D', $path)) {
            return null;
        }

        return substr($path, 0, -4).'-thumb.jpg';
    }

    private function thumbnailUri(array $image): ?string
    {
        // Older orders can carry the original directly in the image record.
        if (! empty($image['imageData'])) {
            $raw = $image['imageData'];
            if (strlen($raw) > 4 * 1024 * 1024) {
                return null;
            }
            $data = base64_decode(str_starts_with($raw, 'data:') ? (explode(',', $raw, 2)[1] ?? '') : $raw, true);
            $jpeg = $data ? $this->resize($data) : null;

            return $jpeg ? 'data:image/jpeg;base64,'.base64_encode($jpeg) : null;
        }

        $original = $image['imageUri'] ?? '';
        $preview = $this->previewPath($original);
        if (! $preview || ! is_file(public_path($original))) {
            return null;
        }
        // Uploaded photos have immutable UUID filenames. Generate once, including
        // for older uploads, and publish atomically for concurrent readers.
        $destination = public_path($preview);
        if (! is_file($destination)) {
            $jpeg = $this->resize(File::get(public_path($original)));
            if (! $jpeg) {
                return null;
            }
            File::replace($destination, $jpeg, 0644);
        }

        return $preview;
    }

    private function resize(string $data): ?string
    {
        $size = @getimagesizefromstring($data);
        if (! $size || $size[0] * $size[1] > 12000000 || ! in_array($size[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            return null;
        }
        $source = @imagecreatefromstring($data);
        if (! $source) {
            return null;
        }

        $side = min($size[0], $size[1]);
        $edge = min(self::SIZE, $side);
        $canvas = imagecreatetruecolor($edge, $edge);
        imagecopyresampled($canvas, $source, 0, 0, intdiv($size[0] - $side, 2), intdiv($size[1] - $side, 2), $edge, $edge, $side, $side);
        ob_start();
        try {
            return imagejpeg($canvas, null, 75) ? ob_get_contents() : null;
        } finally {
            ob_end_clean();
        }
    }
}
