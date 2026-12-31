<?php

namespace App\Http\Controllers;

use App\Models\Document;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class UserController extends Controller
{
    public function transactions(Request $request)
    {
        return $this->safeCall(function () use ($request) {
            $transactions = $request->user()->transactions()->with('plan')->latest()->get();

            return response()->json(['transactions' => $transactions]);
        }, 'UserController@transactions');
    }

    public function creditLogs(Request $request)
    {
        return $this->safeCall(function () use ($request) {
            $logs = $request->user()->creditLogs()->latest()->get();

            return response()->json(['logs' => $logs]);
        }, 'UserController@creditLogs');
    }

    /**
     * How many times the person has used each AI tool, counted from their credit log
     * (free-mode uses are logged at zero cost), plus how many documents they've signed.
     */
    public function usage(Request $request)
    {
        return $this->safeCall(function () use ($request) {
            $user = $request->user();

            $count = function (array $prefixes) use ($user) {
                return $user->creditLogs()
                    ->where('type', 'usage')
                    ->where(function ($q) use ($prefixes) {
                        foreach ($prefixes as $prefix) {
                            $q->orWhere('description', 'like', $prefix.'%');
                        }
                    })
                    ->count();
            };

            $since = $user->creditLogs()->where('type', 'usage')->min('created_at');

            return response()->json([
                'cv_optimisations' => $count(['Resume Architect']),
                'letters_and_proposals' => $count(['Professional Cover Letter', 'High-Impact Proposal']),
                'practice_sessions' => $count(['Interview Prep Guide']),
                'documents_signed' => Document::where('user_id', $user->id)->where('status', 'signed')->count(),
                'since' => $since,
            ]);
        }, 'UserController@usage');
    }

    public function updateSettings(Request $request)
    {
        return $this->safeCall(function () use ($request) {
            $user = $request->user();

            $validated = $request->validate([
                'name' => 'sometimes|required|string|max:255',
                'professional_headline' => 'nullable|string|max:255',
                'ai_tone' => 'sometimes|required|string|in:Professional,Aggressive,Creative,Concise',
                'notifications_enabled' => 'sometimes|boolean',
            ]);

            $user->update($validated);

            return response()->json([
                'message' => 'Settings updated successfully',
                'user' => $user->fresh(['plan', 'googleAccount']),
            ]);
        }, 'UserController@updateSettings');
    }

    public function deleteAccount(Request $request)
    {
        return $this->safeCall(function () use ($request) {
            $user = $request->user();
            Storage::disk('local')->deleteDirectory('cvs/'.$user->id);
            Storage::disk('local')->deleteDirectory('documents/'.$user->id);
            $user->tokens()->delete();
            $user->delete();

            return response()->json(['message' => 'Account deleted successfully']);
        }, 'UserController@deleteAccount');
    }
}
