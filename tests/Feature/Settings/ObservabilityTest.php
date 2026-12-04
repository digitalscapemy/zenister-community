<?php

use App\Models\User;
use App\Settings\SystemSettings;
use App\Support\SentryScrubber;
use Illuminate\Database\QueryException;
use Sentry\Breadcrumb;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\ExceptionDataBag;
use Sentry\SentrySdk;
use Sentry\State\HubInterface;
use Sentry\Tracing\Span;

/*
| Sentry (errors) and PostHog (product analytics), both switched on in
| /admin, Integrations.
*/

function savedSettings(): SystemSettings
{
    $settings = app(SystemSettings::class);
    $settings->refreshIfStale();

    return $settings;
}

it('sends errors to Sentry only while it is switched on in /admin', function () {
    $settings = savedSettings();

    $settings->put(['observability.sentry.dsn' => 'https://public@o1.ingest.sentry.io/2', 'observability.sentry.environment' => 'production']);
    $settings->apply();

    // A DSN alone is not enough.
    expect(config('sentry.dsn'))->toBeNull();

    $settings->set('observability.sentry.enabled', true);
    $settings->apply();

    expect(config('sentry.dsn'))->toBe('https://public@o1.ingest.sentry.io/2')
        ->and(config('sentry.environment'))->toBe('production')
        // The client in use is built again with the new DSN (a worker that runs for hours).
        ->and((string) SentrySdk::getCurrentHub()->getClient()?->getOptions()->getDsn())->toBe('https://public@o1.ingest.sentry.io/2')
        ->and(SentrySdk::getCurrentHub())->toBe(app(HubInterface::class));

    $settings->set('observability.sentry.enabled', false);
    $settings->apply();

    expect(config('sentry.dsn'))->toBeNull()
        ->and(SentrySdk::getCurrentHub()->getClient()?->getOptions()->getDsn())->toBeNull();
});

it('never lets request bodies, cookies or anything like a secret leave for Sentry', function () {
    expect(config('sentry.max_request_body_size'))->toBe('never')
        ->and(config('sentry.send_default_pii'))->toBeFalse();

    $event = Event::createEvent();
    $event->setExceptions([new ExceptionDataBag(new RuntimeException('Graph said no for https://graph.facebook.com/v21.0/me?fields=id&access_token=EAAB123secret'))]);
    $event->setRequest([
        'url' => 'https://zenister.ai/connect/x/callback?code=abc123&state=xyz',
        'query_string' => 'code=abc123&state=xyz',
        'data' => ['password' => 'hunter2', 'text' => 'A private post'],
        'cookies' => ['zenister_session' => 'cookie'],
    ]);
    $event->setBreadcrumb([
        new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_HTTP, 'http', null, ['url' => 'https://api.example.com/x?api_key=k-123', 'authorization' => 'Bearer abcdefghijkl']),
        new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_DEFAULT, 'log', 'refresh failed {"client_secret":"s3cr3t","error":"invalid_grant"} with Bearer abcdefghijklmnop'),
    ]);

    $clean = SentryScrubber::event($event);

    $breadcrumbs = $clean->getBreadcrumbs();
    $everything = json_encode([
        $clean->getExceptions()[0]->getValue(),
        $clean->getRequest(),
        array_map(fn (Breadcrumb $b) => [$b->getMessage(), $b->getMetadata()], $breadcrumbs),
    ]);

    expect($everything)->not->toContain('EAAB123secret')
        ->not->toContain('abc123')
        ->not->toContain('hunter2')
        ->not->toContain('A private post')
        ->not->toContain('k-123')
        ->not->toContain('abcdefghijkl')
        ->not->toContain('s3cr3t')
        ->toContain('fields=id')
        ->toContain('state=xyz')
        ->toContain('invalid_grant')
        ->and($clean->getRequest())->not->toHaveKeys(['data', 'cookies']);
});

it('keeps the statement of a database error but never the row it was about', function () {
    $error = new QueryException('pgsql', 'insert into "users" ("email") values (?)', ['ada@example.com'], new PDOException('SQLSTATE[23505]: Unique violation: DETAIL: Key (email)=(ada@example.com) already exists.'));

    $event = Event::createEvent();
    $event->setExceptions([new ExceptionDataBag($error)]);
    $hint = EventHint::fromArray(['exception' => $error]);

    $value = SentryScrubber::event($event, $hint)->getExceptions()[0]->getValue();

    expect($value)->toContain('insert into "users" ("email") values (?)')
        ->not->toContain('ada@example.com');
});

it('cleans every level of extra data, contexts and breadcrumbs, keys included', function () {
    $event = Event::createEvent();
    $event->setExtra(['job' => ['payload' => ['token' => 'tok-123', 'note' => 'sent to ada@example.com']]]);
    $event->setContext('channel', ['credentials' => ['refresh_token' => 'rt-456'], 'name' => 'Ada']);
    $event->setBreadcrumb([
        new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_DEFAULT, 'log', 'Mail failed', ['context' => ['to' => 'ada@example.com', 'bob@example.com' => 'cc'], 'bindings' => ['secret-value']]),
    ]);

    $clean = SentryScrubber::event($event);
    $everything = json_encode([$clean->getExtra(), $clean->getContexts(), $clean->getBreadcrumbs()[0]->getMetadata()]);

    expect($everything)->not->toContain('tok-123')
        ->not->toContain('rt-456')
        ->not->toContain('example.com')
        ->not->toContain('secret-value')
        ->toContain('Ada');
});

it('cleans the spans of a transaction too', function () {
    $span = new Span;
    $span->setDescription('GET https://graph.facebook.com/v21.0/me?access_token=EAAB-span');
    $span->setData(['http.query' => 'access_token=EAAB-query&fields=id', 'db.statement' => 'select 1', 'ada@example.com' => 'x']);

    $event = Event::createTransaction();
    $event->setSpans([$span]);

    $clean = SentryScrubber::event($event)->getSpans()[0];
    $everything = json_encode([$clean->getDescription(), $clean->getData()]);

    expect($everything)->not->toContain('EAAB-span')
        ->not->toContain('EAAB-query')
        ->not->toContain('ada@example.com')
        ->toContain('fields=id')
        ->toContain('select 1');
});

it('gives the pages the PostHog project key only while analytics is switched on', function () {
    $user = User::factory()->create();
    $settings = savedSettings();

    $settings->put(['analytics.posthog.project_key' => 'phc_test123', 'analytics.posthog.host' => 'https://eu.i.posthog.com/']);
    $settings->apply();

    $this->actingAs($user)->get('/settings/profile')->assertInertia(fn ($page) => $page->where('analytics', null));

    $settings->set('analytics.posthog.enabled', true);
    $settings->apply();

    $this->actingAs($user)->get('/settings/profile')->assertInertia(fn ($page) => $page
        ->where('analytics.posthog.key', 'phc_test123')
        ->where('analytics.posthog.host', 'https://eu.i.posthog.com'));
});
