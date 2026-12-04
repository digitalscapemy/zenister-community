<?php

namespace App\Console\Commands;

use App\Entitlements\Entitlements;
use App\Media\MediaStorage;
use App\Models\MediaVariant;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Thumbnails and video posters count towards a workspace's storage
 * (`media.variants_bytes`). New ones are counted as they are made; this
 * fills the number in for files that were in the library before, and puts
 * right any row that drifted. Safe to run again: it only writes what the
 * derived files add up to.
 */
#[Signature('media:recount-storage {--dry-run : Only say what would change}')]
#[Description('Recount the bytes of thumbnails and posters towards each workspace\'s storage')]
class RecountMediaStorage extends Command
{
    public function handle(MediaStorage $storage, Entitlements $entitlements): int
    {
        $dry = (bool) $this->option('dry-run');

        $measured = $dry ? 0 : $this->measure($storage);

        $sum = '(select coalesce(sum(media_variants.size_bytes), 0) from media_variants where media_variants.media_id = media.id)';

        $stale = DB::table('media')->whereRaw("variants_bytes <> {$sum}");
        $rows = (clone $stale)->count();
        $difference = (int) (clone $stale)->selectRaw("coalesce(sum({$sum} - variants_bytes), 0) as bytes")->value('bytes');

        if (! $dry && $rows > 0) {
            // Not through the model: `updated_at` of a file says when a person changed it.
            $stale->update(['variants_bytes' => DB::raw($sum)]);
            $entitlements->flush();
        }

        $this->components->info(sprintf(
            '%s %d file(s): %s%d bytes of thumbnails and posters%s.',
            $dry ? 'Would recount' : 'Recounted',
            $rows,
            $difference >= 0 ? '+' : '',
            $difference,
            $measured > 0 ? " ({$measured} size(s) read from storage)" : '',
        ));

        return self::SUCCESS;
    }

    /**
     * A derived file whose size was never written down is measured in
     * storage. One that cannot be read stays uncounted.
     */
    private function measure(MediaStorage $storage): int
    {
        $measured = 0;

        MediaVariant::query()
            ->whereNull('size_bytes')
            ->whereNotNull('storage_key')
            ->chunkById(200, function ($variants) use ($storage, &$measured) {
                foreach ($variants as $variant) {
                    try {
                        $size = $storage->disk()->size((string) $variant->storage_key);
                    } catch (Throwable) {
                        continue;
                    }

                    // Straight to the table: the recount below does the adding up.
                    MediaVariant::query()->whereKey($variant->id)->toBase()->update(['size_bytes' => $size]);
                    $measured++;
                }
            });

        return $measured;
    }
}
