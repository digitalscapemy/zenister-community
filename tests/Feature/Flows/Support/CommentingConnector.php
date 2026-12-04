<?php

namespace Tests\Feature\Flows\Support;

use App\Connectors\ConnectorCatalog;
use App\Connectors\Manifest\Manifest;
use App\Connectors\Manifest\PostType;
use App\Connectors\Runtime\ChannelContext;
use App\Flows\Contracts\CommentsOnPosts;
use Tests\Feature\Posts\Support\FakeConnector;
use Throwable;

/**
 * The scripted platform of the engine tests, which can also comment on a
 * post and delete one, and writes down every time it was asked to.
 */
class CommentingConnector extends FakeConnector implements CommentsOnPosts
{
    /** @var list<array{post: string, text: string}> */
    public array $comments = [];

    /** @var list<string> */
    public array $deleted = [];

    public ?Throwable $commentError = null;

    public ?Throwable $deleteError = null;

    public bool $canDelete = true;

    public function manifest(): Manifest
    {
        return new Manifest(
            definition: app(ConnectorCatalog::class)->get('x'),
            postTypes: [new PostType('feed', 'Post', textMax: $this->textMax, textRequired: true, mediaMax: $this->mediaMax)],
            features: ['thread' => $this->threads, 'deletePost' => $this->canDelete],
        );
    }

    public function commentOnPost(string $externalId, string $text, ChannelContext $ctx): string
    {
        if ($this->commentError !== null) {
            throw $this->commentError;
        }

        $this->comments[] = ['post' => $externalId, 'text' => $text];

        return 'comment-'.count($this->comments);
    }

    public function delete(string $externalId, ChannelContext $ctx): void
    {
        if ($this->deleteError !== null) {
            throw $this->deleteError;
        }

        $this->deleted[] = $externalId;
    }
}
