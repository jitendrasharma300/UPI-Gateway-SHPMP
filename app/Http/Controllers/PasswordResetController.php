<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Mail;

use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;

class PasswordResetController extends Controller
{
    private function traceReset(string $event, array $context = []): void
    {
        $line = date('c').' '.$event.' '.json_encode($context, JSON_INVALID_UTF8_SUBSTITUTE).PHP_EOL;
        if (@file_put_contents(storage_path('logs/reset-mail.log'), $line, FILE_APPEND | LOCK_EX) === false) {
            error_log('reset-mail: '.$line);
        }
    }

    public function requestForm()
    {
        $this->traceReset('form_opened');
        return view('auth.forgot-password');
    }

    public function sendLink(Request $request)
    {
        $this->traceReset('request_received', [
            'cached' => app()->configurationIsCached(),
            'env_file' => is_file(base_path('.env')),
            'production_file' => is_file(base_path('.env.production')),
        ]);
        $data = $request->validate(['email' => ['required', 'email', 'max:255']]);

        $mailer = config('mail.default');
        $driver = config("mail.mailers.$mailer.transport");
        $this->traceReset('configuration', [
            'driver' => $driver,
            'scheme' => config('mail.mailers.smtp.scheme'),
            'host' => parse_url('smtp://'.config('mail.mailers.smtp.host'), PHP_URL_HOST),
            'port' => config('mail.mailers.smtp.port'),
            'mail_url_override' => filled(config('mail.mailers.smtp.url')),
            'username_set' => filled(config('mail.mailers.smtp.username')),
            'password_set' => filled(config('mail.mailers.smtp.password')),
            'ca' => !config('reset_mail.ca_file') ? 'system' :
                (is_readable(config('reset_mail.ca_file')) ? 'readable' : 'missing_or_unreadable'),
        ]);
        $stage = 'configuration';
        try {
            // The stock failover mailer may log an entire reset email.
            // Only direct delivery transports are permitted in production.
            if (app()->isProduction() && ! in_array($driver, ['smtp', 'sendmail', 'ses', 'ses-v2', 'postmark', 'resend', 'mailgun'], true)) {
                throw new \RuntimeException('No delivery transport configured.');
            }

            if ($driver === 'smtp') {
                $stream = Mail::mailer($mailer)->getSymfonyTransport()->getStream();
                if ($stream instanceof SocketStream) {
                    $stream->setTimeout((float) (config("mail.mailers.$mailer.timeout") ?? 15));
                    $ca = config('reset_mail.ca_file');
                    if ($ca) {
                        $stage = 'ca_file';
                        if (! is_file($ca) || ! is_readable($ca)) {
                            throw new \RuntimeException('Missing SMTP CA file.');
                        }
                        $options = $stream->getStreamOptions();
                        $options['ssl']['cafile'] = $ca;
                        $options['ssl']['verify_peer'] = true;
                        $options['ssl']['verify_peer_name'] = true;
                        $stream->setStreamOptions($options);
                    }
                }
            }

            $stage = 'reset_link';
            $status = Password::sendResetLink($data);
            $this->traceReset(match ($status) {
                Password::RESET_THROTTLED => 'throttled',
                Password::INVALID_USER => 'no_matching_account',
                Password::RESET_LINK_SENT => 'notification_processed',
                default => 'unexpected_result',
            });
        } catch (\Throwable $error) {
            // SMTP traces can contain credentials and reset URLs. Log only a category.
            $reason = match (true) {
                $error instanceof \Illuminate\Database\QueryException => 'database',
                $error instanceof TransportExceptionInterface => match (true) {
                    (bool) preg_match('/certificate|ssl|tls|crypto/i', $error->getMessage()) => 'smtp_tls',
                    (bool) preg_match('/authenticat|535|credentials/i', $error->getMessage()) => 'smtp_auth',
                    (bool) preg_match('/connection|socket|timed out/i', $error->getMessage()) => 'smtp_connection',
                    default => 'smtp_rejected',
                },
                default => $stage,
            };
            $this->traceReset('failed', [
                'reason' => $reason,
                'type' => get_class($error),
                'code' => (int) $error->getCode(),
                'file' => basename($error->getFile()),
                'line' => $error->getLine(),
            ]);
        }

        // Keep the same public response for unknown, throttled and registered addresses.
        $message = 'If the address is registered, check your inbox and spam folder for a reset link. If nothing arrives, wait a minute before retrying or contact support.';
        if ($request->expectsJson()) {
            return response()->json(['message' => $message, 'received' => true])
                ->header('Cache-Control', 'no-store');
        }

        return redirect()->route('password.request')->with('status', $message);
    }

    public function resetForm(Request $request, string $token)
    {
        return view('auth.reset-password', ['token' => $token, 'email' => $request->query('email')]);
    }

    public function reset(Request $request)
    {
        $rule = PasswordRule::min(10);
        if (app()->isProduction()) {
            $rule = $rule->uncompromised();
        }
        $data = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'confirmed', $rule],
        ]);

        $status = Password::reset($data, function (User $user, string $password): void {
            $user->forceFill([
                'password' => $password,
                'remember_token' => Str::random(60),
            ])->save();
            event(new PasswordReset($user));
        });

        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages(['email' => 'This reset link is invalid or has expired.']);
        }

        return redirect()->route('login')->with('status', 'Password reset. You can now log in.');
    }
}
