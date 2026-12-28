<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\ProfileUpdateOtp;
use App\Support\CheckoutReturnUrl;
use App\Support\SafeUrl;
use Illuminate\Http\Request;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SettingsController extends Controller
{
    public function index(Request $request)
    {
        return view('settings', ['user' => $request->user()]);
    }

    public function profile(Request $request)
    {
        return view('profile', ['user' => $request->user(), 'profileOtp' => app(ProfileUpdateOtp::class)->pending($request)]);
    }

    public function photo(Request $request)
    {
        $disk = Storage::disk('local');
        $path = $request->user()->profilePhotoPath();
        abort_unless($disk->exists($path), 404);

        return $disk->response($path, 'profile', [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function uploadPhoto(Request $request)
    {
        $request->validate([
            'photo' => ['required', 'file', 'max:2048', 'image', 'mimes:jpg,jpeg,png,webp',
                        'dimensions:max_width=4096,max_height=4096'],
        ]);
        $path = $request->user()->profilePhotoPath();
        if (! Storage::disk('local')->putFileAs(dirname($path), $request->file('photo'), basename($path))) {
            throw ValidationException::withMessages(['photo' => 'Could not save the photo. Please try again.']);
        }

        return $this->photoResult($request, 'Photo Uploaded Successfully!');
    }

    public function removePhoto(Request $request)
    {
        $disk = Storage::disk('local');
        $path = $request->user()->profilePhotoPath();
        if ($disk->exists($path) && ! $disk->delete($path)) {
            throw ValidationException::withMessages(['photo' => 'Could not remove the photo. Please try again.']);
        }

        return $this->photoResult($request, 'Photo Removed Successfully!');
    }

    private function photoResult(Request $request, string $message)
    {
        if ($request->expectsJson()) {
            return response()->json(['message' => $message]);
        }

        return back()->with('photo_status', $message);
    }

    public function updateProfile(Request $request)
    {
        if (is_string($request->input('phone'))) {
            $phone = preg_replace('/[ ()-]+/', '', trim($request->input('phone')));
            $request->merge(['phone' => preg_replace('/^(?:[+]91|91|0)(?=[0-9]{10}$)/D', '', $phone)]);
        }
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'business_name' => ['required', 'string', 'max:100'],
            'phone' => ['required', 'string', 'regex:/^[0-9]{10}$/D'],
        ], ['phone.regex' => 'Enter a 10-digit Indian mobile number.']);
        $data['phone'] = '+91' . $data['phone'];
        // Save Profile now starts verification. No profile field is changed
        // until the matching email OTP is successfully verified.
        $proposal = [
            'name' => $data['name'], 'business_name' => $data['business_name'], 'phone' => $data['phone'],
        ];
        try {
            $challenge = app(ProfileUpdateOtp::class)->issue($request, $proposal);
        } catch (QueryException) {
            throw ValidationException::withMessages(['profile_otp' => 'Could not start verification. Check the database migration and try again.']);
        }
        $message = 'Verification code sent to your registered email. Enter it within 5 minutes to save your profile.';
        if ($request->expectsJson()) {
            return response()->json(['message' => $message] + $challenge);
        }

        return redirect()->to(route('profile.show', absolute: false), 303)->with('profile_otp_status', $message);
    }

    public function verifyProfileOtp(Request $request)
    {
        $data = $request->validate([
            'challenge_id' => ['required', 'string', 'regex:/^[a-f0-9]{32}$/D'],
            'otp' => ['required', 'string', 'regex:/^[0-9]{6}$/D'],
        ]);
        try {
            $user = app(ProfileUpdateOtp::class)->verify($request, $data['challenge_id'], $data['otp']);
        } catch (QueryException) {
            throw ValidationException::withMessages(['otp' => 'Could not save your profile. Please try again.']);
        }

        return $this->profileUpdateResult($request, $user, 'Profile Updated Successfully!');
    }

    public function cancelProfileOtp(Request $request)
    {
        $data = $request->validate(['challenge_id' => ['required', 'string', 'regex:/^[a-f0-9]{32}$/D']]);
        app(ProfileUpdateOtp::class)->cancel($request, $data['challenge_id']);

        return $this->profileUpdateResult($request, $request->user()->refresh(), 'Pending profile change cancelled.');
    }

    private function profileUpdateResult(Request $request, User $user, string $message)
    {
        if ($request->expectsJson()) {
            return response()->json([
                'message' => $message,
                'profile' => $user->only(['name', 'business_name', 'phone']),
                'display_name' => $user->displayName(),
            ]);
        }

        return redirect()->to(route('profile.show', absolute: false), 303)->with('profile_status', $message);
    }

    public function updateWebhook(Request $request)
    {
        return $this->saveWebhookEndpoint($request, false);
    }

    public function updateSandboxWebhook(Request $request)
    {
        return $this->saveWebhookEndpoint($request, true);
    }

    private function saveWebhookEndpoint(Request $request, bool $sandbox)
    {
        $field = $sandbox ? 'sandbox_webhook_url' : 'webhook_url';
        $other = $sandbox ? 'webhook_url' : 'sandbox_webhook_url';
        $label = $sandbox ? 'Sandbox' : 'Live';
        // An explicit empty field clears an endpoint. An omitted field must
        // never silently remove a saved destination.
        $data = $request->validate([$field => ['present', 'nullable', 'string', 'max:500', 'url:http,https']]);
        $url = trim((string) $data[$field]) ?: null;

        if ($url !== null) {
            // Razorpay incoming webhooks use a different signature protocol.
            // Explain this common setup mistake before attempting DNS resolution.
            $path = rawurldecode((string) parse_url($url, PHP_URL_PATH));
            if (preg_match('~(?:^|/)api/webhooks/razorpay/(?:sandbox|live)/[0-9]+/?$~D', $path)) {
                throw ValidationException::withMessages([
                    $field => 'This is a Razorpay incoming webhook URL. Open UPI Accounts → Razorpay incoming webhooks and copy the URL into the matching Razorpay Dashboard mode. This field is for outgoing notifications to your application.',
                ]);
            }

            try {
                SafeUrl::validate($url);
            } catch (ValidationException $e) {
                // SafeUrl reports webhook_url for both modes; show the error
                // on the exact form that the merchant submitted.
                throw ValidationException::withMessages([
                    $field => $e->errors()['webhook_url'][0] ?? 'The webhook endpoint is not allowed.',
                ]);
            }
        }

        try {
            DB::transaction(function () use ($request, $field, $other, $url) {
                $user = User::whereKey($request->user()->getKey())->lockForUpdate()->firstOrFail();
                if ($url !== null && $user->$other
                    && hash_equals(rtrim($user->$other, '/'), rtrim($url, '/'))) {
                    throw ValidationException::withMessages([
                        $field => 'Use different endpoints for Sandbox and Live webhooks.',
                    ]);
                }
                $user->$field = $url;
                if (! $user->save() || $user->refresh()->$field !== $url) {
                    throw ValidationException::withMessages([
                        $field => 'Could not verify the saved endpoint. Please reload and try again.',
                    ]);
                }
            });
        } catch (QueryException) {
            throw ValidationException::withMessages([
                $field => 'Could not save the webhook endpoint. Please check the database and try again.',
            ]);
        }

        return $this->webhookSettingsResult(
            $request, $sandbox, $field,
            $label.' webhook endpoint '.($url === null ? 'removed successfully!' : 'saved successfully!'),
            ['endpoint' => $url]
        );
    }

    public function updateWebhookSecret(Request $request)
    {
        return $this->saveWebhookSigningSecret($request, false, false);
    }

    public function updateSandboxWebhookSecret(Request $request)
    {
        return $this->saveWebhookSigningSecret($request, true, false);
    }

    private function saveWebhookSigningSecret(Request $request, bool $sandbox, bool $generate)
    {
        $field = $sandbox ? 'sandbox_webhook_secret' : 'webhook_secret';
        $label = $sandbox ? 'Sandbox' : 'Live';
        $secret = $generate
            ? ($sandbox ? 'test_whsec_' : 'whsec_').Str::random(40)
            : $request->validate([$field => ['required', 'string', 'regex:/^[\x21-\x7E]{16,200}$/D']], [
                $field.'.regex' => 'Enter 16–200 printable characters without spaces.',
            ])[$field];

        try {
            DB::transaction(function () use ($request, $field, $secret, $sandbox) {
                $user = User::whereKey($request->user()->getKey())->lockForUpdate()->firstOrFail();
                $other = $sandbox ? 'webhook_secret' : 'sandbox_webhook_secret';
                foreach ([$user->api_secret, $user->sandbox_api_secret, $user->$other] as $existing) {
                    if (is_string($existing) && hash_equals($existing, $secret)) {
                        throw ValidationException::withMessages([
                            $field => 'Use a separate signing secret for each mode, different from your API secrets.',
                        ]);
                    }
                }
                // The User model encrypts this field at rest. Do not put the
                // plaintext secret into a general flash message or old input.
                $user->$field = $secret;
                if (! $user->save() || ! hash_equals($secret, (string) $user->refresh()->$field)) {
                    throw ValidationException::withMessages([
                        $field => 'Could not verify the saved signing secret. Reload and try again.',
                    ]);
                }
            });
        } catch (QueryException) {
            throw ValidationException::withMessages([
                $field => 'Could not save the signing secret. Please check the database and try again.',
            ]);
        }

        $message = $label.' webhook signing secret '.($generate
            ? 'generated successfully! Copy it now; it will not be shown again.'
            : 'saved successfully!');
        // A generated secret is returned only once, to this authenticated
        // request. Manually entered secrets are never echoed back.
        return $this->webhookSettingsResult($request, $sandbox, $field, $message,
            $generate ? ['configured' => true, 'generated_secret' => $secret] : ['configured' => true]);
    }

    private function webhookSettingsResult(Request $request, bool $sandbox, string $field, string $message, array $result)
    {
        if ($request->expectsJson()) {
            return response()->json(['message' => $message, 'field' => $field] + $result)
                ->header('Cache-Control', 'private, no-store');
        }

        $redirect = redirect()->to(route('settings', absolute: false).'#'.($sandbox ? 'sandbox-webhook' : 'live-webhook'))
            ->with($field.'_status', $message);
        if (isset($result['generated_secret'])) {
            $redirect->with(($sandbox ? 'sandbox' : 'live').'_webhook_secret_once_encrypted',
                Crypt::encryptString($result['generated_secret']));
        }
        return $redirect;
    }

    public function regenerateSandboxKeys(Request $request)
    {
        $request->user()->regenerateSandboxApiCredentials();

        return redirect()->to(route('settings', absolute: false).'#sandbox-webhook', 303)
            ->with('status', 'Sandbox credentials generated. Use Show Secret and verify by email to copy the secret.');
    }

    public function revokeSandboxKeys(Request $request)
    {
        $request->user()->revokeSandboxApiCredentials();

        return back()->with('status', 'Sandbox credentials revoked.');
    }

    public function updateRotation(Request $request)
    {
        $request->user()->update($request->validate([
            'rotation_mode' => ['required', Rule::in(array_keys(User::ROTATION_MODES))],
        ]));

        return back()->with('status', 'Account rotation updated.');
    }

    /**
     * Update the list of allowed redirect URL domains.
     * Each entry is a bare hostname (no scheme, no path).
     */
    public function updateRedirectDomains(Request $request)
    {
        $data = $request->validate([
            'redirect_domains' => ['present', 'nullable', 'string', 'max:2000'],
            'default_redirect_url' => ['nullable', 'url:https', 'max:500'],
            'sandbox_default_redirect_url' => ['nullable', 'url:https', 'max:500'],
        ]);

        $domains = [];
        foreach (preg_split('/[\n,]+/', $data['redirect_domains'] ?? '') as $entry) {
            $domain = strtolower(trim($entry));
            if ($domain === '') {
                continue;
            }
            $domain = preg_replace('#^https?://#', '', $domain);
            $domain = rtrim($domain, '/');
            if (! preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $domain)) {
                throw ValidationException::withMessages([
                    'redirect_domains' => 'Enter valid hostnames only, one per line, without a path or port.',
                ]);
            }
            $domains[] = $domain;
        }
        $domains = array_values(array_unique($domains));

        try {
            $saved = DB::transaction(function () use ($request, $data, $domains) {
                $user = User::whereKey($request->user()->getKey())->lockForUpdate()->firstOrFail();
                $values = ['redirect_domains' => $domains ?: null];
                foreach (['default_redirect_url', 'sandbox_default_redirect_url'] as $field) {
                    $provided = array_key_exists($field, $data);
                    $url = $provided ? ($data[$field] ?: null) : $user->$field;
                    if ($url !== null && ! CheckoutReturnUrl::allowed($url, $domains)) {
                        if ($provided) {
                            throw ValidationException::withMessages([
                                $field => 'Enter an HTTPS return URL on an allowed domain, or leave it blank.',
                            ]);
                        }
                        // Older clients which only update the allowlist must
                        // not keep a now-disallowed default.
                        $url = null;
                    }
                    $values[$field] = $url;
                }
                if (! $user->fill($values)->save()) {
                    throw ValidationException::withMessages(['redirect_domains' => 'Could not save redirect settings.']);
                }
                $user->refresh();
                if ($user->allowedRedirectDomains() !== $domains
                    || $user->default_redirect_url !== $values['default_redirect_url']
                    || $user->sandbox_default_redirect_url !== $values['sandbox_default_redirect_url']) {
                    throw ValidationException::withMessages(['redirect_domains' => 'Could not verify the saved redirect settings.']);
                }
                return [
                    'domains' => $user->allowedRedirectDomains(),
                    'default_redirect_url' => $user->default_redirect_url,
                    'sandbox_default_redirect_url' => $user->sandbox_default_redirect_url,
                ];
            });
        } catch (QueryException) {
            throw ValidationException::withMessages(['redirect_domains' => 'Could not save redirect settings. Check the database migration and try again.']);
        }

        $message = 'Redirect settings saved successfully!';
        if ($request->expectsJson()) {
            return response()->json(['message' => $message, 'field' => 'redirect_domains'] + $saved);
        }

        return redirect()->to(route('settings', absolute: false).'#allowed-redirect-domains')
            ->with('redirect_domains_status', $message);
    }

    public function regenerateKeys(Request $request)
    {
        $request->user()->regenerateApiCredentials();

        return redirect()->to(route('settings', absolute: false).'#live-api-credentials', 303)
            ->with('status', 'Live credentials generated. Use Show Secret and verify by email to copy the secret.');
    }

    public function regenerateWebhookSecret(Request $request)
    {
        return $this->saveWebhookSigningSecret($request, false, true);
    }

    public function regenerateSandboxWebhookSecret(Request $request)
    {
        return $this->saveWebhookSigningSecret($request, true, true);
    }
}
