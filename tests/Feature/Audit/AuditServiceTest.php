<?php

use App\Audit\Audit;
use App\Audit\AuditActor;
use App\Models\AuditLog;
use App\Models\User;

it('records who did what to what, from where', function () {
    $user = User::factory()->create();
    $team = $user->currentTeam;

    $this->actingAs($user);

    $entry = Audit::record('workspace.renamed', $team, ['from' => 'Old', 'to' => 'New'], team: $team, summary: 'New');

    expect($entry->exists)->toBeTrue()
        ->and($entry->actor_type)->toBe(AuditActor::User)
        ->and($entry->actor_id)->toBe($user->id)
        ->and($entry->team_id)->toBe($team->id)
        ->and($entry->action)->toBe('workspace.renamed')
        ->and($entry->subject_type)->toBe('workspace')
        ->and($entry->subject_id)->toBe((string) $team->id)
        ->and($entry->summary)->toBe('New')
        ->and($entry->changes)->toBe(['from' => 'Old', 'to' => 'New'])
        ->and($entry->ip)->toBe('127.0.0.1')
        ->and($entry->created_at)->not->toBeNull();
});

it('attributes an action to the system when nobody is signed in', function () {
    $entry = Audit::record('something.happened');

    expect($entry->actor_type)->toBe(AuditActor::System)
        ->and($entry->actor_id)->toBeNull()
        ->and($entry->subject_type)->toBeNull()
        ->and($entry->changes)->toBeNull();
});

it('marks admin actions as such and accepts a subject without a model', function () {
    $admin = superadmin();

    $entry = Audit::admin('admin.integration.saved', ['integration', 'auth.google'], ['fields_changed' => ['client_secret']], by: $admin);

    expect($entry->actor_type)->toBe(AuditActor::Admin)
        ->and($entry->actor_id)->toBe($admin->id)
        ->and($entry->subject_type)->toBe('integration')
        ->and($entry->subject_id)->toBe('auth.google')
        ->and($entry->changes)->toBe(['fields_changed' => ['client_secret']]);
});

it('never stores the value of a key that looks like a secret', function (string $key) {
    $entry = Audit::system('test.redaction', changes: [
        $key => 'hunter2-hunter2',
        'nested' => [$key => 'hunter2-hunter2', 'kept' => 'visible'],
    ]);

    $stored = (string) json_encode($entry->fresh()->changes);

    expect($stored)->not->toContain('hunter2')
        ->and($entry->changes[$key])->toBe(Audit::REDACTED)
        ->and($entry->changes['nested'][$key])->toBe(Audit::REDACTED)
        ->and($entry->changes['nested']['kept'])->toBe('visible');
})->with(['password', 'client_secret', 'access_token', 'api_key', 'apiKey', 'Authorization', 'private_key', 'webhook_secret']);

it('is append-only', function () {
    $entry = Audit::system('test.append_only');

    expect(fn () => $entry->update(['action' => 'changed']))->toThrow(LogicException::class)
        ->and(fn () => $entry->delete())->toThrow(LogicException::class)
        ->and(AuditLog::query()->whereKey($entry->id)->value('action'))->toBe('test.append_only');
});

it('reports only what differs between two snapshots', function () {
    expect(Audit::diff(['name' => 'Pro', 'tier' => 1, 'sort' => 2], ['name' => 'Pro', 'tier' => 2, 'sort' => 2]))
        ->toBe(['fields_changed' => ['tier'], 'before' => ['tier' => 1], 'after' => ['tier' => 2]])
        ->and(Audit::diff(['name' => 'Pro'], ['name' => 'Pro']))->toBe([]);
});
