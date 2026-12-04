import { ArrowDown, ExternalLink } from 'lucide-react';
import { PlatformIcon, platformName } from '@/components/zen/platform-icon';
import { cn } from '@/lib/utils';
import { exact, instantLabel, meaning, short } from './format';
import { MetricNote } from './metric-note';
import type {
    InsightsChannel,
    InsightsPost,
    MetricKey,
    PostSort,
} from './types';

type Props = {
    posts: InsightsPost[];
    channels: Map<string, InsightsChannel>;
    timezone: string;
    /** Leave out to show the posts in the order given, without sort buttons. */
    sort?: PostSort;
    onSort?: (sort: PostSort) => void;
    /** A shorter table: no reach and clicks (the top posts list). */
    compact?: boolean;
    /** Opens the post's detail. Leave out for a table that only lists. */
    onOpen?: (post: InsightsPost) => void;
};

const COLUMNS: { key: Exclude<PostSort, 'published_at'>; label: string }[] = [
    { key: 'impressions', label: 'Impressions' },
    { key: 'reach', label: 'Reach' },
    { key: 'engagement', label: 'Engagement' },
    { key: 'clicks', label: 'Clicks' },
];

const PARTS: [string, string][] = [
    ['likes', 'likes'],
    ['comments', 'comments'],
    ['shares', 'shares'],
    ['saves', 'saves'],
];

/** "30 likes · 4 comments", from the parts the platform reported. */
function parts(post: InsightsPost): string | undefined {
    const known = PARTS.filter(
        ([key]) => post.breakdown[key] !== undefined,
    ).map(([key, label]) => `${exact(post.breakdown[key])} ${label}`);

    return known.length > 0 ? known.join(' · ') : undefined;
}

/** Published posts with their newest numbers. */
export function PostsTable({
    posts,
    channels,
    timezone,
    sort,
    onSort,
    compact = false,
    onOpen,
}: Props) {
    const columns = compact
        ? COLUMNS.filter(
              (column) =>
                  column.key === 'impressions' || column.key === 'engagement',
          )
        : COLUMNS;

    const heading = (key: PostSort, label: string) =>
        onSort ? (
            <button
                type="button"
                onClick={() => onSort(key)}
                data-test={`sort-${key}`}
                className={cn(
                    'inline-flex items-center gap-1 rounded-md text-xs font-semibold outline-none hover:text-foreground focus-visible:ring-2 focus-visible:ring-foreground',
                    sort === key ? 'text-foreground' : 'text-muted-foreground',
                )}
            >
                {label}
                {sort === key && <ArrowDown className="size-3" />}
            </button>
        ) : (
            <span className="text-xs font-semibold text-muted-foreground">
                {label}
            </span>
        );

    return (
        <div className="-mx-2 overflow-x-auto">
            <table
                className={cn(
                    'w-full border-separate border-spacing-0 text-[15px]',
                    compact ? 'min-w-[520px]' : 'min-w-[760px]',
                )}
            >
                <caption className="sr-only">
                    Published posts with their numbers
                </caption>
                <thead>
                    <tr>
                        <th scope="col" className="px-2 pb-3 text-left">
                            <span className="text-xs font-semibold text-muted-foreground">
                                Post
                            </span>
                        </th>
                        <th
                            scope="col"
                            aria-sort={
                                sort === 'published_at' ? 'descending' : 'none'
                            }
                            className="px-2 pb-3 text-left"
                        >
                            {heading('published_at', 'Published')}
                        </th>
                        {columns.map(({ key, label }) => (
                            <th
                                key={key}
                                scope="col"
                                aria-sort={sort === key ? 'descending' : 'none'}
                                className="px-2 pb-3 text-right"
                            >
                                {heading(key, label)}
                            </th>
                        ))}
                    </tr>
                </thead>
                <tbody>
                    {posts.map((post) => {
                        const channel = channels.get(post.channel_id);

                        return (
                            <tr
                                key={post.id}
                                data-test="insights-post-row"
                                className="group"
                            >
                                <th
                                    scope="row"
                                    className="w-full max-w-0 rounded-l-xl border-t border-white/[0.06] px-2 py-3 text-left font-normal group-hover:bg-white/[0.04]"
                                >
                                    <span className="flex min-w-0 items-center gap-3">
                                        <PlatformIcon
                                            platform={post.platform}
                                            size="sm"
                                        />
                                        {onOpen ? (
                                            <button
                                                type="button"
                                                onClick={() => onOpen(post)}
                                                data-test="insights-post-open"
                                                className="min-w-0 flex-1 rounded-lg text-left outline-none focus-visible:ring-2 focus-visible:ring-foreground"
                                            >
                                                <span className="block truncate font-medium group-hover:underline">
                                                    {post.text || 'No caption'}
                                                </span>
                                                <span className="block truncate text-xs text-muted-foreground">
                                                    {channel?.name ??
                                                        platformName(
                                                            post.platform,
                                                        )}
                                                    <span className="sr-only">
                                                        . Open the numbers of
                                                        this post
                                                    </span>
                                                </span>
                                            </button>
                                        ) : (
                                            <span className="min-w-0 flex-1">
                                                <span className="block truncate font-medium">
                                                    {post.text || 'No caption'}
                                                </span>
                                                <span className="block truncate text-xs text-muted-foreground">
                                                    {channel?.name ??
                                                        platformName(
                                                            post.platform,
                                                        )}
                                                </span>
                                            </span>
                                        )}
                                        {post.permalink && (
                                            <a
                                                href={post.permalink}
                                                target="_blank"
                                                rel="noreferrer noopener"
                                                className="shrink-0 rounded-md p-1.5 text-muted-foreground outline-none hover:text-foreground focus-visible:ring-2 focus-visible:ring-foreground"
                                            >
                                                <ExternalLink className="size-4" />
                                                <span className="sr-only">
                                                    Open on{' '}
                                                    {platformName(
                                                        post.platform,
                                                    )}
                                                </span>
                                            </a>
                                        )}
                                    </span>
                                </th>
                                <td className="border-t border-white/[0.06] px-2 py-3 font-mono text-xs whitespace-nowrap text-muted-foreground group-hover:bg-white/[0.04]">
                                    {instantLabel(post.published_at, timezone)}
                                </td>
                                {columns.map(({ key }) => {
                                    const value = post.metrics[key];
                                    const note =
                                        channel?.notes[key as MetricKey] ??
                                        `${platformName(post.platform)} does not report this metric`;

                                    return (
                                        <td
                                            key={key}
                                            title={
                                                value === null
                                                    ? post.synced_at
                                                        ? note
                                                        : 'Not synced yet'
                                                    : key === 'engagement'
                                                      ? (parts(post) ??
                                                        exact(value))
                                                      : exact(value)
                                            }
                                            className={cn(
                                                'border-t border-white/[0.06] px-2 py-3 text-right font-mono text-sm tabular-nums group-hover:bg-white/[0.04] last:rounded-r-xl',
                                                value === null &&
                                                    'text-muted-foreground/60',
                                            )}
                                        >
                                            {short(value)}
                                            {value !== null && (
                                                <MetricNote
                                                    note={meaning(channel, key)}
                                                />
                                            )}
                                        </td>
                                    );
                                })}
                            </tr>
                        );
                    })}
                </tbody>
            </table>
        </div>
    );
}
