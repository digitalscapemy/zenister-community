<?php

namespace Database\Seeders;

use App\Connectors\ConnectorApps;
use App\Connectors\ConnectorCatalog;
use App\Connectors\Inbox\InboxKind;
use App\Entitlements\Entitlements;
use App\Entitlements\Feature;
use App\Entitlements\Limit;
use App\Enums\ChannelStatus;
use App\Enums\PostStatus;
use App\Enums\PostTargetStatus;
use App\Flows\FlowStatus;
use App\Flows\RunStatus;
use App\Inbox\ThreadStatus;
use App\Models\Channel;
use App\Models\Connector;
use App\Models\ConnectorApp;
use App\Models\Flow;
use App\Models\FlowRun;
use App\Models\InboxMessage;
use App\Models\InboxNote;
use App\Models\InboxThread;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\QueueSlot;
use App\Models\SavedReply;
use App\Models\Source;
use App\Models\SourceItem;
use App\Models\Team;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Local-only content for the demo workspace, so every screen can be looked
 * at with something in it: channels, posts, inbox threads, a month of
 * numbers, flows with runs.
 *
 *   php artisan db:seed --class=DemoContentSeeder
 *
 * Running it again replaces what it made before. The channels have no
 * tokens: nothing here can publish, and the sync clocks are pushed a year
 * ahead so the scheduler leaves the channels alone.
 */
class DemoContentSeeder extends Seeder
{
    private const PLATFORMS = ['facebook', 'instagram', 'youtube', 'google_business', 'linkedin', 'tiktok', 'bluesky', 'x'];

    private CarbonImmutable $now;

    private Team $team;

    private User $user;

    /** @var array<string, Channel> */
    private array $channels = [];

    public function run(): void
    {
        if (! app()->environment('local')) {
            $this->command?->warn('DemoContentSeeder only runs in the local environment.');

            return;
        }

        $user = User::query()->where('email', 'demo@zenister.test')->first();
        $team = $user?->teams()->first();

        if ($user === null || $team === null) {
            $this->command?->warn('Run DemoSeeder first.');

            return;
        }

        mt_srand(7);

        $this->user = $user;
        $this->team = $team;
        $this->now = CarbonImmutable::now();

        DB::transaction(function () {
            $this->clear();
            $this->unlockPlan();
            $this->switchOnConnectors();
            $this->seedChannels();
            $this->seedPosts();
            $this->seedChannelMetrics();
            $this->seedInbox();
            $this->seedFlows();
        });

        app(Entitlements::class)->forget($this->team);
        app(ConnectorApps::class)->flush();
    }

    private function clear(): void
    {
        $id = $this->team->id;

        foreach (['channel_metrics_daily', 'post_metrics_daily', 'insights_sync_states', 'flow_runs', 'source_items', 'inbox_notes', 'inbox_messages', 'inbox_threads', 'saved_replies', 'queue_slots'] as $table) {
            DB::table($table)->where('team_id', $id)->delete();
        }

        Flow::query()->where('team_id', $id)->forceDelete();
        Source::query()->where('team_id', $id)->delete();
        Post::query()->withTrashed()->where('team_id', $id)->forceDelete();
        Channel::query()->where('team_id', $id)->delete();
    }

    /**
     * The Free plan locks Inbox, Insights and the API. Open them for the
     * demo workspace the same way /admin does: with overrides.
     */
    private function unlockPlan(): void
    {
        $value = fn (mixed $value): array => ['value' => $value, 'expires_at' => null, 'note' => 'Demo data'];

        $this->team->forceFill(['limit_overrides' => [
            Feature::Inbox->value => $value(true),
            Feature::Insights->value => $value(true),
            Feature::Api->value => $value(true),
            Feature::Mcp->value => $value(true),
            Limit::Channels->value => $value(20),
            Limit::Members->value => $value(10),
            Limit::PostsMonthly->value => $value(500),
            Limit::ActiveFlows->value => $value(10),
            Limit::ApiCallsMonthly->value => $value(10000),
            Limit::InsightsHistoryDays->value => $value(365),
        ]])->save();
    }

    /**
     * A platform's inbox and numbers only show once a superadmin has set
     * the platform up and switched it on. Do that for the demo platforms
     * that are not set up yet, with made-up app credentials: the screens
     * work, connecting a real account does not. A platform that already
     * has an app (entered in /admin) is only switched on, never changed.
     */
    private function switchOnConnectors(): void
    {
        $apps = app(ConnectorApps::class);
        $catalog = app(ConnectorCatalog::class);

        foreach (self::PLATFORMS as $platform) {
            $definition = $catalog->get($platform);

            if ($definition === null) {
                continue;
            }

            // The app points at this row, so it comes first.
            Connector::query()->updateOrCreate(['platform' => $platform], ['enabled' => true]);

            if (! $apps->isConfigured($platform)) {
                $credentials = [];

                foreach ($definition->requiredFields() as $field) {
                    $credentials[$field->name] = 'demo-not-real';
                }

                (new ConnectorApp)->forceFill([
                    'platform' => $platform,
                    'label' => 'Demo (not a real app)',
                    'environment' => 'test',
                    'is_active' => true,
                    'credentials' => $credentials,
                    'created_by' => $this->user->id,
                ])->save();
            }

        }

        $apps->flush();
    }

    private function seedChannels(): void
    {
        $rows = [
            ['facebook', 'page', 'Kopi Tanjung', null, 'https://facebook.com/kopitanjung', ChannelStatus::Active],
            ['instagram', 'business', 'Kopi Tanjung', '@kopitanjung', 'https://instagram.com/kopitanjung', ChannelStatus::Active],
            ['youtube', 'channel', 'Kopi Tanjung Roastery', '@kopitanjung', 'https://youtube.com/@kopitanjung', ChannelStatus::Active],
            ['google_business', 'location', 'Kopi Tanjung, George Town', null, null, ChannelStatus::Active],
            ['linkedin', 'organization', 'Kopi Tanjung Sdn Bhd', null, 'https://linkedin.com/company/kopitanjung', ChannelStatus::Active],
            ['tiktok', 'profile', 'kopitanjung', '@kopitanjung', 'https://tiktok.com/@kopitanjung', ChannelStatus::Active],
            ['bluesky', 'profile', 'Kopi Tanjung', '@kopitanjung.bsky.social', 'https://bsky.app/profile/kopitanjung.bsky.social', ChannelStatus::Active],
            ['x', 'profile', 'Kopi Tanjung', '@kopitanjung', 'https://x.com/kopitanjung', ChannelStatus::ReconnectRequired],
        ];

        $farAhead = $this->now->addYear();

        foreach ($rows as $position => [$platform, $kind, $name, $handle, $url, $status]) {
            $channel = new Channel;
            $channel->forceFill([
                'team_id' => $this->team->id,
                'platform' => $platform,
                // LinkedIn only reports numbers for organisation pages.
                'external_id' => $platform === 'linkedin' ? 'urn:li:organization:demo' : 'demo-'.$platform,
                'kind' => $kind,
                'name' => $name,
                'handle' => $handle,
                'profile_url' => $url,
                'status' => $status,
                'status_reason' => $status === ChannelStatus::ReconnectRequired ? 'token_revoked' : null,
                'metadata' => ['demo' => true],
                'position' => $position,
                'connected_by' => $this->user->id,
                'last_published_at' => $this->now->subHours(5 + $position * 7),
                // Pushed ahead so the hourly health check does not call the platform.
                'last_health_check_at' => $farAhead,
            ])->save();

            $this->channels[$platform] = $channel;

            DB::table('insights_sync_states')->insert([
                'channel_id' => $channel->id,
                'team_id' => $this->team->id,
                'platform' => $platform,
                'status' => 'ok',
                'last_synced_at' => $farAhead,
                'last_attempt_at' => $farAhead,
                'retry_at' => $farAhead,
                'synced_through' => $this->now->subDay()->toDateString(),
                'created_at' => $this->now,
                'updated_at' => $this->now,
            ]);

            foreach (InboxKind::cases() as $kindCase) {
                DB::table('inbox_sync_states')->insert([
                    'id' => (string) Str::uuid(),
                    'channel_id' => $channel->id,
                    'stream' => $kindCase->value,
                    'last_synced_at' => $this->now->subMinutes(4),
                    'next_sync_at' => $farAhead,
                    'created_at' => $this->now,
                    'updated_at' => $this->now,
                ]);
            }
        }

        foreach (['instagram', 'facebook', 'bluesky'] as $platform) {
            foreach ([1, 3, 5] as $weekday) {
                foreach (['09:00', '18:30'] as $time) {
                    (new QueueSlot)->forceFill([
                        'team_id' => $this->team->id,
                        'channel_id' => $this->channels[$platform]->id,
                        'weekday' => $weekday,
                        'local_time' => $time,
                        'active' => true,
                    ])->save();
                }
            }
        }
    }

    private function seedPosts(): void
    {
        $bodies = [
            'New on the bar this week: a washed Gayo with notes of orange peel and brown sugar. Come taste it before it runs out.',
            'We open at 7.30 on Saturdays now. Early cup, quiet street, good light.',
            'How we dial in espresso every morning, in 40 seconds.',
            'Meet Hakim, who has roasted every batch since 2021.',
            'Three ways to brew our house blend at home, from easiest to fussiest.',
            'Rainy afternoon special: kopi gula melaka, hot or iced.',
            'Our beans are roasted on Tuesdays and Fridays. Order by noon for same day pickup.',
            'Behind the counter: cupping the new Liberica lot from Johor.',
            'Thank you for 5,000 followers. Free pastry with any coffee this Friday.',
            'Why we stopped using paper cups for dine in.',
            'Weekend brunch menu is back, with kaya french toast.',
            'A short guide to grind size, with pictures.',
            'We are hiring a weekend barista. Experience is nice, curiosity matters more.',
            'Latte art throwdown this Thursday, 8 pm. Sign up at the counter.',
            'Cold brew concentrate, now in 500 ml bottles.',
            'What "single origin" means, and when a blend is the better choice.',
        ];

        $sets = [
            ['instagram', 'facebook'],
            ['instagram', 'facebook', 'bluesky'],
            ['youtube', 'tiktok'],
            ['linkedin'],
            ['bluesky'],
            ['google_business', 'facebook'],
            ['instagram', 'tiktok'],
        ];

        $n = 0;

        // The last 30 days: published.
        for ($day = 30; $day >= 1; $day--) {
            foreach ($day % 3 === 0 ? [9, 18] : [11] as $hour) {
                $at = $this->localTime($this->now->subDays($day), $hour, ($n * 7) % 50);
                $this->post($bodies[$n % count($bodies)], $sets[$n % count($sets)], PostStatus::Published, $at);
                $n++;
            }
        }

        // One that went out to one channel only, and one that failed.
        $this->post('Our Deepavali opening hours, and the two days we are closed.', ['instagram', 'x'], PostStatus::Partial, $this->localTime($this->now->subDays(2), 15, 0));
        $this->post('A minute with the new roaster, start to first crack.', ['tiktok'], PostStatus::Failed, $this->localTime($this->now->subDay(), 20, 15));

        // The next two weeks: scheduled.
        for ($day = 1; $day <= 14; $day++) {
            if ($day % 4 === 0) {
                continue;
            }

            $at = $this->localTime($this->now->addDays($day), $day % 2 === 0 ? 9 : 18, 30);
            $this->post($bodies[$n % count($bodies)], $sets[$n % count($sets)], PostStatus::Scheduled, $at);
            $n++;
        }

        // Drafts.
        foreach (['Year end thank you post (needs photos from the team)', 'Menu change announcement, waiting for prices', 'Idea: a day in the roastery, as a thread'] as $body) {
            $this->post($body, ['instagram'], PostStatus::Draft, null);
        }
    }

    /**
     * @param  list<string>  $platforms
     */
    private function post(string $body, array $platforms, PostStatus $status, ?CarbonImmutable $at): void
    {
        $published = in_array($status, [PostStatus::Published, PostStatus::Partial], true);

        $post = new Post;
        $post->forceFill([
            'team_id' => $this->team->id,
            'author_id' => $this->user->id,
            'body' => $body,
            'status' => $status,
            'schedule_mode' => $status === PostStatus::Draft ? 'draft' : 'at',
            'scheduled_at' => $at,
            'timezone' => $this->team->timezone,
            'published_at' => $published ? $at : null,
            'sort_at' => $at ?? $this->now,
            'created_at' => ($at ?? $this->now)->subDays(2)->min($this->now),
        ])->save();

        foreach ($platforms as $index => $platform) {
            $channel = $this->channels[$platform];

            $targetStatus = match ($status) {
                PostStatus::Draft => PostTargetStatus::Draft,
                PostStatus::Scheduled => PostTargetStatus::Scheduled,
                PostStatus::Failed => PostTargetStatus::Failed,
                PostStatus::Partial => $index === 0 ? PostTargetStatus::Published : PostTargetStatus::Failed,
                default => PostTargetStatus::Published,
            };

            $failed = $targetStatus === PostTargetStatus::Failed;
            $out = $targetStatus === PostTargetStatus::Published;

            $target = new PostTarget;
            $target->forceFill([
                'team_id' => $this->team->id,
                'post_id' => $post->id,
                'channel_id' => $channel->id,
                'platform' => $platform,
                'post_type' => match ($platform) {
                    'youtube', 'tiktok' => 'video',
                    'google_business' => 'update',
                    default => 'feed',
                },
                'status' => $targetStatus,
                'scheduled_at' => $at,
                'due_at' => $targetStatus === PostTargetStatus::Scheduled ? $at : null,
                'attempts' => $out ? 1 : ($failed ? 3 : 0),
                'published_at' => $out ? $at : null,
                'external_id' => $out ? 'demo-'.Str::lower(Str::random(12)) : null,
                'external_url' => $out && $channel->profile_url !== null ? $channel->profile_url.'/posts/'.Str::lower(Str::random(8)) : null,
                'error_class' => $failed ? ($platform === 'x' ? 'reconnect_required' : 'user_error') : null,
                'error_code' => $failed ? ($platform === 'x' ? 'token_revoked' : 'video_too_long') : null,
                'error_message' => $failed
                    ? ($platform === 'x' ? 'X no longer accepts the saved sign-in for this account. Reconnect the channel, then retry.' : 'TikTok accepts videos of up to 10 minutes. This one is 12 minutes 40 seconds.')
                    : null,
                'usage_period' => $out ? $at?->startOfMonth()->toDateString() : null,
            ])->save();

            if ($out && $at !== null) {
                $this->postMetrics($target, $at);
            }
        }
    }

    /**
     * One row per day since the post went out, totals growing and then
     * flattening, the way a post's numbers do.
     */
    private function postMetrics(PostTarget $target, CarbonImmutable $publishedAt): void
    {
        $scale = ['instagram' => 1.4, 'facebook' => 1.0, 'youtube' => 2.2, 'tiktok' => 3.0, 'linkedin' => 0.5, 'bluesky' => 0.25, 'google_business' => 0.3][$target->platform] ?? 0.5;
        $final = (int) round($scale * mt_rand(600, 2600));
        $video = in_array($target->platform, ['youtube', 'tiktok'], true);

        $age = (int) $publishedAt->startOfDay()->diffInDays($this->now->startOfDay());
        $rows = [];
        $latest = [];

        for ($d = 0; $d <= $age; $d++) {
            $share = 1 - exp(-0.9 * ($d + 1));
            $impressions = (int) round($final * $share);
            $engagement = (int) round($impressions * (0.03 + mt_rand(0, 40) / 1000));
            $likes = (int) round($engagement * 0.7);
            $comments = (int) round($engagement * 0.12);

            $latest = [
                'impressions' => $impressions,
                'reach' => (int) round($impressions * 0.78),
                'engagement' => $engagement,
                'clicks' => $target->platform === 'bluesky' ? null : (int) round($impressions * 0.012),
                'video_views' => $video ? (int) round($impressions * 0.62) : null,
                'breakdown' => ['likes' => $likes, 'comments' => $comments, 'shares' => max(0, $engagement - $likes - $comments)],
            ];

            $rows[] = [
                'post_target_id' => $target->id,
                'day' => $publishedAt->addDays($d)->toDateString(),
                'team_id' => $this->team->id,
                'channel_id' => $target->channel_id,
                'impressions' => $latest['impressions'],
                'reach' => $latest['reach'],
                'engagement' => $latest['engagement'],
                'clicks' => $latest['clicks'],
                'video_views' => $latest['video_views'],
                'breakdown' => json_encode($latest['breakdown']),
                'synced_at' => $this->now,
            ];
        }

        DB::table('post_metrics_daily')->insert($rows);
        DB::table('post_targets')->where('id', $target->id)->update([
            'metrics_latest' => json_encode($latest),
            'metrics_synced_at' => $this->now,
        ]);
    }

    private function seedChannelMetrics(): void
    {
        $base = ['instagram' => 5120, 'facebook' => 3340, 'youtube' => 1890, 'tiktok' => 8760, 'linkedin' => 640, 'bluesky' => 410, 'google_business' => null, 'x' => 1230];

        foreach ($this->channels as $platform => $channel) {
            $followers = $base[$platform];
            $rows = [];

            // 60 days, so "compared with the period before" has something to compare.
            for ($day = 60; $day >= 0; $day--) {
                if ($platform === 'x' && $day < 6) {
                    continue; // Stopped syncing when the channel lost its sign-in.
                }

                $date = $this->now->subDays($day);
                $weekend = $date->isWeekend() ? 1.3 : 1.0;
                $trend = 1 + (60 - $day) / 150;
                $impressions = (int) round(($followers ?? 900) * 0.35 * $weekend * $trend * (0.75 + mt_rand(0, 50) / 100));
                $engagement = (int) round($impressions * (0.035 + mt_rand(0, 30) / 1000));

                if ($followers !== null) {
                    $followers += mt_rand(-2, 14);
                }

                $rows[] = [
                    'channel_id' => $channel->id,
                    'day' => $date->toDateString(),
                    'team_id' => $this->team->id,
                    'platform' => $platform,
                    'followers' => $followers,
                    'impressions' => $impressions,
                    'reach' => (int) round($impressions * 0.74),
                    'engagement' => $engagement,
                    'clicks' => $platform === 'bluesky' ? null : (int) round($impressions * 0.015),
                    'breakdown' => json_encode(['likes' => (int) round($engagement * 0.7), 'comments' => (int) round($engagement * 0.12), 'shares' => (int) round($engagement * 0.18)]),
                    'is_final' => $day > 2,
                    'synced_at' => $this->now,
                ];
            }

            DB::table('channel_metrics_daily')->insert($rows);
        }
    }

    private function seedInbox(): void
    {
        $post = PostTarget::query()->where('team_id', $this->team->id)->where('platform', 'instagram')->where('status', PostTargetStatus::Published)->orderByDesc('published_at')->with('post')->first();

        // [platform, kind, person, handle, rating, status, unread, minutes ago, messages (">" = our reply)]
        /** @var list<array{string, InboxKind, string, string|null, int|null, ThreadStatus, int, int, list<string>}> $threads */
        $threads = [
            ['instagram', InboxKind::Comment, 'Nurul Aisyah', '@nurulaisyah', null, ThreadStatus::Open, 2, 6, ['Is the Gayo available as beans too?', 'And do you ship to Ipoh?']],
            ['facebook', InboxKind::DirectMessage, 'Daniel Lim', null, null, ThreadStatus::Open, 1, 22, ['Hi, can I book the back room for 12 people next Saturday morning?', '>Hi Daniel, yes we can. What time were you thinking?', 'Around 10 am, for about two hours.']],
            ['google_business', InboxKind::Review, 'Priya Menon', null, 5, ThreadStatus::Open, 1, 55, ['Best flat white in George Town. Staff remembered my order on my second visit.']],
            ['google_business', InboxKind::Review, 'Marcus T.', null, 2, ThreadStatus::Open, 1, 180, ['Coffee was good but we waited 25 minutes on a Sunday and nobody told us why.']],
            ['youtube', InboxKind::Comment, 'homebrew_haziq', '@homebrew_haziq', null, ThreadStatus::Open, 1, 240, ['What grinder are you using at 0:22?']],
            ['bluesky', InboxKind::Mention, 'Sara Wong', '@sarawong.bsky.social', null, ThreadStatus::Open, 1, 300, ['Finally tried @kopitanjung.bsky.social on my Penang trip. The kopi gula melaka is worth the queue.']],
            ['instagram', InboxKind::DirectMessage, 'Farah Zulkifli', '@farahz', null, ThreadStatus::Open, 0, 420, ['Do you do wholesale for offices?', '>We do, from 2 kg a month. I will send you the price list here.', 'Great, thank you!', '>Sent. Tell me if anything is unclear.']],
            ['facebook', InboxKind::Comment, 'Ahmad Faiz', null, null, ThreadStatus::Open, 1, 600, ['Price for the 500 ml cold brew?']],
            ['instagram', InboxKind::Comment, 'kedaibuku.pulau', '@kedaibuku.pulau', null, ThreadStatus::Done, 0, 1500, ['Congrats on 5,000!', '>Thank you, neighbours!']],
            ['facebook', InboxKind::DirectMessage, 'Siti Hajar', null, null, ThreadStatus::Done, 0, 2900, ['Are you open on public holidays?', '>Yes, 8 am to 6 pm on public holidays.', 'Thanks!']],
            ['youtube', InboxKind::Comment, 'Wei Jie', '@weijie', null, ThreadStatus::Done, 0, 4300, ['More videos like this please.', '>More coming this month.']],
            ['google_business', InboxKind::Review, 'Aishah R.', null, 4, ThreadStatus::Done, 0, 7200, ['Lovely space, a bit loud at lunch.', '>Thank you Aishah. Mornings before 11 are the quiet hours, hope to see you then.']],
        ];

        foreach ($threads as $i => [$platform, $kind, $name, $handle, $rating, $status, $unread, $minutesAgo, $messages]) {
            $channel = $this->channels[$platform];
            $last = $this->now->subMinutes($minutesAgo);
            $participant = ['id' => 'demo-person-'.$i, 'name' => $name, 'handle' => $handle, 'avatar_url' => null, 'profile_url' => null];
            $onPost = $kind === InboxKind::Comment && $platform === 'instagram' && $post !== null;
            $inbound = array_values(array_filter($messages, fn (string $m) => ! str_starts_with($m, '>')));
            $lastText = ltrim((string) end($messages), '>');

            $thread = new InboxThread;
            $thread->forceFill([
                'team_id' => $this->team->id,
                'channel_id' => $channel->id,
                'platform' => $platform,
                'kind' => $kind,
                'external_thread_id' => 'demo-thread-'.$i,
                'post_target_id' => $onPost ? $post->id : null,
                'external_post_id' => $kind === InboxKind::Comment ? 'demo-post-'.$i : null,
                'post_excerpt' => $kind === InboxKind::Comment ? ($onPost ? Str::limit((string) $post->post->body, 120) : 'How we dial in espresso every morning, in 40 seconds.') : null,
                'participant' => $participant,
                'participant_external_id' => $participant['id'],
                'participant_search' => mb_strtolower(trim($name.' '.$handle)),
                'status' => $status,
                'assignee_id' => $i === 1 ? $this->user->id : null,
                'rating' => $rating,
                'unread_count' => $unread,
                'message_count' => count($messages),
                'last_message_at' => $last,
                'last_inbound_at' => $inbound === [] ? null : $last,
                'last_message_preview' => Str::limit($lastText, 140),
                'reply_window_ends_at' => $kind === InboxKind::DirectMessage ? $last->addHours(24) : null,
            ])->save();

            $count = count($messages);

            foreach ($messages as $j => $text) {
                $ours = str_starts_with($text, '>');
                $sentAt = $last->subMinutes(($count - 1 - $j) * 9);

                (new InboxMessage)->forceFill([
                    'team_id' => $this->team->id,
                    'channel_id' => $channel->id,
                    'thread_id' => $thread->id,
                    'external_id' => "demo-message-{$i}-{$j}",
                    'direction' => $ours ? InboxMessage::OUT : InboxMessage::IN,
                    'from_self' => $ours,
                    'author' => $ours ? null : $participant,
                    'body' => ltrim($text, '>'),
                    'delivery_status' => $ours ? InboxMessage::SENT : null,
                    'sent_by' => $ours ? $this->user->id : null,
                    'sent_via' => $ours ? 'web' : null,
                    'sent_at' => $sentAt,
                ])->save();
            }

            if ($i === 3) {
                (new InboxNote)->forceFill([
                    'team_id' => $this->team->id,
                    'thread_id' => $thread->id,
                    'author_id' => $this->user->id,
                    'body' => 'Sunday 17th: the grinder jammed for half an hour. Apologise and offer a drink on us.',
                ])->save();
            }
        }

        $replies = [
            'Opening hours' => 'We are open 7.30 am to 6 pm on weekdays and 8 am to 6 pm on weekends and public holidays.',
            'Wholesale' => 'Thanks for asking! We supply offices and cafes from 2 kg a month. Send us your address and we will reply with the price list.',
            'Thank you' => 'Thank you, that made our day. See you again soon!',
        ];

        foreach ($replies as $title => $body) {
            (new SavedReply)->forceFill(['team_id' => $this->team->id, 'title' => $title, 'body' => $body, 'usage_count' => mt_rand(2, 30), 'created_by' => $this->user->id])->save();
        }
    }

    private function seedFlows(): void
    {
        $url = 'https://kopitanjung.example/journal/feed.xml';

        $source = new Source;
        $source->forceFill([
            'team_id' => $this->team->id,
            'kind' => 'rss',
            'url' => $url,
            'url_hash' => Source::hashUrl($url),
            'title' => 'Kopi Tanjung Journal',
            'site_url' => 'https://kopitanjung.example/journal',
            // Paused, so the feed poller does not fetch a made-up address.
            'status' => 'paused',
            'baselined_at' => $this->now->subDays(20),
            'last_polled_at' => $this->now->subMinutes(12),
            'last_item_at' => $this->now->subDays(2),
            'created_by' => $this->user->id,
        ])->save();

        $items = [];

        foreach (['Notes from the Gayo harvest' => 2, 'How to store beans in a humid kitchen' => 9, 'Why we roast lighter than we used to' => 16] as $title => $daysAgo) {
            $item = new SourceItem;
            $item->forceFill([
                'team_id' => $this->team->id,
                'source_id' => $source->id,
                'guid_hash' => hash('sha256', $title),
                'url' => 'https://kopitanjung.example/journal/'.Str::slug($title),
                'title' => $title,
                'summary' => 'From the Kopi Tanjung journal.',
                'published_at' => $this->now->subDays($daysAgo),
                'triggered' => true,
            ])->save();
            $items[] = [$item, $daysAgo];
        }

        $channelIds = [$this->channels['facebook']->id, $this->channels['bluesky']->id];

        $rss = $this->flow('Journal to Facebook and Bluesky', 'rss_to_queue', FlowStatus::Active, 'source_item_found', ['source_id' => $source->id], [[
            'type' => 'create_post',
            'delay_minutes' => 0,
            'config' => ['mode' => 'queue', 'channel_ids' => $channelIds, 'text_template' => "{{item.title}}\n\n{{item.link}}", 'include_image' => true],
        ]]);

        // Oldest first, so the flow's "last run" ends up as the newest.
        foreach (array_reverse($items) as [$item, $daysAgo]) {
            $this->flowRun($rss, RunStatus::Succeeded, $this->now->subDays($daysAgo), 'New item: '.$item->title, ['item.title' => (string) $item->title, 'item.link' => (string) $item->url], ['source_id' => $source->id], ['source_item_id' => $item->id], 'Queued a post for 2 channels.');
        }

        $failed = $this->flow('Tell me when a post fails', 'failed_notify', FlowStatus::Active, 'post_failed', ['channel_ids' => []], [[
            'type' => 'notify',
            'delay_minutes' => 0,
            'config' => ['audience' => 'creator', 'channels' => ['in_app', 'email'], 'message' => 'A post to {{channel.name}} failed: {{error.message}}'],
        ]]);

        $this->flowRun($failed, RunStatus::Succeeded, $this->now->subDays(2), 'A post to Kopi Tanjung (X) failed', ['channel.name' => 'Kopi Tanjung', 'error.message' => 'Reconnect the channel, then retry.'], ['platform' => 'x', 'channel_id' => $this->channels['x']->id], [], 'Told 1 person in the app and by email.');
        $this->flowRun($failed, RunStatus::Succeeded, $this->now->subDay(), 'A post to kopitanjung (TikTok) failed', ['channel.name' => 'kopitanjung', 'error.message' => 'TikTok accepts videos of up to 10 minutes.'], ['platform' => 'tiktok', 'channel_id' => $this->channels['tiktok']->id], [], 'Told 1 person in the app and by email.');

        $keyword = $this->flow('Answer "price" comments', 'keyword_reply', FlowStatus::Paused, 'message_keyword_matched', ['channel_ids' => [$this->channels['instagram']->id, $this->channels['facebook']->id], 'kinds' => ['comment'], 'keywords' => ['price', 'harga', 'how much'], 'match' => 'any'], [[
            'type' => 'reply_comment',
            'delay_minutes' => 0,
            'config' => ['text' => 'Hi {{author.name}}, our price list is at kopitanjung.example/menu. Ask us anything here!'],
        ]]);

        $this->flowRun($keyword, RunStatus::Failed, $this->now->subDays(4), 'Ahmad Faiz commented "Price for the 500 ml cold brew?"', ['author.name' => 'Ahmad Faiz'], ['platform' => 'facebook', 'kind' => 'comment'], [], null, 'Facebook did not accept the reply: the comment was removed before we answered.');
    }

    /**
     * @param  array<string, mixed>  $triggerConfig
     * @param  list<array<string, mixed>>  $actions
     */
    private function flow(string $name, string $recipe, FlowStatus $status, string $trigger, array $triggerConfig, array $actions): Flow
    {
        $flow = new Flow;
        $flow->forceFill([
            'team_id' => $this->team->id,
            'name' => $name,
            'recipe_key' => $recipe,
            'status' => $status,
            'trigger_type' => $trigger,
            'trigger_config' => $triggerConfig,
            'conditions' => [],
            'actions' => $actions,
            'created_by' => $this->user->id,
        ])->save();

        return $flow;
    }

    /**
     * @param  array<string, string>  $variables
     * @param  array<string, mixed>  $facts
     * @param  array<string, mixed>  $refs
     */
    private function flowRun(Flow $flow, RunStatus $status, CarbonImmutable $at, string $summary, array $variables, array $facts, array $refs, ?string $output, ?string $error = null): void
    {
        $key = 'demo:'.Str::uuid();
        $action = $flow->actions[0];

        (new FlowRun)->forceFill([
            'team_id' => $this->team->id,
            'flow_id' => $flow->id,
            'flow_version' => 1,
            'trigger_key' => $key,
            'status' => $status,
            'context' => ['type' => $flow->trigger_type->value, 'key' => $key, 'summary' => $summary, 'variables' => $variables, 'facts' => $facts, 'refs' => $refs, 'chain' => [], 'subject_key' => null],
            'actions' => $flow->actions,
            'steps' => [[
                'type' => $action['type'],
                'status' => $error === null ? 'succeeded' : 'failed',
                'output' => $output === null ? null : ['summary' => $output],
                'error' => $error === null ? null : ['code' => 'platform_refused', 'message' => $error],
                'wait_until' => null,
                'started_at' => $at->toIso8601String(),
                'finished_at' => $at->addSeconds(2)->toIso8601String(),
            ]],
            'current_step' => 1,
            'error' => $error,
            'started_at' => $at,
            'finished_at' => $at->addSeconds(2),
            'created_at' => $at,
            'updated_at' => $at,
        ])->save();

        $flow->forceFill([
            'run_count' => $flow->run_count + 1,
            'last_run_at' => $at,
            'last_run_status' => $status->value,
        ])->save();
    }

    /**
     * A moment on the given day at a wall clock time of the workspace.
     */
    private function localTime(CarbonImmutable $day, int $hour, int $minute): CarbonImmutable
    {
        return $day->setTimezone($this->team->timezone ?? 'UTC')->setTime($hour, $minute)->utc();
    }
}
