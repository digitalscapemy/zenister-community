<?php

use App\Connectors\ConnectorCatalog;
use App\Connectors\ConnectorDefinition;
use App\Connectors\Runtime\ConnectorRegistry;
use Illuminate\Support\Facades\Route;

/*
| The catalog (what /admin asks for and what a sign-in requests) held
| against the connectors' own code. It cannot know whether a platform still
| names a scope this way; it does catch a field nobody reads, a webhook
| address nothing answers and a scope list that contradicts itself.
*/

/**
 * The source of everything that may read a platform's app credentials: the
 * connector's own folder, the shared OAuth classes, and the webhook and
 * console classes.
 */
function connectorSource(string $platform): string
{
    $folders = [
        dirname((string) (new ReflectionClass(app(ConnectorRegistry::class)->get($platform)))->getFileName()),
        app_path('Connectors/OAuth'),
        app_path('Http/Controllers/Webhooks'),
        app_path('Console/Commands'),
    ];

    $source = '';

    foreach ($folders as $folder) {
        foreach (glob($folder.'/*.php') ?: [] as $file) {
            $source .= file_get_contents($file);
        }
    }

    return $source;
}

dataset('platforms', fn () => (new ConnectorCatalog)->platforms());

it('lists only credential fields that the connector reads, under the same name', function (string $platform) {
    $definition = app(ConnectorCatalog::class)->get($platform);
    $source = connectorSource($platform);

    expect($source)->not->toBe('');

    foreach ($definition->credentialFields as $field) {
        expect(str_contains($source, "'{$field->name}'"))->toBeTrue("Nothing reads the [{$field->name}] field of [{$platform}].");
    }
})->with('platforms');

it('reads no app credential the catalog does not ask the admin for', function (string $platform) {
    $definition = app(ConnectorCatalog::class)->get($platform);
    $connector = app(ConnectorRegistry::class)->get($platform);
    $source = (string) file_get_contents((string) (new ReflectionClass($connector))->getFileName());

    preg_match_all('/->app->(?:get|require)\(\'([a-z_]+)\'/', $source, $read);
    preg_match_all('/\$(?:app|defaults)->(?:get|require)\(\'([a-z_]+)\'/', $source, $more);

    // Not typed by an admin: a server's app is registered by Zenister itself.
    $own = ['instance_host', ...($definition->auth === ConnectorDefinition::AUTH_INSTANCE_OAUTH ? ['client_id', 'client_secret'] : [])];
    $known = [...array_map(fn ($field) => $field->name, $definition->credentialFields), ...$own];

    expect(array_values(array_diff(array_unique([...$read[1], ...$more[1]]), $known)))->toBe([]);
})->with('platforms');

it('names the client ID and secret fields the OAuth flow asks for', function (string $platform) {
    $definition = app(ConnectorCatalog::class)->get($platform);
    $connector = app(ConnectorRegistry::class)->get($platform);

    if (! in_array($definition->auth, [ConnectorDefinition::AUTH_OAUTH2, ConnectorDefinition::AUTH_OAUTH2_PKCE], true)) {
        expect($connector)->toBeObject();

        return;
    }

    $property = fn (string $name) => (new ReflectionProperty($connector, $name))->getValue($connector);

    expect($definition->field($property('clientIdField')))->not->toBeNull()
        ->and($definition->field($property('clientIdField'))->required)->toBeTrue()
        ->and($definition->field($property('clientSecretField')))->not->toBeNull()
        ->and($definition->field($property('clientSecretField'))->required)->toBeTrue()
        // PKCE in the catalog and in the flow say the same thing.
        ->and($property('pkce'))->toBe($definition->auth === ConnectorDefinition::AUTH_OAUTH2_PKCE);
})->with('platforms');

it('keeps the scope lists consistent', function (string $platform) {
    $definition = app(ConnectorCatalog::class)->get($platform);
    $publish = $definition->scopes['publish'] ?? [];

    // An optional scope is one that publishing asks for but can live without.
    expect(array_values(array_diff($definition->optionalScopes, $publish)))->toBe([])
        // Scopes only belong to capabilities the platform has.
        ->and(array_values(array_diff(array_keys($definition->scopes), $definition->capabilities)))->toBe([])
        // Only a sign-in with a redirect has scopes to ask for.
        ->and($definition->scopes === [] || $definition->hasRedirectUrl)->toBeTrue();

    foreach ($definition->scopes as $list) {
        expect($list)->toBe(array_values(array_unique($list)));
    }
})->with('platforms');

it('shows a callback or webhook address only where something answers it', function (string $platform) {
    $definition = app(ConnectorCatalog::class)->get($platform);
    $redirects = ! in_array($definition->auth, [ConnectorDefinition::AUTH_CREDENTIALS, ConnectorDefinition::AUTH_BOT_CODE], true);

    expect($definition->hasRedirectUrl)->toBe($redirects)
        ->and($definition->hasWebhook)->toBe(Route::has("webhooks.{$platform}"));
})->with('platforms');

it('asks for what the connectors call and requires only what publishing needs', function () {
    $registry = app(ConnectorRegistry::class);
    $catalog = app(ConnectorCatalog::class);

    // Threads deletes posts, which is a permission of its own; an account without it still publishes.
    expect($catalog->get('threads')->scopes['publish'])->toContain('threads_delete')
        ->and($registry->requiredScopes('threads'))->toBe(['threads_basic', 'threads_content_publish'])
        // TikTok: the draft ("inbox") flow is not built, so its scope is not needed to connect.
        ->and($catalog->get('tiktok')->scopes['publish'])->toContain('video.upload')
        ->and($registry->requiredScopes('tiktok'))->toBe(['user.info.basic', 'video.publish'])
        // WordPress: nothing to fill in or paste until the code that reads it exists.
        ->and($catalog->get('wordpress')->credentialFields)->toBe([])
        // The Meta webhooks came back with the inbox: optional, since the inbox is polled without them.
        ->and($catalog->get('facebook')->field('webhook_verify_token')?->required)->toBeFalse()
        ->and($catalog->get('instagram')->field('webhook_verify_token')?->required)->toBeFalse();
});
