<?php

declare(strict_types=1);

namespace App\Communication;

use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

/** One transport policy for credential delivery and optional plain-text notifications. */
final class ApprovedEmail
{
    public static function deliveryMailer(): ?string
    {
        $name = config('mail.default');
        $mailers = config('mail.mailers');
        if (! is_string($name) || preg_match('/^[A-Za-z0-9_-]+$/D', $name) !== 1
            || ! is_array($mailers) || ! is_array($mailers[$name] ?? null)) {
            return null;
        }

        $settings = $mailers[$name];
        foreach (['to', 'cc', 'bcc'] as $recipientKey) {
            if (config('mail.'.$recipientKey) !== null || ($settings[$recipientKey] ?? null) !== null) {
                return null;
            }
        }
        $transport = $settings['transport'] ?? null;
        $allowed = ['smtp', 'sendmail', 'ses', 'ses-v2', 'mailgun', 'postmark', 'resend'];
        // In-memory capture is available only through the existing explicit test transports.
        if (app()->environment('testing')) {
            $allowed = [...$allowed, 'memory-test', 'recovery-test', 'otp-block-test'];
        }
        if (! in_array($transport, $allowed, true)) {
            return null;
        }

        // Laravel may derive transport settings from a URL; never permit a URL to
        // select a different transport or inject arbitrary transport configuration.
        $url = $settings['url'] ?? null;
        if ($url !== null && $url !== '') {
            return null;
        }

        return $name;
    }

    public static function send(string $email, string $subject, string $body): bool
    {
        $mailer = self::deliveryMailer();
        if ($mailer === null) {
            return false;
        }
        try {
            Mail::purge($mailer);

            return Mail::mailer($mailer)->raw($body, fn ($message) => $message->to($email)->subject($subject)) !== null;
        } catch (TransportExceptionInterface) {
            return false;
        }
    }
}
