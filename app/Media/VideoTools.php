<?php

namespace App\Media;

use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * What the media pipeline does to videos, with the ffprobe and ffmpeg
 * binaries the Docker images ship: read the real facts of the file and take
 * one frame out as a poster.
 *
 * Both binaries only ever get a path this app generated (a temporary file)
 * and fixed arguments, as an argument array: nothing a user typed reaches a
 * shell. The input format is forced from the file type we sniffed and only
 * the `file` protocol is allowed, so a crafted file cannot make ffmpeg read
 * a playlist, another local file or an address on the network. Every run
 * has a hard timeout.
 *
 * Where the binaries are missing (`available()` is false) the pipeline
 * stores videos without these facts, as it did before.
 */
class VideoTools
{
    /** The demuxer to force, by the type read from the file's own bytes. */
    private const FORMATS = [
        'video/mp4' => 'mov,mp4,m4a,3gp,3g2,mj2',
        'video/quicktime' => 'mov,mp4,m4a,3gp,3g2,mj2',
        'video/webm' => 'matroska,webm',
    ];

    /** @var array<string, string|null> */
    private array $found = [];

    /**
     * Whether videos can be probed on this machine.
     */
    public function available(): bool
    {
        return config('media.ffmpeg.enabled') !== false && $this->binary('ffprobe') !== null;
    }

    /**
     * Whether a poster frame can be taken on this machine.
     */
    public function canMakePosters(): bool
    {
        return config('media.ffmpeg.enabled') !== false && $this->binary('ffmpeg') !== null;
    }

    /**
     * The facts of a video file.
     *
     * `width` and `height` are as displayed (rotation applied). `probe` is
     * what goes into `media.probe`.
     *
     * @return array{width: int, height: int, duration_ms: int|null, probe: array<string, mixed>}
     *
     * @throws MediaFailure NO_VIDEO_STREAM when the container holds no picture track, CORRUPT_FILE when it cannot be read, PROCESSING_FAILED when ffprobe timed out or is missing.
     */
    public function probe(string $path, string $mime): array
    {
        $binary = $this->binary('ffprobe');
        $format = self::FORMATS[$mime] ?? null;

        if ($binary === null || $format === null) {
            throw new MediaFailure(MediaFailure::PROCESSING_FAILED);
        }

        $output = $this->run([
            $binary,
            '-v', 'error',
            '-protocol_whitelist', 'file',
            '-f', $format,
            '-print_format', 'json',
            '-show_format',
            '-show_streams',
            '-i', $path,
        ], (int) config('media.ffmpeg.probe_timeout', 30));

        if ($output === null) {
            throw new MediaFailure(MediaFailure::CORRUPT_FILE);
        }

        $data = json_decode($output, true);

        if (! is_array($data) || ! is_array($data['streams'] ?? null)) {
            throw new MediaFailure(MediaFailure::CORRUPT_FILE);
        }

        return self::facts($data);
    }

    /**
     * Write one frame of the video to `$target` as a JPEG, scaled down so
     * its longest edge is at most `media.ffmpeg.poster_max_edge`. ffmpeg
     * applies the video's rotation. False when no frame could be taken.
     */
    public function poster(string $path, string $mime, string $target, ?int $durationMs): bool
    {
        $binary = $this->binary('ffmpeg');
        $format = self::FORMATS[$mime] ?? null;

        if ($binary === null || $format === null) {
            return false;
        }

        $edge = max(16, (int) config('media.ffmpeg.poster_max_edge', 1280));

        // One second in, or the middle of a shorter clip: the very first frame is often black.
        $at = $durationMs === null ? 0.0 : min(1.0, $durationMs / 2000);

        foreach (array_unique([$at, 0.0]) as $seek) {
            try {
                $output = $this->run([
                    $binary,
                    '-nostdin',
                    '-v', 'error',
                    '-protocol_whitelist', 'file',
                    '-f', $format,
                    '-ss', number_format($seek, 3, '.', ''),
                    '-i', $path,
                    '-map', '0:v:0',
                    '-frames:v', '1',
                    '-vf', "scale=w='min({$edge},iw)':h='min({$edge},ih)':force_original_aspect_ratio=decrease",
                    '-f', 'image2',
                    '-c:v', 'mjpeg',
                    '-q:v', '3',
                    '-y', $target,
                ], (int) config('media.ffmpeg.poster_timeout', 60));
            } catch (MediaFailure) {
                return false;
            }

            clearstatcache(true, $target);

            if ($output !== null && is_file($target) && filesize($target) > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Turn ffprobe's JSON into the facts we keep.
     *
     * @param  array<string, mixed>  $data
     * @return array{width: int, height: int, duration_ms: int|null, probe: array<string, mixed>}
     *
     * @throws MediaFailure
     */
    public static function facts(array $data): array
    {
        $video = null;
        $audio = null;

        foreach ((array) $data['streams'] as $stream) {
            if (! is_array($stream)) {
                continue;
            }

            $type = $stream['codec_type'] ?? null;

            // Cover art of an audio file is a "video" stream too: it is not a picture track.
            if ($type === 'video' && $video === null && (int) ($stream['disposition']['attached_pic'] ?? 0) !== 1) {
                $video = $stream;
            } elseif ($type === 'audio' && $audio === null) {
                $audio = $stream;
            }
        }

        if ($video === null) {
            throw new MediaFailure(MediaFailure::NO_VIDEO_STREAM);
        }

        $width = (int) ($video['width'] ?? 0);
        $height = (int) ($video['height'] ?? 0);

        if ($width < 1 || $height < 1) {
            throw new MediaFailure(MediaFailure::CORRUPT_FILE);
        }

        $rotation = self::rotation($video);

        if ($rotation === 90 || $rotation === 270) {
            [$width, $height] = [$height, $width];
        }

        $format = (array) ($data['format'] ?? []);
        $seconds = self::number($format['duration'] ?? null) ?? self::number($video['duration'] ?? null);
        $durationMs = $seconds !== null && $seconds > 0 ? (int) round($seconds * 1000) : null;

        return [
            'width' => $width,
            'height' => $height,
            'duration_ms' => $durationMs,
            'probe' => [
                'container' => is_string($format['format_name'] ?? null) ? $format['format_name'] : null,
                'video_codec' => is_string($video['codec_name'] ?? null) ? $video['codec_name'] : null,
                'video_profile' => is_string($video['profile'] ?? null) ? $video['profile'] : null,
                'pixel_format' => is_string($video['pix_fmt'] ?? null) ? $video['pix_fmt'] : null,
                'frame_rate' => self::rate($video['avg_frame_rate'] ?? null) ?? self::rate($video['r_frame_rate'] ?? null),
                'bit_rate' => self::integer($format['bit_rate'] ?? null),
                'video_bit_rate' => self::integer($video['bit_rate'] ?? null),
                'rotation' => $rotation,
                'has_audio' => $audio !== null,
                'audio_codec' => $audio !== null && is_string($audio['codec_name'] ?? null) ? $audio['codec_name'] : null,
                'audio_channels' => $audio !== null ? self::integer($audio['channels'] ?? null) : null,
                'audio_sample_rate' => $audio !== null ? self::integer($audio['sample_rate'] ?? null) : null,
            ],
        ];
    }

    /**
     * Run a command and return its standard output, or null when it exits
     * with an error.
     *
     * @param  list<string>  $command
     *
     * @throws MediaFailure PROCESSING_FAILED when it ran into the timeout or could not start.
     */
    private function run(array $command, int $timeout): ?string
    {
        // An argument array: no shell is involved. Nothing is written to stdin.
        $process = new Process($command, sys_get_temp_dir(), null, null, max(1, $timeout));

        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            throw new MediaFailure(MediaFailure::PROCESSING_FAILED);
        } catch (Throwable $e) {
            report($e);

            throw new MediaFailure(MediaFailure::PROCESSING_FAILED);
        }

        return $process->isSuccessful() ? $process->getOutput() : null;
    }

    /**
     * The path of a binary, or null when it is not on this machine.
     */
    private function binary(string $name): ?string
    {
        $wanted = (string) config("media.ffmpeg.{$name}", $name);

        if ($wanted === '') {
            return null;
        }

        if (array_key_exists($wanted, $this->found)) {
            return $this->found[$wanted];
        }

        if (str_contains($wanted, '/') || str_contains($wanted, '\\')) {
            return $this->found[$wanted] = is_file($wanted) && is_executable($wanted) ? $wanted : null;
        }

        return $this->found[$wanted] = (new ExecutableFinder)->find($wanted);
    }

    /**
     * Clockwise rotation to apply for display: 0, 90, 180 or 270.
     *
     * @param  array<string, mixed>  $stream
     */
    private static function rotation(array $stream): int
    {
        $degrees = null;

        foreach ((array) ($stream['side_data_list'] ?? []) as $side) {
            if (is_array($side) && is_numeric($side['rotation'] ?? null)) {
                // The display matrix turns counter-clockwise.
                $degrees = -(float) $side['rotation'];
            }
        }

        // Older files carry it as a tag, already clockwise.
        $degrees ??= is_numeric($stream['tags']['rotate'] ?? null) ? (float) $stream['tags']['rotate'] : 0.0;

        $quarter = ((int) round($degrees / 90) * 90) % 360;

        return $quarter < 0 ? $quarter + 360 : $quarter;
    }

    /**
     * "30000/1001" -> 29.97.
     */
    private static function rate(mixed $value): ?float
    {
        if (! is_string($value) || ! preg_match('~^(\d+)(?:/(\d+))?$~', $value, $m)) {
            return null;
        }

        $denominator = (int) ($m[2] ?? 1);

        if ((int) $m[1] < 1 || $denominator < 1) {
            return null;
        }

        return round((int) $m[1] / $denominator, 3);
    }

    private static function number(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }

    private static function integer(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }
}
