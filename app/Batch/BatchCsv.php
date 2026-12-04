<?php

namespace App\Batch;

use App\Models\BatchImport;
use Illuminate\Validation\ValidationException;

/**
 * Reads the CSV (or the cells pasted from a spreadsheet) of a batch.
 *
 * Tolerant about the header: case, spaces and punctuation do not matter and
 * common other names are understood ("Caption" is `text`). Strict about the
 * structure: a quote that never closes, two columns that mean the same
 * field, or no usable column at all refuse the whole import with a sentence
 * that says what to change. What is inside the cells is not judged here:
 * every row is kept and checked by RowChecker.
 */
final class BatchCsv
{
    /** The columns of the template, in order, with what goes in them. */
    public const COLUMNS = [
        'text' => 'The caption of the post.',
        'date' => 'The day it goes out, as 2026-12-01.',
        'time' => 'The time it goes out, as 09:00 or 9:00 am, in the timezone of the batch.',
        'channels' => 'Channel names or handles, separated by | (empty = the default channels of the batch).',
        'media' => 'https links or media IDs, separated by | (links are imported into the media library).',
        'post_type' => 'Optional. The kind of post, like feed, reel or story, for channels that have it.',
        'title' => 'Optional. A title, for channels that take one (YouTube, Pinterest, TikTok, Tumblr).',
        'link' => 'Optional. A destination link, for channels that take one (Pinterest).',
    ];

    /** Normalised header => field. `scheduled_at` is a date and a time in one cell. */
    private const ALIASES = [
        'text' => 'text', 'caption' => 'text', 'content' => 'text', 'body' => 'text', 'message' => 'text', 'post' => 'text', 'copy' => 'text', 'posttext' => 'text',
        'date' => 'date', 'day' => 'date', 'scheduleddate' => 'date', 'publishdate' => 'date', 'postdate' => 'date',
        'time' => 'time', 'hour' => 'time', 'scheduledtime' => 'time', 'publishtime' => 'time', 'posttime' => 'time',
        'scheduledat' => 'scheduled_at', 'datetime' => 'scheduled_at', 'when' => 'scheduled_at', 'schedule' => 'scheduled_at', 'publishat' => 'scheduled_at', 'scheduled' => 'scheduled_at',
        'channels' => 'channels', 'channel' => 'channels', 'accounts' => 'channels', 'account' => 'channels', 'profiles' => 'channels', 'profile' => 'channels', 'channelids' => 'channels',
        'media' => 'media', 'mediaurls' => 'media', 'mediaurl' => 'media', 'images' => 'media', 'image' => 'media', 'imageurl' => 'media', 'imageurls' => 'media', 'video' => 'media', 'videourl' => 'media', 'files' => 'media',
        'mediaids' => 'media_ids', 'mediaid' => 'media_ids',
        'posttype' => 'post_type', 'type' => 'post_type', 'format' => 'post_type',
        'title' => 'title',
        'link' => 'link', 'linkurl' => 'link', 'destination' => 'link', 'destinationlink' => 'link',
    ];

    /** The order cells are read in when the first line is not a header. */
    private const POSITIONAL = ['text', 'date', 'time', 'channels', 'media'];

    /**
     * @return array{
     *     header: bool,
     *     columns: array<string, string>,
     *     ignored: list<string>,
     *     rows: list<array<string, string>>,
     * }  `columns` is header => field; each row is field => cell.
     *
     * @throws ValidationException
     */
    public static function parse(string $text, int $maxRows = BatchImport::MAX_ROWS): array
    {
        if (strlen($text) > BatchImport::MAX_CSV_BYTES) {
            throw self::refuse('This file is too large. A batch import can be up to 5 MB.');
        }

        // The byte order mark Excel puts in front of UTF-8 files.
        if (str_starts_with($text, "\xEF\xBB\xBF")) {
            $text = substr($text, 3);
        }

        if (! mb_check_encoding($text, 'UTF-8')) {
            throw self::refuse('This file is not saved as UTF-8. In your spreadsheet, export it as "CSV UTF-8" and try again.');
        }

        $records = self::records($text, self::delimiter($text));

        // Lines with nothing in them are not rows.
        $records = array_values(array_filter($records, fn (array $cells) => implode('', array_map('trim', $cells)) !== ''));

        if ($records === []) {
            throw self::refuse('There is nothing to import. Add at least one row.');
        }

        [$fields, $columns, $ignored, $header] = self::header($records[0]);

        if ($header) {
            array_shift($records);
        }

        if (count($records) > $maxRows) {
            throw self::refuse('A batch can hold up to '.number_format(BatchImport::MAX_ROWS).' rows. This would make '.number_format(count($records) + BatchImport::MAX_ROWS - $maxRows).'. Split it into smaller files.');
        }

        $rows = [];

        foreach ($records as $cells) {
            $row = [];

            foreach ($fields as $index => $field) {
                if ($field !== null && isset($cells[$index]) && trim($cells[$index]) !== '') {
                    $row[$field] = trim($cells[$index]);
                }
            }

            $rows[] = $row;
        }

        return ['header' => $header, 'columns' => $columns, 'ignored' => $ignored, 'rows' => $rows];
    }

    /**
     * The CSV people download to start from: the header and two examples.
     */
    public static function template(): string
    {
        $lines = [
            array_keys(self::COLUMNS),
            ['Our winter menu is here. Come and try it this weekend.', '2026-12-01', '09:00', '', 'https://example.com/photos/winter-menu.jpg', '', '', ''],
            ["A caption can have more than one line.\nJust keep it inside quotes.", '2026-12-02', '5:30 pm', '@yourhandle | Your Page name', '', '', '', ''],
        ];

        return implode("\r\n", array_map(self::line(...), $lines))."\r\n";
    }

    /**
     * One CSV line. Cells that could be read as a formula by a spreadsheet
     * are not produced here, so nothing needs neutralising.
     *
     * @param  list<string>  $cells
     */
    private static function line(array $cells): string
    {
        return implode(',', array_map(
            fn (string $cell) => preg_match('/[",\r\n]/', $cell) === 1 ? '"'.str_replace('"', '""', $cell).'"' : $cell,
            $cells,
        ));
    }

    /**
     * Which field each cell of the first line names.
     *
     * @param  list<string>  $first
     * @return array{0: list<string|null>, 1: array<string, string>, 2: list<string>, 3: bool} fields by position, header => field, ignored headers, whether the line was a header
     *
     * @throws ValidationException
     */
    private static function header(array $first): array
    {
        $fields = [];
        $columns = [];
        $ignored = [];
        $names = [];

        foreach ($first as $cell) {
            $label = trim($cell);
            $field = self::ALIASES[self::normalise($label)] ?? null;

            $fields[] = $field;

            if ($field === null) {
                if ($label !== '') {
                    $ignored[] = $label;
                }

                continue;
            }

            if (isset($names[$field])) {
                throw self::refuse("Two columns are both read as \"{$field}\": \"{$names[$field]}\" and \"{$label}\". Keep one of them and import again.");
            }

            $names[$field] = $label;
            $columns[$label] = $field;
        }

        if ($names === []) {
            // No header at all: the cells are read by position.
            if (count($first) > count(self::POSITIONAL)) {
                throw self::refuse('The first line must name the columns. Use: '.implode(', ', array_keys(self::COLUMNS)).'.');
            }

            $fields = array_slice(self::POSITIONAL, 0, count($first));

            return [$fields, array_combine($fields, $fields), [], false];
        }

        if (isset($names['scheduled_at']) && (isset($names['date']) || isset($names['time']))) {
            throw self::refuse("Use either \"{$names['scheduled_at']}\" or separate date and time columns, not both.");
        }

        if (! isset($names['text']) && ! isset($names['media']) && ! isset($names['media_ids'])) {
            throw self::refuse('There is no "text" or "media" column, so the rows would be empty. Name the columns: '.implode(', ', array_keys(self::COLUMNS)).'.');
        }

        return [$fields, $columns, $ignored, true];
    }

    /**
     * Comma, semicolon or tab (cells pasted from a spreadsheet): whichever
     * the first line uses most outside quotes.
     */
    private static function delimiter(string $text): string
    {
        $counts = [',' => 0, ';' => 0, "\t" => 0];
        $quoted = false;
        $started = false;
        $length = strlen($text);

        for ($i = 0; $i < $length; $i++) {
            $char = $text[$i];

            if ($char === '"') {
                $quoted = ! $quoted;
                $started = true;
            } elseif (! $quoted && ($char === "\n" || $char === "\r")) {
                // Empty lines at the top are skipped; the first line with something on it decides.
                if ($started) {
                    break;
                }
            } elseif (! $quoted && isset($counts[$char])) {
                $counts[$char]++;
                $started = true;
            } else {
                $started = true;
            }
        }

        arsort($counts);

        return (string) array_key_first($counts);
    }

    /**
     * Split the text into records of cells (RFC 4180): a quoted cell may
     * hold the delimiter, line breaks and doubled quotes.
     *
     * @return list<list<string>>
     *
     * @throws ValidationException
     */
    private static function records(string $text, string $delimiter): array
    {
        $records = [];
        $record = [];
        $cell = '';
        $quoted = false;
        $wasQuoted = false;
        $line = 1;
        $openedOn = 1;
        $length = strlen($text);

        for ($i = 0; $i < $length; $i++) {
            $char = $text[$i];

            if ($quoted) {
                if ($char === '"') {
                    if (($text[$i + 1] ?? '') === '"') {
                        $cell .= '"';
                        $i++;
                    } else {
                        $quoted = false;
                    }
                } else {
                    if ($char === "\n") {
                        $line++;
                    }

                    // Line breaks inside a cell are kept, as plain "\n".
                    if ($char === "\r") {
                        if (($text[$i + 1] ?? '') !== "\n") {
                            $cell .= "\n";
                            $line++;
                        }
                    } else {
                        $cell .= $char;
                    }
                }

                continue;
            }

            if ($char === '"' && trim($cell) === '' && ! $wasQuoted) {
                $quoted = true;
                $wasQuoted = true;
                $openedOn = $line;
                $cell = '';
            } elseif ($char === $delimiter) {
                $record[] = $cell;
                $cell = '';
                $wasQuoted = false;
            } elseif ($char === "\n" || $char === "\r") {
                if ($char === "\r" && ($text[$i + 1] ?? '') === "\n") {
                    $i++;
                }

                $record[] = $cell;
                $records[] = $record;
                $record = [];
                $cell = '';
                $wasQuoted = false;
                $line++;
            } elseif (! $wasQuoted || trim($char) !== '') {
                // Anything after a closing quote but spaces is kept as written.
                $cell .= $char;
            }
        }

        if ($quoted) {
            throw self::refuse("A quoted cell that starts on line {$openedOn} is never closed. Check for a missing \" and import again.");
        }

        if ($cell !== '' || $record !== [] || $wasQuoted) {
            $record[] = $cell;
            $records[] = $record;
        }

        return $records;
    }

    private static function normalise(string $header): string
    {
        return (string) preg_replace('/[^a-z0-9]/', '', mb_strtolower($header));
    }

    private static function refuse(string $message): ValidationException
    {
        return ValidationException::withMessages(['csv' => $message]);
    }
}
