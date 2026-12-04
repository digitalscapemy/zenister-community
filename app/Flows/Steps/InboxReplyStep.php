<?php

namespace App\Flows\Steps;

use App\Flows\ActionType;
use App\Flows\Contracts\InboxGateway;
use App\Flows\TriggerContext;
use Carbon\CarbonImmutable;

/**
 * "Reply to the comment" and "Send a direct message": both hand the text
 * to the Inbox (App\Flows\Contracts\InboxGateway), which talks to the
 * platform and files the answer in the thread as sent by this flow.
 *
 * One class for both: what differs is the gateway method.
 */
class InboxReplyStep implements Step
{
    public function __construct(private InboxGateway $inbox, private ActionType $type) {}

    public function notBefore(array $config, TriggerContext $context): ?CarbonImmutable
    {
        return null;
    }

    public function run(StepInput $input): array
    {
        if (! $this->inbox->available()) {
            throw new StepFailed('needs_inbox', 'This action needs the Inbox, which is not available yet.');
        }

        $thread = $input->context->ref('thread_id');
        $message = $input->context->ref('message_id');

        if ($thread === null || $message === null) {
            throw new StepFailed('message_gone', 'The message that set this flow off is gone.');
        }

        $text = $input->render('text');

        if ($text === '') {
            throw new StepFailed('empty_text', 'The reply was empty: every variable in it was empty.');
        }

        if ($this->type === ActionType::ReplyComment && $input->context->fact('kind') !== 'comment') {
            throw new StepFailed('not_a_comment', 'Only a comment can be replied to. Use "Send a direct message" for messages.');
        }

        $id = $this->type === ActionType::ReplyComment
            ? $this->inbox->replyToComment($input->team->id, $thread, $message, $text, $input->flow->id)
            : $this->inbox->sendDirectMessage($input->team->id, $thread, $message, $text, $input->flow->id);

        return ['message_id' => $id, 'thread_id' => $thread];
    }
}
