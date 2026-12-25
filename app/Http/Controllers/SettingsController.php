<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\SafeUrl;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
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
        return view('profile', ['user' => $request->user()]);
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
        $user = $request->user();
        try {
            $saved = $user->update($data);
            $user->refresh();
        } catch (\Illuminate\Database\QueryException $exception) {
            report($exception);
            throw ValidationException::withMessages(['name' => 'Unable to save your profile. Please try again.']);
        }
        if (! $saved || array_diff_assoc($data, $user->only(array_keys($data)))) {
            throw ValidationException::withMessages(['name' => 'Could not verify the saved details. Reload and check your profile.']);
        }

        $message = 'Profile Updated Successfully!';
        if ($request->expectsJson()) {
            return response()->json([
                'message' => $message,
                'profile' => $user->only(['name', 'business_name', 'phone']),
                'display_name' => $user->displayName(),
            ]);
        }

        return back()->with('profile_status', $message);
    }

    public function updateWebhook(Request $request)
    {
        $data = $request->validate([
            'webhook_url' => ['nullable', 'string', 'max:500'],
        ]);

        $url = $data['webhook_url'] ?? null;

        if ($url !== null && $url !== '') {
            try {
                SafeUrl::validate($url);
            } catch (ValidationException $e) {
                throw $e;
            }
        } else {
            $url = null;
        }

        $request->user()->update(['webhook_url' => $url]);

        return back()->with('status', 'Webhook URL saved.');
    }

    public function updateSandboxWebhook(Request $request)
    {
        $data = $request->validate([
            'sandbox_webhook_url' => ['nullable', 'string', 'max:500'],
        ]);

        $url = ($data['sandbox_webhook_url'] ?? '') ?: null;
        if ($url !== null) {
            SafeUrl::validate($url);

            if ($request->user()->webhook_url
                && hash_equals(rtrim($request->user()->webhook_url, '/'), rtrim($url, '/'))) {
                throw ValidationException::withMessages([
                    'sandbox_webhook_url' => 'Use a separate endpoint for Sandbox webhooks.',
                ]);
            }
        }

        $request->user()->update(['sandbox_webhook_url' => $url]);

        return back()->with('status', 'Sandbox webhook URL saved.');
    }

    public function regenerateSandboxKeys(Request $request)
    {
        $credentials = $request->user()->regenerateSandboxApiCredentials();

        return back()
            ->with('status', 'Sandbox credentials generated. Copy the secret now; it will not be shown again.')
            ->with('sandbox_api_secret_once_encrypted', Crypt::encryptString($credentials['secret']));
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
            'redirect_domains' => ['nullable', 'string', 'max:2000'],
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

        $request->user()->update(['redirect_domains' => $domains ?: null]);

        return back()->with('status', 'Allowed redirect domains updated.');
    }

    public function regenerateKeys(Request $request)
    {
        $credentials = $request->user()->regenerateApiCredentials();

        return back()
            ->with('status', 'New API credentials generated. Copy the secret now; it will not be shown again.')
            ->with('live_api_secret_once_encrypted', Crypt::encryptString($credentials['secret']));
    }

    public function regenerateWebhookSecret(Request $request)
    {
        $secret = $request->user()->regenerateWebhookSecret();

        return back()
            ->with('status', 'New Live webhook signing secret generated. Copy it now; it will not be shown again.')
            ->with('live_webhook_secret_once_encrypted', Crypt::encryptString($secret));
    }

    public function regenerateSandboxWebhookSecret(Request $request)
    {
        $secret = $request->user()->regenerateSandboxWebhookSecret();

        return back()
            ->with('status', 'New Sandbox webhook signing secret generated. Copy it now; it will not be shown again.')
            ->with('sandbox_webhook_secret_once_encrypted', Crypt::encryptString($secret));
    }
}
