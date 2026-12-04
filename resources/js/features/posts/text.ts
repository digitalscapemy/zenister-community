import { weightedLength } from '@/lib/weighted-text';
import type { PostChannelLimits } from '@/types';

type CountBy = PostChannelLimits['count_by'];

let segmenter: Intl.Segmenter | null | undefined;

function graphemes(text: string): number {
    if (segmenter === undefined) {
        segmenter =
            typeof Intl !== 'undefined' && 'Segmenter' in Intl
                ? new Intl.Segmenter(undefined, { granularity: 'grapheme' })
                : null;
    }

    if (segmenter === null) {
        return Array.from(text).length;
    }

    let count = 0;

    for (const _ of segmenter.segment(text)) {
        void _;
        count++;
    }

    return count;
}

const encoder = typeof TextEncoder === 'undefined' ? null : new TextEncoder();

/**
 * How long a text is the way a platform counts it: what a reader sees as
 * one character (graphemes), code points (chars) or UTF-8 bytes. Matches
 * App\Connectors\Manifest\PostType::textLength.
 */
export function countText(text: string, by: CountBy): number {
    if (by === 'graphemes') {
        return graphemes(text);
    }

    if (by === 'bytes') {
        return encoder ? encoder.encode(text).length : text.length;
    }

    if (by === 'weighted') {
        return weightedLength(text);
    }

    return Array.from(text).length;
}

/** The first line or two of a post, for lists and chips. */
export function excerpt(text: string | null, length = 140): string {
    const flat = (text ?? '').replace(/\s+/g, ' ').trim();

    if (flat.length <= length) {
        return flat;
    }

    return `${flat.slice(0, length).trimEnd()}…`;
}
