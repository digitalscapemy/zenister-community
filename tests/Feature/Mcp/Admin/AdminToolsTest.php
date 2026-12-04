<?php

use App\Actions\Admin\SaveConnectorApp;
use App\Blog\BlogImages;
use App\Connectors\ConnectorCatalog;
use App\Connectors\ConnectorDefinition;
use App\Enums\UserStatus;
use App\Mcp\Admin\AdminMcpContext;
use App\Mcp\Admin\Tools\ArchiveCoupon;
use App\Mcp\Admin\Tools\CreateBlogPost;
use App\Mcp\Admin\Tools\CreateCoupon;
use App\Mcp\Admin\Tools\DeleteBlogPost;
use App\Mcp\Admin\Tools\GetBlogPost;
use App\Mcp\Admin\Tools\GetPlatformStats;
use App\Mcp\Admin\Tools\GetUser;
use App\Mcp\Admin\Tools\GetWorkspace;
use App\Mcp\Admin\Tools\ListBlogPosts;
use App\Mcp\Admin\Tools\ListConnectors;
use App\Mcp\Admin\Tools\ListUsers;
use App\Mcp\Admin\Tools\PublishBlogPost;
use App\Mcp\Admin\Tools\SuspendUser;
use App\Mcp\Admin\Tools\UnpublishBlogPost;
use App\Mcp\Admin\Tools\UnsuspendUser;
use App\Mcp\Admin\Tools\UpdateBlogPost;
use App\Mcp\Admin\Tools\UploadBlogImage;
use App\Models\BlogPost;
use App\Models\Coupon;
use App\Models\User;
use App\Settings\Field;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Mcp\Support\UsesAdminMcp;
use Tests\Feature\Media\UploadsMedia;

uses(UsesAdminMcp::class, UploadsMedia::class);

beforeEach(function () {
    Storage::fake(BlogImages::disk());
    $this->fakeDns();

    $this->admin = superadmin();
    $this->actingAsAdminMcp($this->admin);
});

/*
| Overview and users
*/
it('gives the platform overview', function () {
    User::factory()->count(2)->create();

    $this->adminTool(GetPlatformStats::class)
        ->assertOk()
        ->assertStructuredContentPath('users.total', 3)
        ->assertStructuredContentPath('users.superadmins', 1);
});

it('lists and finds users', function () {
    User::factory()->create(['name' => 'Ada Lovelace', 'email' => 'ada.lovelace@zenister.test']);
    $suspended = User::factory()->create(['email' => 'gone@example.org']);
    $suspended->forceFill(['status' => UserStatus::Suspended])->save();

    $this->adminTool(ListUsers::class, ['q' => 'lovelace@zenister'])
        ->assertOk()
        ->assertStructuredContentCount(1, 'data')
        ->assertStructuredContentPath('data.0.email', 'ada.lovelace@zenister.test');

    $this->adminTool(ListUsers::class, ['suspended' => true])
        ->assertStructuredContentCount(1, 'data')
        ->assertStructuredContentPath('data.0.email', 'gone@example.org');

    $this->adminTool(ListUsers::class, ['superadmin' => true])
        ->assertStructuredContentCount(1, 'data')
        ->assertStructuredContentPath('data.0.id', $this->admin->id);

    [$owner, $team] = $this->mcpWorkspace();

    $this->adminTool(GetUser::class, ['email' => $owner->email])
        ->assertOk()
        // Next to their personal workspace, if they have one.
        ->assertStructuredContentPath('workspaces', fn ($workspaces) => collect($workspaces)->firstWhere('id', $team->id)['role'] === 'owner');

    $this->adminTool(GetWorkspace::class, ['workspace_id' => $team->id])
        ->assertOk()
        ->assertStructuredContentPath('members', fn ($members) => collect($members)->contains('email', $owner->email));
});

it('suspends only with confirm, never yourself, and lifts it again', function () {
    $user = User::factory()->create();

    $this->adminTool(SuspendUser::class, ['user_id' => $user->id])
        ->assertHasErrors()
        ->assertStructuredContentPath('code', 'confirmation_required');

    expect($user->fresh()->isSuspended())->toBeFalse();

    $this->adminTool(SuspendUser::class, ['user_id' => $this->admin->id, 'confirm' => true])
        ->assertHasErrors()
        ->assertStructuredContentPath('code', 'refused');

    expect($this->admin->fresh()->isSuspended())->toBeFalse();

    $this->adminTool(SuspendUser::class, ['user_id' => $user->id, 'reason' => 'Spam', 'confirm' => true])->assertOk();

    expect($user->fresh()->isSuspended())->toBeTrue()
        ->and(auditEntry('admin.user.suspended')?->actor_id)->toBe($this->admin->id);

    $this->adminTool(UnsuspendUser::class, ['user_id' => $user->id])->assertOk();

    expect($user->fresh()->isSuspended())->toBeFalse()
        ->and(auditEntry('admin.user.unsuspended'))->not->toBeNull();
});

/*
| Coupons
*/
it('creates a coupon with the /admin rules, and archives it', function () {
    $this->adminTool(CreateCoupon::class, ['code' => 'launch-20', 'name' => 'Launch', 'percent_off' => 20, 'duration' => 'repeating', 'duration_months' => 3])
        ->assertOk()
        ->assertStructuredContentPath('code', 'LAUNCH-20')
        ->assertStructuredContentPath('duration_months', 3);

    expect(auditEntry('admin.coupon.created')?->summary)->toBe('LAUNCH-20');

    $this->adminTool(CreateCoupon::class, ['code' => 'LAUNCH-20', 'name' => 'Again', 'percent_off' => 10])
        ->assertHasErrors()
        ->assertStructuredContentPath('code', 'validation_failed');

    $this->adminTool(CreateCoupon::class, ['code' => 'BOTH', 'name' => 'Both', 'percent_off' => 10, 'amount_off_minor' => 500, 'currency' => 'USD'])
        ->assertHasErrors();

    $this->adminTool(ArchiveCoupon::class, ['coupon' => 'launch-20'])
        ->assertOk()
        ->assertStructuredContentPath('status', 'archived');

    expect(Coupon::findByCode('LAUNCH-20')?->status)->toBe('archived')
        ->and(auditEntry('admin.coupon.updated'))->not->toBeNull();
});

/*
| Connectors
*/
it('lists connectors without ever giving away a credential', function () {
    /** @var ConnectorDefinition|null $definition */
    $definition = collect(app(ConnectorCatalog::class)->all())
        ->first(fn (ConnectorDefinition $definition) => collect($definition->credentialFields)->contains(fn (Field $field) => $field->isSecret()));

    expect($definition)->not->toBeNull();

    $credentials = [];

    foreach ($definition->credentialFields as $field) {
        $credentials[$field->name] = 'super-secret-value-'.$field->name;
    }

    app(SaveConnectorApp::class)->handle($definition->platform, $credentials, [], $this->admin);

    $row = null;

    $this->adminTool(ListConnectors::class)
        ->assertOk()
        ->assertDontSee('super-secret-value')
        ->assertStructuredContentPath('data', function ($rows) use (&$row, $definition) {
            $row = collect($rows)->firstWhere('platform', $definition->platform);

            return is_array($row);
        });

    expect(json_encode($row))->not->toContain('super-secret-value');

    expect($row)->not->toBeNull()
        ->and(collect($row['credentials'])->every(fn (array $field) => $field['set'] === true && ! array_key_exists('value', $field)))->toBeTrue();
});

/*
| Blog
*/
it('saves a blog post as a draft by default, then publishes and unpublishes it', function () {
    $this->adminTool(CreateBlogPost::class, [
        'title' => 'Scheduling posts with AI',
        'body' => "Intro.\n\n## How\n\nSteps.",
        'tags' => ['AI', 'Scheduling'],
        'seo_description' => 'How to schedule posts with an AI agent.',
    ])
        ->assertOk()
        ->assertStructuredContentPath('status', 'draft')
        ->assertStructuredContentPath('slug', 'scheduling-posts-with-ai')
        ->assertStructuredContentPath('tags', ['ai', 'scheduling']);

    $post = BlogPost::query()->sole();

    expect($post->author_id)->toBe($this->admin->id)
        ->and($post->published_at)->toBeNull()
        ->and(auditEntry('admin.blog.created'))->not->toBeNull();

    // The same title again gets its own address.
    $this->adminTool(CreateBlogPost::class, ['title' => 'Scheduling posts with AI', 'body' => 'Second.'])
        ->assertStructuredContentPath('slug', 'scheduling-posts-with-ai-2');

    $this->adminTool(PublishBlogPost::class, ['post_id' => $post->id])
        ->assertOk()
        ->assertStructuredContentPath('status', 'published');

    expect($post->fresh()->isLive())->toBeTrue()
        ->and(auditEntry('admin.blog.published'))->not->toBeNull();

    $this->adminTool(PublishBlogPost::class, ['post_id' => $post->slug, 'publish_at' => now()->addDay()->toIso8601String()])
        ->assertStructuredContentPath('status', 'scheduled');

    $this->adminTool(UnpublishBlogPost::class, ['post_id' => $post->id])
        ->assertOk()
        ->assertStructuredContentPath('status', 'draft');

    $this->adminTool(ListBlogPosts::class, ['status' => 'draft'])->assertStructuredContentCount(2, 'data');

    $this->adminTool(GetBlogPost::class, ['post_id' => $post->slug])
        ->assertOk()
        ->assertStructuredContentPath('body', "Intro.\n\n## How\n\nSteps.");
});

it('publishes straight away only when asked', function () {
    $this->adminTool(CreateBlogPost::class, ['title' => 'Live now', 'body' => 'Hello.', 'publish' => true])
        ->assertOk()
        ->assertStructuredContentPath('status', 'published');

    $this->adminTool(CreateBlogPost::class, ['title' => 'Later', 'body' => 'Hello.', 'publish_at' => now()->addDay()->toIso8601String()])
        ->assertHasErrors()
        ->assertStructuredContentPath('code', 'validation_failed');
});

it('uploads a blog image from an address and replaces the cover', function () {
    Http::fake(['https://cdn.example.org/*' => Http::response($this->jpeg(), 200, ['Content-Type' => 'image/jpeg'])]);

    $url = null;

    $this->adminTool(UploadBlogImage::class, ['url' => 'https://cdn.example.org/hero.jpg', 'alt' => 'A hero'])
        ->assertOk()
        ->assertStructuredContentPath('url', function ($value) use (&$url) {
            $url = $value;

            return is_string($value);
        })
        ->assertStructuredContentPath('markdown', fn ($markdown) => $markdown === "![A hero]({$url})");

    expect($url)->toStartWith(url('/blog/images/'))
        ->and(Storage::disk(BlogImages::disk())->allFiles(BlogImages::DIRECTORY))->toHaveCount(1);

    $this->adminTool(UploadBlogImage::class, ['url' => 'http://cdn.example.org/hero.jpg'])
        ->assertHasErrors()
        ->assertStructuredContentPath('code', 'refused');

    $this->adminTool(CreateBlogPost::class, ['title' => 'With cover', 'body' => 'x', 'cover_image_base64' => base64_encode($this->png())])->assertOk();

    $post = BlogPost::query()->sole();
    $first = $post->cover_image;

    expect(Storage::disk(BlogImages::disk())->exists($first))->toBeTrue();

    $this->adminTool(UpdateBlogPost::class, ['post_id' => $post->id, 'cover_image_url' => 'https://cdn.example.org/new.jpg', 'title' => 'With a new cover'])
        ->assertOk()
        ->assertStructuredContentPath('title', 'With a new cover');

    expect($post->fresh()->cover_image)->not->toBe($first)
        ->and(Storage::disk(BlogImages::disk())->exists($first))->toBeFalse()
        ->and(auditEntry('admin.blog.updated'))->not->toBeNull();
});

it('deletes a blog post only with confirm', function () {
    $post = BlogPost::factory()->create();

    $this->adminTool(DeleteBlogPost::class, ['post_id' => $post->id])
        ->assertHasErrors()
        ->assertStructuredContentPath('code', 'confirmation_required');

    expect(BlogPost::query()->whereKey($post->id)->exists())->toBeTrue();

    $this->adminTool(DeleteBlogPost::class, ['post_id' => $post->id, 'confirm' => true])->assertOk();

    expect(BlogPost::query()->whereKey($post->id)->exists())->toBeFalse()
        ->and(auditEntry('admin.blog.deleted'))->not->toBeNull();
});

it('refuses every tool without an admin context', function () {
    app()->forgetInstance(AdminMcpContext::class);

    $this->adminTool(ListUsers::class)
        ->assertHasErrors()
        ->assertStructuredContentPath('code', 'unauthenticated');
});
