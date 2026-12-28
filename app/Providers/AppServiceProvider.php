<?php

namespace App\Providers;

use App\Contracts\BillingProviderInterface;
use App\Models\PaymentAccount;
use App\Policies\PaymentAccountPolicy;
use App\Services\Billing\ManualBillingProvider;
use App\Support\DeploymentUrl;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(BillingProviderInterface::class, ManualBillingProvider::class);
    }

    public function boot(): void
    {
        // Never render detailed exception pages in production, even if an
        // environment file was accidentally deployed with APP_DEBUG=true.
        // In production, force insecure webhooks and insecure redirects off.
        if ($this->app->isProduction()) {
            config([
                'app.debug' => false,
                'session.http_only' => true,
                'session.encrypt' => true,
                'session.secure' => ! DeploymentUrl::isLocalUrl((string) config('app.url')) || config('session.secure'),
                'gateway.webhook_allow_insecure' => false,
                'gateway.allow_insecure_redirects' => false,
            ]);
            if (config('database.default') !== 'mysql') {
                throw new RuntimeException('Production requires a MySQL database connection.');
            }
            $appUrl = (string) config('app.url');
            URL::useOrigin($appUrl);
            URL::useAssetOrigin(config('app.asset_url') ?: $appUrl);

            // Enforce HTTPS in production; allow HTTP only on localhost loopback
            if (str_starts_with(strtolower($appUrl), 'https://') || ! DeploymentUrl::isLocalUrl($appUrl)) {
                URL::forceScheme('https');
            }
        }

        // Per-account shared rate limits for step-up email verification.
        RateLimiter::for('profile-otp-send', fn (Request $request) =>
            Limit::perMinutes(15, 5)->by('profile-otp-send:'.$request->user()->getAuthIdentifier()));
        RateLimiter::for('profile-otp-verify', fn (Request $request) =>
            Limit::perMinutes(15, 20)->by('profile-otp-verify:'.$request->user()->getAuthIdentifier()));

        RateLimiter::for('api-secret-otp-send', fn (Request $request) =>
            Limit::perMinutes(15, 5)->by('api-secret-otp-send:'.$request->user()->getAuthIdentifier()));
        RateLimiter::for('api-secret-otp-verify', fn (Request $request) =>
            Limit::perMinutes(15, 20)->by('api-secret-otp-verify:'.$request->user()->getAuthIdentifier()));

        Gate::policy(PaymentAccount::class, PaymentAccountPolicy::class);
        Gate::define('manual-payment-override', fn ($user) => $user->isAdmin());

        view()->share('csp_nonce', '');

        // ── Structured Queue Worker Lifecycle Logging ────────────────────────
        Queue::before(function (JobProcessing $event) {
            Log::info('Queue worker started processing job', [
                'job_id' => $event->job->getJobId(),
                'job_name' => class_basename($event->job->resolveName()),
                'queue' => $event->job->getQueue(),
                'attempt' => $event->job->attempts(),
                'connection' => $event->connectionName,
            ]);
        });

        Queue::after(function (JobProcessed $event) {
            Log::info('Queue worker completed job successfully', [
                'job_id' => $event->job->getJobId(),
                'job_name' => class_basename($event->job->resolveName()),
                'queue' => $event->job->getQueue(),
                'attempt' => $event->job->attempts(),
            ]);
        });

        Queue::exceptionOccurred(function (JobExceptionOccurred $event) {
            Log::warning('Queue worker job encountered exception and will retry if attempts remain', [
                'job_id' => $event->job->getJobId(),
                'job_name' => class_basename($event->job->resolveName()),
                'attempt' => $event->job->attempts(),
                'max_tries' => $event->job->maxTries(),
                'exception_class' => class_basename($event->exception),
            ]);
        });

        Queue::failing(function (JobFailed $event) {
            Log::error('Queue worker job failed permanently after exhausting all retries', [
                'job_id' => $event->job->getJobId(),
                'job_name' => class_basename($event->job->resolveName()),
                'attempts' => $event->job->attempts(),
                'exception_class' => class_basename($event->exception),
            ]);
        });
    }
}
