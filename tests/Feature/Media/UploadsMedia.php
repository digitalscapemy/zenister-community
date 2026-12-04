<?php

namespace Tests\Feature\Media;

use App\Models\Media;
use App\Models\Team;
use Illuminate\Testing\TestResponse;

/**
 * Shared helpers for the media tests: sample files made in memory, and the
 * three-step upload a browser does.
 */
trait UploadsMedia
{
    /**
     * Upload a file the way the picker does: open a session, PUT every
     * part to its signed address, complete. Returns the completion response.
     */
    public function upload(Team $team, string $bytes, string $filename = 'photo.jpg', string $contentType = 'image/jpeg'): TestResponse
    {
        $session = $this->postJson('/app/media', [
            'filename' => $filename,
            'content_type' => $contentType,
            'size_bytes' => strlen($bytes),
        ])->assertCreated();

        return $this->postJson("/app/media/{$session->json('id')}/complete", [
            'parts' => $this->putParts($session, $bytes),
        ]);
    }

    /**
     * PUT the bytes to the part addresses of an upload session.
     *
     * @return list<array{part_number: int, etag: string}>
     */
    public function putParts(TestResponse $session, string $bytes): array
    {
        $partSize = (int) $session->json('upload.part_size_bytes');
        $parts = [];

        foreach ($session->json('upload.parts') as $part) {
            $chunk = substr($bytes, ($part['part_number'] - 1) * $partSize, $partSize);

            $response = $this->call('PUT', $part['url'], [], [], [], [], $chunk)->assertOk();

            $parts[] = ['part_number' => $part['part_number'], 'etag' => (string) $response->headers->get('ETag')];
        }

        return $parts;
    }

    /**
     * Upload and return the stored media row.
     */
    public function uploaded(Team $team, string $bytes, string $filename = 'photo.jpg', string $contentType = 'image/jpeg'): Media
    {
        $response = $this->upload($team, $bytes, $filename, $contentType)->assertOk();

        return Media::query()->findOrFail($response->json('id'));
    }

    public function jpeg(int $width = 800, int $height = 600): string
    {
        return $this->encode($width, $height, fn ($image) => imagejpeg($image, null, 85));
    }

    public function png(int $width = 320, int $height = 200): string
    {
        return $this->encode($width, $height, fn ($image) => imagepng($image));
    }

    public function gif(int $width = 64, int $height = 64): string
    {
        return $this->encode($width, $height, fn ($image) => imagegif($image));
    }

    /**
     * A JPEG whose EXIF says "rotate 90 degrees" and carries a GPS block.
     */
    public function jpegWithLocation(int $width = 400, int $height = 200): string
    {
        $tiff = "MM\x00\x2A\x00\x00\x00\x08"
            ."\x00\x02"
            ."\x01\x12\x00\x03\x00\x00\x00\x01\x00\x06\x00\x00"   // Orientation = 6
            ."\x88\x25\x00\x04\x00\x00\x00\x01\x00\x00\x00\x26"   // GPS block at byte 38
            ."\x00\x00\x00\x00"
            ."\x00\x01"
            ."\x00\x01\x00\x02\x00\x00\x00\x02N\x00\x00\x00"       // GPSLatitudeRef = N
            ."\x00\x00\x00\x00";

        $payload = "Exif\0\0".$tiff;
        $segment = "\xFF\xE1".pack('n', strlen($payload) + 2).$payload;
        $jpeg = $this->jpeg($width, $height);

        return substr($jpeg, 0, 2).$segment.substr($jpeg, 2);
    }

    /**
     * The first bytes of an MP4 file: enough for the type to be recognised.
     */
    public function mp4(int $padding = 2048): string
    {
        return "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom"."\x00\x00\x00\x08free".str_repeat("\x00", $padding);
    }

    public function pdf(): string
    {
        return "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";
    }

    private function encode(int $width, int $height, callable $write): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefilledrectangle($image, 0, 0, $width, $height, (int) imagecolorallocate($image, 255, 122, 69));
        imagefilledellipse($image, (int) ($width / 2), (int) ($height / 2), (int) ($width / 2), (int) ($height / 2), (int) imagecolorallocate($image, 76, 201, 240));

        ob_start();
        $write($image);

        return (string) ob_get_clean();
    }
}
