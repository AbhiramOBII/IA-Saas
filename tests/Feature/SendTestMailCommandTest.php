<?php

namespace Tests\Feature;

use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class SendTestMailCommandTest extends TestCase
{
    public function test_it_sends_a_test_email(): void
    {
        config(['mail.default' => 'array']);
        Event::fake([MessageSent::class]);

        $this->artisan('mail:test', ['email' => 'someone@example.com'])
            ->expectsOutputToContain('Test email sent')
            ->assertSuccessful();

        Event::assertDispatched(MessageSent::class, function (MessageSent $event) {
            $to = $event->message->getTo()[0]->getAddress();

            return $to === 'someone@example.com'
                && str_contains($event->message->getSubject(), 'test email');
        });
    }

    public function test_it_rejects_an_invalid_address(): void
    {
        $this->artisan('mail:test', ['email' => 'not-an-email'])
            ->assertFailed();
    }
}
