<?php

namespace Tests\Feature\Mail;

use App\Enums\EmailSuppressionReason;
use App\Models\EmailSuppression;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Message;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

class EmailSuppressionTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return Collection<int, Email>
     */
    private function sentMessages(): Collection
    {
        /** @phpstan-ignore-next-line method.notFound */
        return Mail::mailer('array')->getSymfonyTransport()->messages()
            ->map(fn ($sent) => $sent->getOriginalMessage());
    }

    public function test_addresses_are_stored_lowercased_and_only_once(): void
    {
        EmailSuppression::suppress(' Ali@Example.COM ', EmailSuppressionReason::HardBounce);
        EmailSuppression::suppress('ali@example.com', EmailSuppressionReason::Complaint);

        $this->assertSame(1, EmailSuppression::query()->count());
        $this->assertSame('ali@example.com', EmailSuppression::query()->sole()->email);
        $this->assertSame(EmailSuppressionReason::HardBounce, EmailSuppression::query()->sole()->reason);
    }

    public function test_mail_to_a_suppressed_address_is_not_sent_and_the_skip_is_logged(): void
    {
        Log::spy();
        EmailSuppression::suppress('bounced@example.com', EmailSuppressionReason::HardBounce);

        Mail::raw('Hello', fn (Message $message) => $message->to('Bounced@Example.com')->subject('Hi'));

        $this->assertCount(0, $this->sentMessages());

        Log::shouldHaveReceived('info')->once()->withArgs(function (string $message, array $context): bool {
            return $message === 'Mail skipped for suppressed recipients.'
                && $context['recipients'] === ['bounced@example.com' => 'hard_bounce']
                && $context['cancelled'] === true;
        });
    }

    public function test_mail_to_other_addresses_is_still_sent(): void
    {
        EmailSuppression::suppress('bounced@example.com', EmailSuppressionReason::HardBounce);

        Mail::raw('Hello', fn (Message $message) => $message->to('fine@example.com')->subject('Hi'));

        $this->assertCount(1, $this->sentMessages());
    }

    public function test_only_the_suppressed_recipients_are_removed_from_a_message(): void
    {
        EmailSuppression::suppress('bounced@example.com', EmailSuppressionReason::HardBounce);
        EmailSuppression::suppress('spam@example.com', EmailSuppressionReason::Complaint);

        Mail::raw('Hello', fn (Message $message) => $message
            ->to(['fine@example.com', 'bounced@example.com'])
            ->cc('spam@example.com')
            ->subject('Hi'));

        $messages = $this->sentMessages();

        $this->assertCount(1, $messages);
        $this->assertSame(['fine@example.com'], array_map(fn (Address $a) => $a->getAddress(), $messages[0]->getTo()));
        $this->assertSame([], $messages[0]->getCc());
    }

    public function test_an_expired_suppression_does_not_block_mail(): void
    {
        EmailSuppression::suppress('old@example.com', EmailSuppressionReason::Manual, EmailSuppression::SOURCE_ADMIN)
            ->update(['expires_at' => now()->subDay()]);

        Mail::raw('Hello', fn (Message $message) => $message->to('old@example.com')->subject('Hi'));

        $this->assertCount(1, $this->sentMessages());
    }

    public function test_notifications_to_a_suppressed_user_are_skipped(): void
    {
        $user = User::factory()->create(['email' => 'bounced@example.com']);
        EmailSuppression::suppress($user->email, EmailSuppressionReason::HardBounce);

        $user->notify(new VerifyEmail);

        $this->assertCount(0, $this->sentMessages());
    }

    public function test_a_password_reset_still_reaches_an_address_suppressed_for_a_complaint(): void
    {
        $user = User::factory()->create(['email' => 'complained@example.com']);
        EmailSuppression::suppress($user->email, EmailSuppressionReason::Complaint);

        $user->notify(new VerifyEmail);
        $this->assertCount(0, $this->sentMessages());

        $user->notify(new ResetPassword('token'));
        $this->assertCount(1, $this->sentMessages());
    }

    public function test_a_password_reset_is_not_sent_to_a_hard_bounced_address(): void
    {
        $user = User::factory()->create(['email' => 'bounced@example.com']);
        EmailSuppression::suppress($user->email, EmailSuppressionReason::HardBounce);

        $user->notify(new ResetPassword('token'));

        $this->assertCount(0, $this->sentMessages());
    }
}
