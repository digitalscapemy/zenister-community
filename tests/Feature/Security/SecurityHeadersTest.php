<?php

use App\Models\User;
use Illuminate\Support\Facades\Route;

/*
| The headers every response carries (App\Http\Middleware\SecurityHeaders).
*/

function cspOf($response): string
{
    return (string) $response->headers->get('Content-Security-Policy');
}

it('sends nosniff, a referrer policy and no-framing with every kind of response', function (string $path) {
    $response = $this->get($path);

    expect($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($response->headers->get('Referrer-Policy'))->toBe('strict-origin-when-cross-origin')
        ->and($response->headers->get('X-Frame-Options'))->toBe('DENY')
        ->and($response->headers->get('Permissions-Policy'))->toContain('camera=()');
})->with([
    'a public page' => ['/'],
    'the login page' => ['/login'],
    'the API' => ['/api/v1/workspace'],
    'a missing page' => ['/no-such-page-anywhere/x/y'],
    'the health check' => ['/up'],
]);

it('gives the app pages a policy that only runs scripts from this site carrying the nonce', function () {
    $response = $this->get('/login')->assertOk();
    $csp = cspOf($response);

    expect($csp)->toContain("default-src 'self'")
        ->and($csp)->toContain("object-src 'none'")
        ->and($csp)->toContain("base-uri 'self'")
        ->and($csp)->toContain("frame-ancestors 'none'")
        ->and($csp)->toMatch("/script-src 'self' 'nonce-[A-Za-z0-9]{40}' https:\/\/challenges\.cloudflare\.com(;|$)/");

    // No inline script and no eval anywhere in the script policy.
    preg_match('/script-src ([^;]+)/', $csp, $scripts);

    expect($scripts[1])->not->toContain('unsafe-inline')
        ->and($scripts[1])->not->toContain('unsafe-eval');
});

it('uses a new nonce for every response', function () {
    preg_match("/'nonce-([^']+)'/", cspOf($this->get('/login')), $first);
    preg_match("/'nonce-([^']+)'/", cspOf($this->get('/login')), $second);

    expect($first[1])->not->toBe($second[1]);
});

it('does not put a page policy on JSON', function () {
    expect($this->getJson('/api/v1/workspace')->headers->has('Content-Security-Policy'))->toBeFalse();
});

it('keeps the admin panel out of the strict policy but still unframeable', function () {
    $response = $this->actingAs(superadmin())->get('/admin')->assertOk();

    expect(cspOf($response))->toBe("frame-ancestors 'none'; base-uri 'self'; object-src 'none'")
        ->and($response->headers->get('X-Frame-Options'))->toBe('DENY');
});

it('can send the policy as report-only', function () {
    config(['security.csp.report_only' => true]);

    $response = $this->get('/login');

    expect($response->headers->has('Content-Security-Policy'))->toBeFalse()
        ->and($response->headers->get('Content-Security-Policy-Report-Only'))->toContain("default-src 'self'");
});

it('adds the sources configured for a directive', function () {
    config(['security.csp.extra.connect-src' => 'https://errors.example.com  https://stats.example.com']);

    expect(cspOf($this->get('/login')))->toContain("connect-src 'self' https: https://errors.example.com https://stats.example.com");
});

it('sends HSTS over https outside the local environment only', function () {
    app()->detectEnvironment(fn () => 'production');

    expect($this->get('https://localhost/login')->headers->get('Strict-Transport-Security'))->toBe('max-age=31536000')
        ->and($this->get('http://localhost/login')->headers->has('Strict-Transport-Security'))->toBeFalse();

    config(['security.hsts.include_subdomains' => true]);

    expect($this->get('https://localhost/login')->headers->get('Strict-Transport-Security'))->toBe('max-age=31536000; includeSubDomains');

    app()->detectEnvironment(fn () => 'local');

    expect($this->get('https://localhost/login')->headers->has('Strict-Transport-Security'))->toBeFalse();
});

it('leaves a stricter policy a controller set itself', function () {
    Route::get('_strict', fn () => response('x')->header('Content-Security-Policy', "default-src 'none'; sandbox")->header('Referrer-Policy', 'no-referrer'));

    $response = $this->get('_strict');

    expect(cspOf($response))->toBe("default-src 'none'; sandbox")
        ->and($response->headers->get('Referrer-Policy'))->toBe('no-referrer');
});

it('has no inline event handlers left on the standalone pages', function () {
    foreach (['billing/invoice.blade.php', 'errors/zen.blade.php'] as $view) {
        $source = file_get_contents(resource_path("views/{$view}"));

        expect($source)->not->toMatch('/\son[a-z]+="/')
            ->and(preg_match_all('/<script(?![^>]*(nonce=|application\/ld\+json))[^>]*>/', $source))->toBe(0);
    }
});

it('sets the session cookie HttpOnly and SameSite=Lax', function () {
    $user = User::factory()->create();

    $cookie = collect($this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])->headers->getCookies())
        ->first(fn ($cookie) => $cookie->getName() === config('session.cookie'));

    expect($cookie)->not->toBeNull()
        ->and($cookie->isHttpOnly())->toBeTrue()
        ->and($cookie->getSameSite())->toBe('lax');
});
