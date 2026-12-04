<?php

use App\Exceptions\MediaProblem;
use App\Media\MediaStorage;
use App\Models\Media;
use App\Settings\SystemSettings;
use Aws\MockHandler;
use Aws\Result;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Filesystem\LocalFilesystemAdapter;
use Illuminate\Support\Facades\Storage;

const R2_SETTINGS = [
    'storage.r2.account_id' => 'acc123',
    'storage.r2.access_key_id' => 'AKIAEXAMPLE',
    'storage.r2.secret_access_key' => 'secret-example-0123456789',
    'storage.r2.bucket' => 'zenister-media',
];

it('uses the local disk until R2 is set up', function () {
    $storage = app(MediaStorage::class);

    expect($storage->isRemote())->toBeFalse()
        ->and($storage->disk())->toBeInstanceOf(LocalFilesystemAdapter::class)
        ->and(config('filesystems.disks.media.root'))->toBe(storage_path('app/media'));
});

it('switches to R2 the moment an admin saves its settings, and back when they are removed', function () {
    $storage = app(MediaStorage::class);
    $local = Storage::disk('media');

    app(SystemSettings::class)->put(R2_SETTINGS);

    expect($storage->isRemote())->toBeTrue()
        ->and($storage->disk())->toBeInstanceOf(AwsS3V3Adapter::class)
        ->and(Storage::disk('media'))->not->toBe($local)
        ->and(config('filesystems.disks.media'))->toMatchArray([
            'driver' => 's3',
            'key' => 'AKIAEXAMPLE',
            'secret' => 'secret-example-0123456789',
            'bucket' => 'zenister-media',
            'region' => 'auto',
            'endpoint' => 'https://acc123.r2.cloudflarestorage.com',
            'visibility' => 'private',
        ]);

    // A changed key gives a new disk, not the one built from the old key.
    $first = $storage->disk();
    app(SystemSettings::class)->put(['storage.r2.bucket' => 'other-bucket']);

    expect($storage->disk())->not->toBe($first)
        ->and(config('filesystems.disks.media.bucket'))->toBe('other-bucket');

    app(SystemSettings::class)->forget(...array_keys(R2_SETTINGS));

    expect($storage->isRemote())->toBeFalse()
        ->and($storage->disk())->toBeInstanceOf(LocalFilesystemAdapter::class);
});

it('stays local while R2 is only half filled in, or when the driver is forced', function () {
    $storage = app(MediaStorage::class);

    app(SystemSettings::class)->put(['storage.r2.account_id' => 'acc123', 'storage.r2.bucket' => 'zenister-media']);

    expect($storage->isRemote())->toBeFalse();

    config(['media.driver' => 'local']);
    app(SystemSettings::class)->put(R2_SETTINGS);

    expect($storage->isRemote())->toBeFalse();
});

it('gives presigned R2 addresses for the parts and for the file', function () {
    config([
        'services.r2.account_id' => 'acc123',
        'services.r2.access_key_id' => 'AKIAEXAMPLE',
        'services.r2.secret_access_key' => 'secret-example-0123456789',
        'services.r2.bucket' => 'zenister-media',
        'media.part_size' => 1000,
    ]);

    $storage = app(MediaStorage::class);
    $storage->configure();

    // Answer the one call that would go to the network.
    $handler = new MockHandler([new Result(['UploadId' => 'UPLOAD-1'])]);
    config(['filesystems.disks.media.handler' => $handler]);
    Storage::forgetDisk('media');

    $media = Media::factory()->awaitingUpload()->make([
        'id' => (string) str()->uuid(),
        'storage_key' => 'w7/abcdef.jpg',
        'size_bytes' => 2500,
        'upload_id' => null,
    ]);

    $media->upload_id = $storage->startUpload($media);

    expect($media->upload_id)->toBe('UPLOAD-1')
        ->and($handler->getLastCommand()->getName())->toBe('CreateMultipartUpload')
        ->and($handler->getLastCommand()['ContentType'])->toBe('image/jpeg');

    $parts = $storage->partUrls($media, now()->addHour());

    expect($parts)->toHaveCount(3)
        ->and($parts[2]['part_number'])->toBe(3)
        ->and($parts[2]['url'])
        ->toStartWith('https://acc123.r2.cloudflarestorage.com/zenister-media/w7/abcdef.jpg?')
        ->toContain('partNumber=3')
        ->toContain('uploadId=UPLOAD-1')
        ->toContain('X-Amz-Signature=')
        ->toContain('X-Amz-Expires=3600');

    expect($storage->temporaryUrl('w7/abcdef.jpg', now()->addMinutes(30), 'image/jpeg'))
        ->toStartWith('https://acc123.r2.cloudflarestorage.com/zenister-media/w7/abcdef.jpg?')
        ->toContain('response-content-type=image%2Fjpeg')
        ->toContain('X-Amz-Expires=1800')
        ->toContain('X-Amz-Signature=');
});

it('throws a remote upload away when the stored parts exceed the declared size', function () {
    config([
        'services.r2.account_id' => 'acc123',
        'services.r2.access_key_id' => 'AKIAEXAMPLE',
        'services.r2.secret_access_key' => 'secret-example-0123456789',
        'services.r2.bucket' => 'zenister-media',
        'media.part_size' => 1000,
    ]);

    $storage = app(MediaStorage::class);
    $storage->configure();

    // ListParts reports far more bytes than declared, then AbortMultipartUpload is answered.
    $handler = new MockHandler([
        new Result(['Parts' => [['PartNumber' => 1, 'Size' => 1000], ['PartNumber' => 2, 'Size' => 5_000_000]], 'IsTruncated' => false]),
        new Result([]),
    ]);
    config(['filesystems.disks.media.handler' => $handler]);
    Storage::forgetDisk('media');

    $media = Media::factory()->awaitingUpload()->make([
        'id' => (string) str()->uuid(),
        'storage_key' => 'w7/abcdef.jpg',
        'size_bytes' => 1500,
        'upload_id' => 'UPLOAD-1',
    ]);

    $parts = [['part_number' => 1, 'etag' => 'a'], ['part_number' => 2, 'etag' => 'b']];

    expect(fn () => $storage->completeUpload($media, $parts))
        ->toThrow(MediaProblem::class, 'larger than the size it declared');

    // The last call was the abort: the parts were never turned into a file.
    expect($handler->getLastCommand()->getName())->toBe('AbortMultipartUpload')
        ->and($handler->count())->toBe(0);
});

it('completes a remote upload whose stored parts match the declared size', function () {
    config([
        'services.r2.account_id' => 'acc123',
        'services.r2.access_key_id' => 'AKIAEXAMPLE',
        'services.r2.secret_access_key' => 'secret-example-0123456789',
        'services.r2.bucket' => 'zenister-media',
        'media.part_size' => 1000,
    ]);

    $storage = app(MediaStorage::class);
    $storage->configure();

    $handler = new MockHandler([
        new Result(['Parts' => [['PartNumber' => 1, 'Size' => 1000], ['PartNumber' => 2, 'Size' => 500]], 'IsTruncated' => false]),
        new Result([]),
    ]);
    config(['filesystems.disks.media.handler' => $handler]);
    Storage::forgetDisk('media');

    $media = Media::factory()->awaitingUpload()->make([
        'id' => (string) str()->uuid(),
        'storage_key' => 'w7/abcdef.jpg',
        'size_bytes' => 1500,
        'upload_id' => 'UPLOAD-1',
    ]);

    $storage->completeUpload($media, [['part_number' => 1, 'etag' => 'a'], ['part_number' => 2, 'etag' => 'b']]);

    expect($handler->getLastCommand()->getName())->toBe('CompleteMultipartUpload');
});
