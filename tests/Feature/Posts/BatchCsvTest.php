<?php

use App\Batch\BatchCsv;
use App\Batch\BatchTime;
use App\Batch\ChannelMatcher;
use App\Models\BatchImport;
use App\Models\Channel;
use Illuminate\Validation\ValidationException;

/*
| Reading the file: tolerant about the header, strict about the structure
*/
it('reads a file with a byte order mark, Windows line ends and loosely spelled headers', function () {
    $csv = "\xEF\xBB\xBF Caption ,Publish Date,TIME,Channel,Image URL\r\nHello,2026-12-01,09:00,@ada,https://cdn.example.com/a.jpg\r\nSecond,2026-12-02,10:30,,\r\n";

    $parsed = BatchCsv::parse($csv);

    expect($parsed['header'])->toBeTrue()
        ->and($parsed['columns'])->toBe(['Caption' => 'text', 'Publish Date' => 'date', 'TIME' => 'time', 'Channel' => 'channels', 'Image URL' => 'media'])
        ->and($parsed['ignored'])->toBe([])
        ->and($parsed['rows'])->toBe([
            ['text' => 'Hello', 'date' => '2026-12-01', 'time' => '09:00', 'channels' => '@ada', 'media' => 'https://cdn.example.com/a.jpg'],
            ['text' => 'Second', 'date' => '2026-12-02', 'time' => '10:30'],
        ]);
});

it('keeps line breaks, commas and doubled quotes inside a quoted cell', function () {
    $csv = "text,date,time\n\"Line one\nLine two, with a comma\r\nand \"\"quotes\"\"\",2026-12-01,09:00\n\"Next\",2026-12-02,10:00";

    $rows = BatchCsv::parse($csv)['rows'];

    expect($rows)->toHaveCount(2)
        ->and($rows[0]['text'])->toBe("Line one\nLine two, with a comma\nand \"quotes\"")
        ->and($rows[0]['date'])->toBe('2026-12-01')
        ->and($rows[1])->toBe(['text' => 'Next', 'date' => '2026-12-02', 'time' => '10:00']);
});

it('reads cells pasted from a spreadsheet (tabs) and semicolon files', function (string $csv) {
    expect(BatchCsv::parse($csv)['rows'])->toBe([
        ['text' => 'Hello, world', 'date' => '2026-12-01', 'time' => '09:00'],
    ]);
})->with([
    'tabs' => ["text\tdate\ttime\nHello, world\t2026-12-01\t09:00"],
    'semicolons' => ["text;date;time\nHello, world;2026-12-01;09:00"],
]);

it('reads rows by position when the first line is not a header', function () {
    $parsed = BatchCsv::parse("Hello there\t2026-12-01\t09:00\nSecond one\t2026-12-02\t10:00");

    expect($parsed['header'])->toBeFalse()
        ->and($parsed['rows'])->toBe([
            ['text' => 'Hello there', 'date' => '2026-12-01', 'time' => '09:00'],
            ['text' => 'Second one', 'date' => '2026-12-02', 'time' => '10:00'],
        ]);
});

it('ignores columns it does not know and says which', function () {
    $parsed = BatchCsv::parse("text,campaign,date,time,Internal note\nHi,Launch,2026-12-01,09:00,ask Sam");

    expect($parsed['ignored'])->toBe(['campaign', 'Internal note'])
        ->and($parsed['rows'])->toBe([['text' => 'Hi', 'date' => '2026-12-01', 'time' => '09:00']]);
});

it('skips empty lines and takes one cell that holds both the day and the time', function () {
    $parsed = BatchCsv::parse("text,scheduled at\n\nHi,2026-12-01 09:00\n,\n\nBye,2026-12-02T10:00\n\n");

    expect($parsed['rows'])->toBe([
        ['text' => 'Hi', 'scheduled_at' => '2026-12-01 09:00'],
        ['text' => 'Bye', 'scheduled_at' => '2026-12-02T10:00'],
    ]);
});

it('refuses a file it cannot be sure about, and says what to change', function (string $csv, string $message) {
    expect(fn () => BatchCsv::parse($csv))->toThrow(function (ValidationException $e) use ($message) {
        expect($e->errors()['csv'][0])->toContain($message);
    });
})->with([
    'two columns for the same field' => ["Text,Caption,date\na,b,2026-12-01", 'Two columns are both read as "text": "Text" and "Caption"'],
    'the same header twice' => ["text,date,date\na,2026-12-01,2026-12-02", 'Two columns are both read as "date"'],
    'a quote that never closes' => ["text,date\n\"Hello,2026-12-01\nNext,2026-12-02", 'starts on line 2 is never closed'],
    'nothing in it' => [" \n\n", 'There is nothing to import'],
    'no column to write from' => ["date,time\n2026-12-01,09:00", 'There is no "text" or "media" column'],
    'a combined and a separate time' => ["text,date,scheduled_at\na,2026-12-01,2026-12-01 09:00", 'not both'],
    'no header and too many cells' => ['a,b,c,d,e,f', 'The first line must name the columns'],
]);

it('refuses more rows than a batch can hold', function () {
    $csv = "text\n".implode("\n", array_map(fn (int $n) => "Row {$n}", range(1, BatchImport::MAX_ROWS + 1)));

    expect(fn () => BatchCsv::parse($csv))->toThrow(ValidationException::class, 'A batch can hold up to 5,000 rows');
});

it('offers a template that it can read back itself', function () {
    $parsed = BatchCsv::parse(BatchCsv::template());

    expect(array_values($parsed['columns']))->toBe(array_keys(BatchCsv::COLUMNS))
        ->and($parsed['rows'])->toHaveCount(2)
        ->and($parsed['rows'][1]['text'])->toContain("\n")
        ->and(BatchTime::time($parsed['rows'][1]['time']))->toBe('17:30');
});

/*
| Days and times: strict
*/
it('reads a day only when it is written year first and exists', function (string $value, ?string $expected) {
    expect(BatchTime::date($value))->toBe($expected);
})->with([
    ['2026-12-01', '2026-12-01'],
    ['2026/12/1', '2026-12-01'],
    ['2026.2.28', '2026-02-28'],
    [' 2026-12-01 ', '2026-12-01'],
    ['2026-02-30', null],
    ['2026-13-01', null],
    ['01/12/2026', null],
    ['12/01/2026', null],
    ['1 Dec 2026', null],
    ['tomorrow', null],
    ['', null],
]);

it('reads a time of day in 24 or 12 hour form and nothing else', function (string $value, ?string $expected) {
    expect(BatchTime::time($value))->toBe($expected);
})->with([
    ['09:00', '09:00'],
    ['9:05', '09:05'],
    ['23:59:30', '23:59'],
    ['9am', '09:00'],
    ['12 AM', '00:00'],
    ['12pm', '12:00'],
    ['5.30pm', '17:30'],
    ['5:30 p.m.', '17:30'],
    ['24:00', null],
    ['13pm', null],
    ['9', null],
    ['9:60', null],
    ['noon', null],
    ['', null],
]);

/*
| Naming channels in a cell
*/
it('finds channels by handle, name, ID or platform, and reports what it cannot place', function () {
    $ada = new Channel(['platform' => 'x', 'name' => 'Ada Lovelace', 'handle' => '@ada']);
    $ada->id = '11111111-1111-4111-8111-111111111111';
    $shop = new Channel(['platform' => 'facebook', 'name' => 'Corner Shop, Inc.', 'handle' => null]);
    $shop->id = '22222222-2222-4222-8222-222222222222';
    $other = new Channel(['platform' => 'facebook', 'name' => 'Second Page', 'handle' => 'ada']);
    $other->id = '33333333-3333-4333-8333-333333333333';

    $matcher = new ChannelMatcher(collect([$ada, $shop, $other]));

    expect($matcher->match(''))->toBe(['ids' => [], 'unmatched' => []])
        ->and($matcher->match('ADA LOVELACE | corner shop, inc.'))->toBe(['ids' => [$ada->id, $shop->id], 'unmatched' => []])
        ->and($matcher->match($ada->id))->toBe(['ids' => [$ada->id], 'unmatched' => []])
        // One channel on X, two on Facebook.
        ->and($matcher->match('x; facebook'))->toBe(['ids' => [$ada->id], 'unmatched' => ['facebook']])
        // "ada" is a handle on two platforms: it has to be said which.
        ->and($matcher->match('@ada'))->toBe(['ids' => [], 'unmatched' => ['@ada']])
        ->and($matcher->match('x:@ada, facebook:ada'))->toBe(['ids' => [$ada->id, $other->id], 'unmatched' => []])
        ->and($matcher->match('Ada Lovelace, nobody'))->toBe(['ids' => [], 'unmatched' => ['Ada Lovelace, nobody']]);
});
