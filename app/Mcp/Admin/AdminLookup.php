<?php

namespace App\Mcp\Admin;

use App\Mcp\Support\ToolError;
use App\Models\BlogPost;
use App\Models\Plan;
use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Finding what an admin tool was asked about, with one `not_found` sentence
 * an agent can act on.
 */
final class AdminLookup
{
    /**
     * @throws ToolError not_found
     */
    public static function user(mixed $id = null, mixed $email = null): User
    {
        $user = match (true) {
            is_numeric($id) => User::query()->find((int) $id),
            is_string($email) && $email !== '' => User::query()->where('email', strtolower(trim($email)))->first(),
            default => null,
        };

        return $user ?? throw new ToolError('not_found', 'No user with that user_id or email. list_users finds one.', 404);
    }

    /**
     * @throws ToolError not_found
     */
    public static function team(mixed $id): Team
    {
        $team = is_numeric($id) ? Team::query()->find((int) $id) : null;

        return $team ?? throw new ToolError('not_found', 'No workspace with that workspace_id. list_workspaces finds one.', 404);
    }

    /**
     * A plan by its id or its key ("creator").
     *
     * @throws ToolError not_found
     */
    public static function plan(mixed $idOrKey): Plan
    {
        $plan = match (true) {
            is_string($idOrKey) && Str::isUuid($idOrKey) => Plan::query()->find(strtolower($idOrKey)),
            is_string($idOrKey) && $idOrKey !== '' => Plan::query()->where('key', $idOrKey)->first(),
            default => null,
        };

        return $plan ?? throw new ToolError('not_found', 'No plan with that id or key. list_plans lists them.', 404);
    }

    /**
     * A blog post by its id or its slug.
     *
     * @throws ToolError not_found
     */
    public static function blogPost(mixed $idOrSlug): BlogPost
    {
        $post = is_int($idOrSlug) || (is_string($idOrSlug) && ctype_digit($idOrSlug))
            ? BlogPost::query()->find((int) $idOrSlug)
            : null;

        // A slug can be all digits too ("2026").
        if ($post === null && (is_string($idOrSlug) || is_int($idOrSlug)) && (string) $idOrSlug !== '') {
            $post = BlogPost::query()->where('slug', (string) $idOrSlug)->first();
        }

        return $post ?? throw new ToolError('not_found', 'No blog post with that post_id or slug. list_blog_posts finds one.', 404);
    }
}
