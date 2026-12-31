<?php

namespace App\Http\Controllers;

use Google\Client;
use Google\Service\Gmail;
use Google\Service\Oauth2;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;

class GoogleAuthController extends Controller
{
    public function redirect()
    {
        return $this->safeCall(function () {
            $client = new Client;
            $client->setClientId(config('services.google.client_id'));
            $client->setClientSecret(config('services.google.client_secret'));
            $client->setRedirectUri(config('services.google.redirect'));
            $client->addScope(Gmail::GMAIL_READONLY);
            $client->addScope(Oauth2::USERINFO_EMAIL);
            $client->setAccessType('offline');
            $client->setPrompt('select_account consent');

            // Encrypted and short-lived, so nobody can attach an account to someone else's user id.
            $client->setState(Crypt::encryptString(json_encode(['user' => Auth::id(), 'until' => now()->addMinutes(15)->timestamp])));

            return response()->json([
                'url' => $client->createAuthUrl(),
            ]);
        }, 'GoogleAuthController@redirect');
    }

    public function callback(Request $request)
    {
        // This endpoint redirects to the FE with status flags rather than returning JSON,
        // so we keep its bespoke try/catch and let the global handler still cover it.
        $code = $request->input('code');

        if (! $code) {
            Log::error('Google Auth Sync Callback: No code provided');

            return redirect(config('app.frontend_url').'/dashboard/profile?error=no_code');
        }

        $client = new Client;
        $client->setClientId(config('services.google.client_id'));
        $client->setClientSecret(config('services.google.client_secret'));
        $client->setRedirectUri(config('services.google.redirect'));

        try {
            $token = $client->fetchAccessTokenWithAuthCode($code);

            if (isset($token['error'])) {
                Log::error('Google Token Fetch Error: '.json_encode($token));

                return redirect(config('app.frontend_url').'/dashboard/profile?error=token_failed');
            }

            $client->setAccessToken($token);

            $oauth2 = new Oauth2($client);
            $googleUser = $oauth2->userinfo->get();

            $user = $this->userFromState((string) $request->input('state'));

            if (! $user) {
                Log::error('Google Sync Callback: missing or expired state.');

                return redirect(config('app.frontend_url').'/login?error=session_expired');
            }

            \App\Models\GoogleAccount::updateOrCreate(
                ['user_id' => $user->id],
                [
                    'email' => $googleUser->email,
                    'access_token' => $token['access_token'],
                    'refresh_token' => $token['refresh_token'] ?? $user->googleAccount?->refresh_token,
                    'token_expires_at' => now()->addSeconds($token['expires_in']),
                    'status' => 'connected',
                ]
            );

            return redirect(config('app.frontend_url').'/dashboard/profile?success=google_connected');
        } catch (\Throwable $e) {
            Log::error('Google Sync Callback Error: '.$e->getMessage());

            return redirect(config('app.frontend_url').'/dashboard/profile?error=exception');
        }
    }

    private function userFromState(string $state): ?\App\Models\User
    {
        try {
            $data = json_decode(Crypt::decryptString($state), true);
        } catch (\Throwable) {
            return null;
        }

        return is_array($data) && ($data['until'] ?? 0) >= now()->timestamp
            ? \App\Models\User::find($data['user'] ?? null)
            : null;
    }

    public function sync(Request $request)
    {
        return $this->safeCall(function () {
            $account = Auth::user()->googleAccount;
            if (! $account) {
                return response()->json(['error' => 'No Google account connected'], 404);
            }

            \App\Jobs\SyncGmailJob::dispatch($account);

            return response()->json([
                'message' => 'Sync started in background',
                'last_synced_at' => $account->fresh()->last_synced_at,
            ]);
        }, 'GoogleAuthController@sync');
    }

    public function disconnect(Request $request)
    {
        return $this->safeCall(function () use ($request) {
            $user = $request->user();
            $account = $user->googleAccount;

            if ($account) {
                try {
                    $client = new Client;
                    $tokenToRevoke = $account->refresh_token ?: $account->access_token;

                    if ($tokenToRevoke) {
                        $client->revokeToken($tokenToRevoke);
                    }
                } catch (\Throwable $e) {
                    Log::error('Google Token Revocation Failed: '.$e->getMessage());
                    // We proceed with deletion anyway to clear local state
                }

                $account->delete();
            }

            return response()->json([
                'message' => 'Google account disconnected and access revoked.',
                'user' => $user->fresh(['googleAccount', 'plan']),
            ]);
        }, 'GoogleAuthController@disconnect');
    }
}
