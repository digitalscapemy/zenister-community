/**
 * Text length the way X counts it: NFC first, every URL is 23, an emoji is
 * 2, code points in a few "light" ranges are 1 and everything else (CJK,
 * ...) is 2. Kept in step with App\Connectors\Manifest\WeightedText, which
 * has the final word on the server.
 */
const URL_LENGTH = 23;

const PATH =
    "[a-z0-9\\p{Script=Cyrillic}\\u00C0-\\u024F!*'();:=+,.$/%#\\[\\]\\-\\u2013_~@|&?]*";

const GENERIC_TLDS =
    'com|net|org|edu|gov|mil|int|info|biz|name|pro|mobi|app|dev|xyz|online|site|store|tech|blog|news|shop|club|live|cloud|design|art|page|link|media|studio|agency|digital|world|today|life|email|space|website|fun|top|icu|vip|work|one|global|group|network|academy|social';

const URLS = new RegExp(
    `(?<full>https?://[a-z0-9\\-._~%]+(?::\\d+)?(?:[/?#]${PATH})?)` +
        `|(?<![a-z0-9@＠$#＃_.\\-/])(?<bare>(?<labels>(?:[a-z0-9][a-z0-9\\-]*\\.)+)(?:(?<generic>${GENERIC_TLDS})|(?<country>[a-z]{2}))(?![a-z0-9\\-])(?::\\d+)?(?<path>[/?#]${PATH})?)`,
    'giu',
);

const EMOJI =
    /\p{Emoji_Presentation}|\p{Extended_Pictographic}️|⃣|\p{Regional_Indicator}{2}/u;

let segmenter: Intl.Segmenter | null | undefined;

function clusters(text: string): string[] {
    if (segmenter === undefined) {
        segmenter =
            typeof Intl !== 'undefined' && 'Segmenter' in Intl
                ? new Intl.Segmenter(undefined, { granularity: 'grapheme' })
                : null;
    }

    return segmenter === null
        ? Array.from(text)
        : Array.from(segmenter.segment(text), (part) => part.segment);
}

function withoutTrailingPunctuation(url: string): string {
    const trim = (value: string) => value.replace(/[.,;:!?']+$/, '');
    const count = (value: string, character: string) =>
        value.split(character).length - 1;

    let trimmed = trim(url);

    while (trimmed.endsWith(')') && count(trimmed, '(') < count(trimmed, ')')) {
        trimmed = trim(trimmed.slice(0, -1));
    }

    return trimmed;
}

/** Weight, in hundredths, of text that holds no URL. */
function plain(text: string): number {
    let weight = 0;

    for (const cluster of clusters(text)) {
        if (cluster.length > 1 && EMOJI.test(cluster)) {
            weight += 200;

            continue;
        }

        for (const character of cluster) {
            const code = character.codePointAt(0) ?? 0;

            weight +=
                code <= 4351 ||
                (code >= 8192 && code <= 8205) ||
                (code >= 8208 && code <= 8223) ||
                (code >= 8242 && code <= 8247)
                    ? 100
                    : 200;
        }
    }

    return weight;
}

export function weightedLength(input: string): number {
    if (input === '') {
        return 0;
    }

    const text = input.normalize('NFC');

    let weight = 0;
    let offset = 0;

    for (const match of text.matchAll(URLS)) {
        const groups = match.groups ?? {};
        const start = match.index ?? 0;

        if (groups.bare !== undefined) {
            const short =
                groups.labels.split('.').length - 1 === 1 &&
                groups.country !== undefined &&
                groups.path === undefined;

            // "name.cc" alone is not linked by X, except its own t.co.
            if (short && match[0].toLowerCase() !== 't.co') {
                continue;
            }
        }

        const url = withoutTrailingPunctuation(match[0]);

        if (url === '') {
            continue;
        }

        weight += plain(text.slice(offset, start)) + URL_LENGTH * 100;
        offset = start + url.length;
    }

    return Math.floor((weight + plain(text.slice(offset))) / 100);
}
