<?php

namespace Tests\Feature\Mail;

use Illuminate\Notifications\Messages\MailMessage;
use Tests\TestCase;

class MailThemeTest extends TestCase
{
    public function test_notification_emails_use_the_zenister_theme(): void
    {
        config(['app.name' => 'Zenister']);

        $html = (string) (new MailMessage)
            ->subject('Verify Email Address')
            ->line('Please click the button below to verify your email address.')
            ->action('Verify Email Address', 'https://zenister.test/verify')
            ->render();

        $this->assertStringContainsString('Zenister', $html);
        $this->assertStringContainsString('brand-bar', $html);
        $this->assertStringContainsStringIgnoringCase('background-color: #0d0e12', $html);
        $this->assertStringContainsStringIgnoringCase('background-color: #ff7a45', $html);
        $this->assertStringNotContainsString('laravel.com', $html);
        $this->assertStringNotContainsString('Laravel', $html);
    }
}
