<?php

use App\Enums\MediaStatus;
use App\Media\MediaFailure;
use App\Media\VideoTools;
use App\Models\Media;
use App\Models\MediaVariant;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\Feature\Channels\ConnectsChannels;
use Tests\Feature\Media\UploadsMedia;

uses(ConnectsChannels::class, UploadsMedia::class);

/**
 * Make a tiny real video with ffmpeg itself (no binary fixtures in the
 * repository). `$arguments` come after the inputs: codecs and the like.
 *
 * @param  list<string>  $inputs
 * @param  list<string>  $arguments
 */
function zenTestVideo(array $inputs, array $arguments, string $extension): string
{
    $path = tempnam(sys_get_temp_dir(), 'zen-test-').'.'.$extension;

    $process = new Process(['ffmpeg', '-nostdin', '-v', 'error', '-y', ...$inputs, ...$arguments, $path], null, null, null, 60);
    $process->mustRun();

    $bytes = (string) file_get_contents($path);
    @unlink($path);
    @unlink(substr($path, 0, -strlen($extension) - 1));

    return $bytes;
}

function zenTestPicture(string $size = '160x90', int $seconds = 2, int $rate = 25): array
{
    return ['-f', 'lavfi', '-i', "testsrc=size={$size}:rate={$rate}:duration={$seconds}"];
}

function zenTestSound(int $seconds = 2): array
{
    return ['-f', 'lavfi', '-i', "sine=frequency=440:duration={$seconds}"];
}

function zenTestFfmpegInstalled(): bool
{
    $finder = new ExecutableFinder;

    return $finder->find('ffmpeg') !== null && $finder->find('ffprobe') !== null;
}

beforeEach(function () {
    Storage::fake('media');

    [$this->user, $this->team] = $this->workspace();
    $this->actingAs($this->user);
});

describe('with ffmpeg', function () {
    beforeEach(function () {
        if (! zenTestFfmpegInstalled()) {
            $this->markTestSkipped('ffmpeg and ffprobe are not installed on this machine.');
        }

        config(['media.ffmpeg.enabled' => true]);
    });

    it('reads size, duration, codecs, frame rate, bitrate and audio of an MP4 and makes a poster', function () {
        $bytes = zenTestVideo([...zenTestPicture('160x90', 2, 25), ...zenTestSound(2)], ['-c:v', 'libx264', '-pix_fmt', 'yuv420p', '-c:a', 'aac', '-shortest'], 'mp4');

        $response = $this->upload($this->team, $bytes, 'clip.mp4', 'video/mp4')->assertOk()
            ->assertJsonPath('status', 'ready')
            ->assertJsonPath('kind', 'video')
            ->assertJsonPath('content_type', 'video/mp4')
            ->assertJsonPath('width', 160)
            ->assertJsonPath('height', 90);

        $media = Media::query()->findOrFail($response->json('id'));

        expect($media->duration_ms)->toBeGreaterThan(1800)->toBeLessThan(2300)
            ->and($media->checksum)->toBe(hash('sha256', $bytes))
            ->and($media->probe)->toMatchArray([
                'video_probe' => 'ok',
                'video_codec' => 'h264',
                'audio_codec' => 'aac',
                'has_audio' => true,
                'rotation' => 0,
                'poster' => true,
                'pixel_format' => 'yuv420p',
            ])
            ->and($media->probe['frame_rate'])->toEqual(25.0)
            ->and($media->probe['bit_rate'])->toBeGreaterThan(0)
            ->and($media->probe['container'])->toContain('mp4');

        // The poster is the media's thumbnail, stored like an image's.
        $poster = MediaVariant::query()->where('media_id', $media->id)->where('profile', Media::THUMBNAIL)->sole();

        expect($poster->status)->toBe(MediaVariant::READY)
            ->and($poster->mime)->toBe('image/webp')
            ->and($poster->width)->toBe(160)
            ->and($poster->height)->toBe(90)
            ->and(Storage::disk('media')->exists((string) $poster->storage_key))->toBeTrue()
            ->and(getimagesizefromstring((string) Storage::disk('media')->get((string) $poster->storage_key))['mime'])->toBe('image/webp')
            ->and($response->json('thumbnail_url'))->not->toBeNull();
    });

    it('says when a video has no sound', function () {
        $bytes = zenTestVideo(zenTestPicture('128x128', 1, 30), ['-c:v', 'libx264', '-pix_fmt', 'yuv420p'], 'mp4');

        $media = $this->uploaded($this->team, $bytes, 'silent.mp4', 'video/mp4');

        expect($media->status)->toBe(MediaStatus::Ready)
            ->and($media->probe['has_audio'])->toBeFalse()
            ->and($media->probe['audio_codec'])->toBeNull()
            ->and($media->probe['frame_rate'])->toEqual(30.0)
            ->and([$media->width, $media->height])->toBe([128, 128]);
    });

    it('reports a rotated phone video the way it is displayed', function () {
        $landscape = zenTestVideo(zenTestPicture('160x90', 1), ['-c:v', 'libx264', '-pix_fmt', 'yuv420p'], 'mp4');
        $source = tempnam(sys_get_temp_dir(), 'zen-test-');
        file_put_contents($source, $landscape);

        // The same frames, flagged "turn a quarter" as a phone does when held upright.
        $bytes = zenTestVideo(['-display_rotation', '90', '-f', 'mp4', '-i', $source], ['-c', 'copy'], 'mp4');
        @unlink($source);

        $media = $this->uploaded($this->team, $bytes, 'phone.mp4', 'video/mp4');

        expect([$media->width, $media->height])->toBe([90, 160])
            ->and($media->probe['rotation'])->toBeIn([90, 270]);

        $poster = MediaVariant::query()->where('media_id', $media->id)->sole();

        expect($poster->height)->toBeGreaterThan($poster->width);
    });

    it('reads WebM and QuickTime files', function (string $extension, string $type, array $arguments, string $codec) {
        $bytes = zenTestVideo(zenTestPicture('160x90', 1), $arguments, $extension);

        $media = $this->uploaded($this->team, $bytes, "clip.{$extension}", $type);

        expect($media->status)->toBe(MediaStatus::Ready)
            ->and($media->mime)->toBe($type)
            ->and($media->probe['video_codec'])->toBe($codec)
            ->and([$media->width, $media->height])->toBe([160, 90])
            ->and($media->duration_ms)->toBeGreaterThan(800);
    })->with([
        'webm' => ['webm', 'video/webm', ['-c:v', 'libvpx', '-b:v', '200k'], 'vp8'],
        'mov' => ['mov', 'video/quicktime', ['-c:v', 'libx264', '-pix_fmt', 'yuv420p'], 'h264'],
    ]);

    it('refuses a video container that holds only sound', function () {
        $bytes = zenTestVideo(zenTestSound(1), ['-c:a', 'aac', '-f', 'mp4'], 'mp4');

        $response = $this->upload($this->team, $bytes, 'podcast.mp4', 'video/mp4')->assertOk()
            ->assertJsonPath('status', 'failed')
            ->assertJsonPath('error.code', 'no_video_stream')
            ->assertJsonPath('url', null);

        $media = Media::query()->findOrFail($response->json('id'));

        // Nothing is kept and it does not use storage.
        expect(Storage::disk('media')->allFiles())->toBe([])
            ->and(Media::query()->countedForStorage()->count())->toBe(0)
            ->and($media->variants()->count())->toBe(0);
    });

    it('refuses a file that only looks like a video', function () {
        // A valid MP4 header with nothing playable behind it.
        $this->upload($this->team, $this->mp4(), 'broken.mp4', 'video/mp4')->assertOk()
            ->assertJsonPath('status', 'failed')
            ->assertJsonPath('error.code', 'corrupt_file');

        expect(Storage::disk('media')->allFiles())->toBe([]);
    });

    it('refuses a truncated video', function () {
        $bytes = zenTestVideo(zenTestPicture('160x90', 2), ['-c:v', 'libx264', '-pix_fmt', 'yuv420p'], 'mp4');

        // Without `-movflags faststart` the index is at the end: cut it off.
        $this->upload($this->team, substr($bytes, 0, (int) (strlen($bytes) / 2)), 'cut.mp4', 'video/mp4')->assertOk()
            ->assertJsonPath('status', 'failed')
            ->assertJsonPath('error.code', 'corrupt_file');
    });
});

it('stores a video without its facts when ffmpeg is switched off', function () {
    config(['media.ffmpeg.enabled' => false]);

    $media = $this->uploaded($this->team, $this->mp4(), 'clip.mp4', 'video/mp4');

    expect($media->status)->toBe(MediaStatus::Ready)
        ->and($media->probe)->toBe(['video_probe' => 'unavailable'])
        ->and($media->width)->toBeNull()
        ->and($media->duration_ms)->toBeNull()
        ->and($media->checksum)->toBe(hash('sha256', $this->mp4()))
        ->and($media->thumbnailUrl())->toBeNull();
});

it('stores a video without its facts when the binaries are not on the machine', function () {
    config([
        'media.ffmpeg.enabled' => true,
        'media.ffmpeg.ffprobe' => '/nonexistent/ffprobe',
        'media.ffmpeg.ffmpeg' => '/nonexistent/ffmpeg',
    ]);

    expect(app(VideoTools::class)->available())->toBeFalse()
        ->and(app(VideoTools::class)->canMakePosters())->toBeFalse();

    $media = $this->uploaded($this->team, $this->mp4(), 'clip.mp4', 'video/mp4');

    expect($media->status)->toBe(MediaStatus::Ready)
        ->and($media->probe)->toBe(['video_probe' => 'unavailable']);
});

it('kills a probe that runs longer than the timeout and fails the upload', function () {
    if (DIRECTORY_SEPARATOR !== '/') {
        $this->markTestSkipped('Needs a POSIX shell.');
    }

    // Stands in for an ffprobe that hangs on a crafted file.
    $slow = tempnam(sys_get_temp_dir(), 'zen-slow-');
    file_put_contents($slow, "#!/bin/sh\nsleep 20\n");
    chmod($slow, 0755);

    config(['media.ffmpeg.enabled' => true, 'media.ffmpeg.ffprobe' => $slow, 'media.ffmpeg.probe_timeout' => 1]);

    $started = microtime(true);

    try {
        $this->upload($this->team, $this->mp4(), 'clip.mp4', 'video/mp4')->assertOk()
            ->assertJsonPath('status', 'failed')
            ->assertJsonPath('error.code', 'processing_failed');
    } finally {
        @unlink($slow);
    }

    expect(microtime(true) - $started)->toBeLessThan(10)
        ->and(Storage::disk('media')->allFiles())->toBe([]);
});

it('never hands the file name or anything typed by the uploader to the binaries', function () {
    if (DIRECTORY_SEPARATOR !== '/') {
        $this->markTestSkipped('Needs a POSIX shell.');
    }

    // Records its arguments, then answers like ffprobe would for a tiny clip.
    $log = tempnam(sys_get_temp_dir(), 'zen-args-');
    $fake = tempnam(sys_get_temp_dir(), 'zen-probe-');
    file_put_contents($fake, "#!/bin/sh\nprintf '%s\\n' \"\$@\" > {$log}\necho '{\"streams\":[{\"codec_type\":\"video\",\"codec_name\":\"h264\",\"width\":64,\"height\":36,\"avg_frame_rate\":\"24/1\"}],\"format\":{\"format_name\":\"mov,mp4\",\"duration\":\"1.5\",\"bit_rate\":\"1000\"}}'\n");
    chmod($fake, 0755);

    config(['media.ffmpeg.enabled' => true, 'media.ffmpeg.ffprobe' => $fake, 'media.ffmpeg.ffmpeg' => '/nonexistent/ffmpeg']);

    try {
        $media = $this->uploaded($this->team, $this->mp4(), 'x; touch /tmp/zen-pwned; $(id) `id` -i http://169.254.169.254/.mp4', 'video/mp4');
        $arguments = explode("\n", trim((string) file_get_contents($log)));
    } finally {
        @unlink($fake);
        @unlink($log);
    }

    expect($media->status)->toBe(MediaStatus::Ready)
        ->and([$media->width, $media->height, $media->duration_ms])->toBe([64, 36, 1500])
        ->and($media->probe['poster'])->toBeFalse()
        ->and(file_exists('/tmp/zen-pwned'))->toBeFalse();

    // Fixed arguments, one path we generated, only local files, the format forced from the sniffed type.
    $path = (string) end($arguments);

    expect(implode(' ', $arguments))->not->toContain('touch')->not->toContain('169.254')
        ->and($path)->toStartWith(sys_get_temp_dir())
        ->and($arguments)->toContain('-protocol_whitelist', 'file', '-f', 'mov,mp4,m4a,3gp,3g2,mj2');
});

describe('reading ffprobe output', function () {
    it('applies rotation, ignores cover art and takes the first sound track', function () {
        $facts = VideoTools::facts([
            'streams' => [
                ['codec_type' => 'video', 'codec_name' => 'mjpeg', 'width' => 600, 'height' => 600, 'disposition' => ['attached_pic' => 1]],
                ['codec_type' => 'video', 'codec_name' => 'hevc', 'profile' => 'Main', 'pix_fmt' => 'yuv420p', 'width' => 1920, 'height' => 1080,
                    'avg_frame_rate' => '30000/1001', 'bit_rate' => '8000000', 'side_data_list' => [['side_data_type' => 'Display Matrix', 'rotation' => -90]]],
                ['codec_type' => 'audio', 'codec_name' => 'aac', 'channels' => 2, 'sample_rate' => '48000'],
            ],
            'format' => ['format_name' => 'mov,mp4,m4a,3gp,3g2,mj2', 'duration' => '12.345000', 'bit_rate' => '8128000'],
        ]);

        expect($facts['width'])->toBe(1080)
            ->and($facts['height'])->toBe(1920)
            ->and($facts['duration_ms'])->toBe(12345)
            ->and($facts['probe'])->toMatchArray([
                'video_codec' => 'hevc',
                'frame_rate' => 29.97,
                'bit_rate' => 8128000,
                'video_bit_rate' => 8000000,
                'rotation' => 90,
                'has_audio' => true,
                'audio_codec' => 'aac',
                'audio_channels' => 2,
                'audio_sample_rate' => 48000,
            ]);
    });

    it('refuses a file whose only picture is cover art', function () {
        VideoTools::facts(['streams' => [
            ['codec_type' => 'video', 'codec_name' => 'png', 'width' => 600, 'height' => 600, 'disposition' => ['attached_pic' => 1]],
            ['codec_type' => 'audio', 'codec_name' => 'aac'],
        ], 'format' => []]);
    })->throws(MediaFailure::class, MediaFailure::message(MediaFailure::NO_VIDEO_STREAM));

    it('refuses a picture track without a size', function () {
        VideoTools::facts(['streams' => [['codec_type' => 'video', 'codec_name' => 'h264', 'width' => 0, 'height' => 0]], 'format' => []]);
    })->throws(MediaFailure::class, MediaFailure::message(MediaFailure::CORRUPT_FILE));
});
