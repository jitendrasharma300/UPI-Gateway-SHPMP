<?php

namespace App\Services;

use Illuminate\Support\Facades\Mail;
use RuntimeException;
use SensitiveParameter;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;

class ProfileOtpMailer
{
    public function deliver(string $recipient, #[SensitiveParameter] string $otp): void
    {
        $this->sendCode($recipient, $otp, 'profile');
    }

    public function deliverApiSecret(string $recipient, #[SensitiveParameter] string $otp, string $mode): void
    {
        if (! in_array($mode, ['live', 'sandbox'], true)) {
            throw new RuntimeException('Invalid verification mode.');
        }
        $this->sendCode($recipient, $otp, $mode.' API credential');
    }

    private function sendCode(string $recipient, #[SensitiveParameter] string $otp, string $purpose): void
    {
        $name = config('mail.default');
        $driver = config("mail.mailers.{$name}.transport");
        // Reject log/array and composite mailers that may fall back to logging.
        if (! in_array($driver, ['smtp', 'sendmail', 'ses', 'ses-v2', 'postmark', 'resend', 'mailgun'], true)) {
            throw new RuntimeException('A direct delivery mailer is required for email verification.');
        }

        $mailer = Mail::mailer($name);
        if ($driver === 'smtp') {
            $transport = $mailer->getSymfonyTransport();
            if (! ($transport instanceof EsmtpTransport) || ! (($stream = $transport->getStream()) instanceof SocketStream)) {
                throw new RuntimeException('Secure SMTP transport is unavailable.');
            }
            // Require STARTTLS or implicit TLS and never bypass certificate validation.
            $transport->setAutoTls(true)->setRequireTls(true);
            $stream->setTimeout(15.0);
            $options = $stream->getStreamOptions();
            $options['ssl']['verify_peer'] = true;
            $options['ssl']['verify_peer_name'] = true;
            $options['ssl']['allow_self_signed'] = false;
            $ca = config('reset_mail.ca_file');
            if ($ca) {
                if (! is_file($ca) || ! is_readable($ca)) {
                    throw new RuntimeException('Configured SMTP CA file is unavailable.');
                }
                $options['ssl']['cafile'] = $ca;
            }
            $stream->setStreamOptions($options);
        }

        // Synchronous delivery; the unencrypted OTP is never put in a queue.
        $sent = $mailer->raw("Your UPI Gateway {$purpose} verification code is {$otp}.\n\n"
            ."It expires in 5 minutes. Enter it only on the signed-in UPI Gateway verification screen.\n"
            ."If you did not request this verification, ignore this email and review your account security. Do not share the code.",
            fn ($message) => $message->to($recipient)->subject('UPI Gateway '.$purpose.' verification code'));
        if ($sent === null) {
            throw new RuntimeException('Verification email was not accepted for sending.');
        }
    }
}
