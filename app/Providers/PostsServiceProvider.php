<?php

namespace App\Providers;

use App\Enums\PostStatus;
use App\Models\Channel;
use App\Models\Media;
use App\Models\PostMedia;
use App\Observers\ChannelObserver;
use App\Posts\EloquentMediaLibrary;
use App\Posts\MediaLibrary;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\ServiceProvider;

/**
 * Wires the posts module to its neighbours: the media library it reads
 * files from, and the channels whose status decides whether posts go out.
 */
class PostsServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(MediaLibrary::class, EloquentMediaLibrary::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Reconnect, pause, resume, disconnect: scheduled posts follow the channel.
        Channel::observe(ChannelObserver::class);

        // A file on a post that is scheduled or going out must not be deleted.
        if (class_exists(Media::class)) {
            Media::resolveInUseUsing(fn (Media $media): bool => PostMedia::query()
                ->where('media_id', $media->id)
                ->whereHas('post', fn (Builder $post) => $post->whereIn('status', [PostStatus::Scheduled->value, PostStatus::Publishing->value]))
                ->exists());
        }
    }
}
