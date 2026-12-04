<?php

namespace App\Connectors\WordPress;

use App\Connectors\Exceptions\NotImplementedYet;
use App\Connectors\Exceptions\PermanentError;
use App\Connectors\Inbox\InboxAction;
use App\Connectors\Inbox\InboxAuthor;
use App\Connectors\Inbox\InboxItem;
use App\Connectors\Inbox\InboxKind;
use App\Connectors\Inbox\InboxManifest;
use App\Connectors\Inbox\InboxPage;
use App\Connectors\Inbox\InboxSent;
use App\Connectors\Inbox\InboxTarget;
use App\Connectors\Runtime\ChannelContext;
use App\Connectors\Runtime\ConnectorException;
use App\Connectors\Runtime\PlatformHttp;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Response;

/**
 * Comments on the articles of a WordPress site (REST API, `/wp/v2/comments`).
 *
 * One call lists the newest comments of the whole site, approved ones and
 * the ones waiting for moderation. A comment that answers another joins
 * the conversation of the one it answers. Answering posts a reply as the
 * connected user; hide holds a comment for moderation and unhide approves
 * it; delete moves it to the site's trash. WordPress has no likes.
 *
 * Comments of every article are read, not only of the connected user's
 * own: on a blog the people who answer readers are the editors. A user
 * who may not moderate (an Author on someone else's article) only sees
 * approved comments, and WordPress refuses hide and delete for them.
 *
 * Polled: WordPress has no webhooks without a plugin.
 *
 * To check against a real site before this is relied on:
 *   - `status=all` and `context=edit` with an application password of an
 *     Editor and of an Author, and the error codes when they are refused
 *     (`rest_forbidden_param`, `rest_forbidden_context`),
 *   - `after` with a GMT time and `orderby=date_gmt`,
 *   - `_embed=up` for the article's title and link,
 *   - a reply's `status` when the site holds every comment for moderation
 *     (a logged-in editor's comment is normally approved at once),
 *   - sites where comments are closed, or that a security plugin hides the
 *     comments endpoints on.
 */
trait WordPressInbox
{
    public function inboxManifest(): InboxManifest
    {
        return new InboxManifest(
            kinds: [InboxKind::Comment->value => [InboxManifest::REPLY, InboxManifest::HIDE, InboxManifest::DELETE]],
            pollSeconds: 300,
            replyMax: [InboxKind::Comment->value => 10000],
        );
    }

    public function inboxPull(ChannelContext $ctx, InboxKind $kind, CarbonImmutable $since, array $cursor = []): InboxPage
    {
        if ($kind !== InboxKind::Comment) {
            return new InboxPage;
        }

        [$username, $password] = $this->secret($ctx);
        $url = $this->apiRoot($ctx).'/wp/v2/comments';

        $query = [
            'per_page' => 100,
            'orderby' => 'date_gmt',
            'order' => 'desc',
            'after' => $since->utc()->format('Y-m-d\TH:i:s'),
            '_embed' => 'up',
        ];

        // With the comments that wait for moderation, when the user may see them.
        $response = $this->get($url, $username, $password, [...$query, 'status' => 'all', 'context' => 'edit']);

        if (in_array($response->status(), [400, 403], true) && in_array($response->json('code'), ['rest_forbidden_param', 'rest_forbidden_context', 'rest_invalid_param'], true)) {
            $response = $this->get($url, $username, $password, $query);
        }

        if ($response->failed()) {
            throw $this->failure($response);
        }

        $ownId = (int) $ctx->meta('wp_user_id', 0);
        $items = [];

        foreach ((array) $response->json() as $comment) {
            $id = is_array($comment) ? (string) ($comment['id'] ?? '') : '';

            // Pingbacks and trackbacks are not people.
            if (! is_array($comment) || $id === '' || ! in_array($comment['type'] ?? 'comment', ['comment', ''], true)
                || in_array($comment['status'] ?? 'approved', ['spam', 'trash'], true)) {
                continue;
            }

            $authorId = (int) ($comment['author'] ?? 0);
            $parent = (int) ($comment['parent'] ?? 0);
            $postId = (string) ($comment['post'] ?? '');
            $article = is_array($comment['_embedded']['up'][0] ?? null) ? $comment['_embedded']['up'][0] : [];
            $link = is_string($comment['link'] ?? null) ? $comment['link'] : null;
            $authorUrl = is_string($comment['author_url'] ?? null) && preg_match('~^https?://~i', $comment['author_url']) === 1 ? $comment['author_url'] : null;
            $avatars = array_filter((array) ($comment['author_avatar_urls'] ?? []), 'is_string');

            $items[] = new InboxItem(
                kind: InboxKind::Comment,
                externalId: $id,
                sentAt: InboxItem::time(is_string($comment['date_gmt'] ?? null) ? $comment['date_gmt'].'Z' : null),
                body: self::inboxText((string) ($comment['content']['raw'] ?? $comment['content']['rendered'] ?? '')),
                author: new InboxAuthor(
                    id: $authorId > 0 ? "user:{$authorId}" : (is_string($comment['author_name'] ?? null) && $comment['author_name'] !== '' ? 'guest:'.mb_strtolower($comment['author_name']) : null),
                    name: is_string($comment['author_name'] ?? null) && $comment['author_name'] !== '' ? html_entity_decode($comment['author_name'], ENT_QUOTES | ENT_HTML5) : null,
                    avatarUrl: $avatars === [] ? null : (string) end($avatars),
                    profileUrl: $authorUrl,
                ),
                fromSelf: $ownId > 0 && $authorId === $ownId,
                // A reply joins the conversation of the comment it answers.
                threadExternalId: $parent > 0 ? null : $id,
                parentExternalId: $parent > 0 ? (string) $parent : null,
                postExternalId: $postId !== '' && $postId !== '0' ? $postId : null,
                postUrl: is_string($article['link'] ?? null) ? $article['link'] : ($link === null ? null : (string) strtok($link, '#')),
                postExcerpt: is_string($article['title']['rendered'] ?? null) ? self::inboxText($article['title']['rendered']) : null,
                url: $link,
                hidden: in_array($comment['status'] ?? 'approved', ['hold', 'unapproved', '0'], true),
            );
        }

        return new InboxPage($items);
    }

    public function inboxReply(ChannelContext $ctx, InboxTarget $to, string $text): InboxSent
    {
        $parent = $to->messageExternalId ?? $to->threadExternalId;

        if (! ctype_digit($parent) || $to->postExternalId === null || ! ctype_digit($to->postExternalId)) {
            throw new PermanentError('This comment can no longer be answered from here. Answer it on the site.', 'destination_not_found');
        }

        $response = $this->inboxWrite($ctx, 'post', '/wp/v2/comments', [
            'post' => (int) $to->postExternalId,
            'parent' => (int) $parent,
            'content' => $text,
        ]);

        if ($response->failed()) {
            throw $this->inboxFailure($response);
        }

        $id = (string) $response->json('id', '');

        return new InboxSent($id !== '' ? $id : null, is_string($response->json('link')) ? $response->json('link') : null);
    }

    public function inboxAct(ChannelContext $ctx, InboxTarget $item, InboxAction $action): array
    {
        $id = $item->messageExternalId;

        if ($id === null || ! ctype_digit($id) || in_array($action, [InboxAction::Like, InboxAction::Unlike], true)) {
            throw new NotImplementedYet(self::LABEL, "the inbox action [{$action->value}]");
        }

        $response = $action === InboxAction::Delete
            ? $this->inboxWrite($ctx, 'delete', "/wp/v2/comments/{$id}")
            : $this->inboxWrite($ctx, 'post', "/wp/v2/comments/{$id}", ['status' => $action === InboxAction::Hide ? 'hold' : 'approved']);

        // Already in the trash, or gone: deleted is deleted.
        if ($response->failed() && ! ($action === InboxAction::Delete && in_array($response->status(), [404, 410], true))) {
            throw $this->inboxFailure($response);
        }

        return [];
    }

    /**
     * An authenticated write. Like every call to a user's own host it never
     * follows redirects, so the credentials stay on that host.
     *
     * @param  array<string, mixed>  $body
     */
    private function inboxWrite(ChannelContext $ctx, string $method, string $path, array $body = []): Response
    {
        [$username, $password] = $this->secret($ctx);
        $root = $this->apiRoot($ctx);
        // The API root can be `…/?rest_route=`, where a path is appended as it is.
        $url = $root.$path;

        return PlatformHttp::send(self::LABEL, fn () => $method === 'delete'
            ? PlatformHttp::userHost($url)->withBasicAuth($username, $password)->delete($url)
            : PlatformHttp::userHost($url)->withBasicAuth($username, $password)->post($url, $body));
    }

    /**
     * What WordPress says when the user may not moderate, in words a
     * person can act on.
     */
    private function inboxFailure(Response $response): ConnectorException
    {
        $code = $response->json('code');

        if ($response->status() === 403 || in_array($code, ['rest_cannot_edit', 'rest_cannot_delete', 'rest_comment_login_required'], true)) {
            return new PermanentError('This WordPress user is not allowed to do that to this comment. An Editor or Administrator can.', 'permission_missing', $response->status());
        }

        if ($code === 'comment_duplicate') {
            return new PermanentError('WordPress already has this exact reply under the comment.', 'duplicate_content', $response->status());
        }

        if (in_array($code, ['rest_comment_closed', 'comment_flood'], true)) {
            return new PermanentError((string) $response->json('message', 'WordPress does not accept a comment here right now.'), 'platform_rejected', $response->status());
        }

        return $this->failure($response);
    }

    /**
     * A comment is HTML: keep its line breaks, drop the tags.
     */
    private static function inboxText(string $html): string
    {
        $text = preg_replace(['~<br\s*/?>~i', '~</p>\s*<p[^>]*>~i'], ["\n", "\n\n"], $html) ?? $html;

        return trim(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5));
    }
}
