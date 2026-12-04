<?php

namespace App\Media;

use GdImage;

/**
 * What the media pipeline does to images, with the GD and EXIF extensions
 * the app image ships: read the real size, make the thumbnail, and take
 * the location out of JPEG metadata.
 */
class ImageTools
{
    private const EXIF_HEADER = "Exif\0\0";

    /** APP1 payloads that carry XMP, which can repeat the GPS position. */
    private const XMP_HEADERS = ["http://ns.adobe.com/xap/1.0/\0", "http://ns.adobe.com/xmp/extension/\0"];

    /**
     * The image's type and size as its own bytes state them, with the size
     * as it is displayed (EXIF rotation applied). Null when the file is not
     * a readable image.
     *
     * @return array{mime: string, width: int, height: int, orientation: int}|null
     */
    public function inspect(string $path): ?array
    {
        $info = @getimagesize($path);

        if ($info === false || $info[0] < 1 || $info[1] < 1) {
            return null;
        }

        $orientation = $info['mime'] === 'image/jpeg' ? $this->orientation($path) : 1;
        $turned = $orientation >= 5 && $orientation <= 8;

        return [
            'mime' => $info['mime'],
            'width' => $turned ? $info[1] : $info[0],
            'height' => $turned ? $info[0] : $info[1],
            'orientation' => $orientation,
        ];
    }

    /**
     * Whether a JPEG's metadata says where it was taken. Reads the file
     * every time, so the answer changes once the metadata is stripped.
     *
     * @phpstan-impure
     */
    public function hasLocation(string $path): bool
    {
        if (! function_exists('exif_read_data')) {
            return false;
        }

        $exif = @exif_read_data($path, null, true);

        return is_array($exif) && ! empty($exif['GPS']);
    }

    /**
     * Rewrite a JPEG without its EXIF and XMP metadata, which is where the
     * GPS position, the device and the embedded preview live. The pixels
     * are copied as they are, nothing is re-encoded. Only the rotation flag
     * is kept, so the picture still shows the right way up.
     *
     * Returns false when the file is not a JPEG that can be walked through;
     * the file is then left untouched.
     */
    public function stripJpegMetadata(string $path): bool
    {
        $orientation = $this->orientation($path);
        $target = $path.'.stripped';

        $in = fopen($path, 'rb');
        $out = fopen($target, 'wb');

        if ($in === false || $out === false) {
            return false;
        }

        $done = $this->copyJpegWithoutMetadata($in, $out, $orientation);

        fclose($in);
        fclose($out);

        if (! $done) {
            @unlink($target);

            return false;
        }

        return rename($target, $path);
    }

    /**
     * Write a WebP preview of an image, at most `$size` pixels on its
     * longest edge, the right way up. Returns its width and height, or null
     * when the image cannot be decoded.
     *
     * @return array{width: int, height: int}|null
     */
    public function thumbnail(string $source, string $target, string $mime, int $orientation, int $size, int $quality): ?array
    {
        $image = match ($mime) {
            'image/jpeg' => @imagecreatefromjpeg($source),
            'image/png' => @imagecreatefrompng($source),
            'image/webp' => @imagecreatefromwebp($source),
            'image/gif' => @imagecreatefromgif($source),
            default => false,
        };

        if (! $image instanceof GdImage) {
            return null;
        }

        [$width, $height] = [imagesx($image), imagesy($image)];
        $scale = min(1, $size / max($width, $height));
        [$newWidth, $newHeight] = [max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale))];

        $thumbnail = imagecreatetruecolor($newWidth, $newHeight);

        if (! $thumbnail instanceof GdImage) {
            return null;
        }

        // Keep transparency instead of turning it black.
        imagealphablending($thumbnail, false);
        imagesavealpha($thumbnail, true);
        imagefill($thumbnail, 0, 0, (int) imagecolorallocatealpha($thumbnail, 0, 0, 0, 127));
        imagecopyresampled($thumbnail, $image, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);
        unset($image);

        // Turn the small copy, not the original: far less memory.
        $thumbnail = $this->upright($thumbnail, $orientation);

        imagesavealpha($thumbnail, true);

        if (! imagewebp($thumbnail, $target, $quality)) {
            return null;
        }

        return ['width' => imagesx($thumbnail), 'height' => imagesy($thumbnail)];
    }

    /**
     * The EXIF rotation flag of a JPEG (1 to 8); 1 when there is none.
     */
    private function orientation(string $path): int
    {
        if (! function_exists('exif_read_data')) {
            return 1;
        }

        $exif = @exif_read_data($path, 'IFD0');
        $orientation = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;

        return $orientation >= 1 && $orientation <= 8 ? $orientation : 1;
    }

    private function upright(GdImage $image, int $orientation): GdImage
    {
        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($image, $orientation === 4 ? IMG_FLIP_VERTICAL : IMG_FLIP_HORIZONTAL);
        }

        $degrees = match ($orientation) {
            3 => 180,
            5, 8 => 90,
            6, 7 => 270,
            default => 0,
        };

        if ($degrees === 0) {
            return $image;
        }

        $rotated = imagerotate($image, $degrees, 0);

        return $rotated instanceof GdImage ? $rotated : $image;
    }

    /**
     * Copy a JPEG segment by segment, leaving out EXIF and XMP.
     *
     * @param  resource  $in
     * @param  resource  $out
     */
    private function copyJpegWithoutMetadata($in, $out, int $orientation): bool
    {
        if (fread($in, 2) !== "\xFF\xD8") {
            return false;
        }

        fwrite($out, "\xFF\xD8");

        $orientationWritten = $orientation === 1;

        while (true) {
            $marker = (string) fread($in, 2);

            if (strlen($marker) < 2 || $marker[0] !== "\xFF") {
                return false;
            }

            $type = ord($marker[1]);

            // Fill byte before a marker: step back one and read again.
            if ($type === 0xFF) {
                fseek($in, -1, SEEK_CUR);

                continue;
            }

            // JFIF (APP0) stays first; our small EXIF block goes right after it.
            if (! $orientationWritten && $type !== 0xE0) {
                fwrite($out, $this->orientationSegment($orientation));
                $orientationWritten = true;
            }

            // Start of the image data: everything from here on is copied as is.
            if ($type === 0xDA) {
                fwrite($out, $marker);

                return stream_copy_to_stream($in, $out) !== false;
            }

            if ($type === 0xD9) {
                fwrite($out, $marker);

                return true;
            }

            // Markers without a length.
            if ($type === 0x01 || ($type >= 0xD0 && $type <= 0xD7)) {
                fwrite($out, $marker);

                continue;
            }

            $lengthBytes = (string) fread($in, 2);

            if (strlen($lengthBytes) < 2) {
                return false;
            }

            /** @var array{1: int} $unpacked */
            $unpacked = unpack('n', $lengthBytes);
            $length = $unpacked[1] - 2;

            if ($length < 0) {
                return false;
            }

            $data = $length > 0 ? (string) fread($in, $length) : '';

            if (strlen($data) !== $length) {
                return false;
            }

            if ($type === 0xE1 && $this->isMetadata($data)) {
                continue;
            }

            fwrite($out, $marker.$lengthBytes.$data);
        }
    }

    private function isMetadata(string $data): bool
    {
        if (str_starts_with($data, self::EXIF_HEADER)) {
            return true;
        }

        foreach (self::XMP_HEADERS as $header) {
            if (str_starts_with($data, $header)) {
                return true;
            }
        }

        return false;
    }

    /**
     * An EXIF block holding nothing but the rotation flag.
     */
    private function orientationSegment(int $orientation): string
    {
        $tiff = "MM\x00\x2A\x00\x00\x00\x08"  // big-endian TIFF, first directory at byte 8
            ."\x00\x01"                        // one entry
            ."\x01\x12\x00\x03\x00\x00\x00\x01".pack('n', $orientation)."\x00\x00" // Orientation, SHORT, count 1
            ."\x00\x00\x00\x00";               // no further directory

        $payload = self::EXIF_HEADER.$tiff;

        return "\xFF\xE1".pack('n', strlen($payload) + 2).$payload;
    }
}
