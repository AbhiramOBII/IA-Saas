<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;

class SendTestMail extends Command
{
    protected $signature = 'mail:test
                            {email : Address to send the test email to}
                            {--mailer= : Mailer to use (defaults to MAIL_MAILER)}';

    protected $description = 'Send a test email to check the mail setup (e.g. ZeptoMail)';

    public function handle(): int
    {
        $email = $this->argument('email');

        if (Validator::make(['email' => $email], ['email' => 'required|email'])->fails()) {
            $this->error("'{$email}' is not a valid email address.");
            return self::FAILURE;
        }

        $mailer = $this->option('mailer') ?: config('mail.default');

        $this->line("Mailer: <info>{$mailer}</info>");
        $this->line('From:   <info>'.config('mail.from.name').' <'.config('mail.from.address').'></info>');
        $this->line("To:     <info>{$email}</info>");

        $sentAt = now()->toDateTimeString();

        try {
            Mail::mailer($mailer)->raw(
                "This is a test email from ".config('app.name')." sent at {$sentAt} using the '{$mailer}' mailer.\n\n"
                ."If you can read this, outgoing mail is working.",
                function (Message $message) use ($email) {
                    $message->to($email)->subject(config('app.name').' test email');
                }
            );
        } catch (\Throwable $e) {
            $this->error('Sending failed: '.$e->getMessage());
            return self::FAILURE;
        }

        $this->info('Test email sent. Check the inbox (and spam folder).');

        return self::SUCCESS;
    }
}
