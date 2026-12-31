<?php

namespace App\Http\Controllers;

use App\Models\Draft;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Letters, proposals and practice guides the person has made. */
class DraftController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return $this->safeCall(function () use ($request) {
            $request->validate(['kind' => ['nullable', Rule::in(Draft::KINDS)], 'job_id' => 'nullable|string']);

            $drafts = $request->user()->drafts()
                ->when($request->query('kind'), fn ($query, $kind) => $query->where('kind', $kind))
                ->when($request->query('job_id'), fn ($query, $jobId) => $query->where('job_application_id', $jobId))
                ->latest()
                ->limit(30)
                ->get();

            return response()->json(['data' => $drafts]);
        }, 'DraftController@index');
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return $this->safeCall(
            fn () => response()->json($request->user()->drafts()->where('id', $id)->firstOrFail()),
            'DraftController@show'
        );
    }

    public function update(Request $request, string $id): JsonResponse
    {
        return $this->safeCall(function () use ($request, $id) {
            $validated = $request->validate([
                'title' => 'sometimes|required|string|max:160',
                'content' => 'sometimes|required|array',
            ]);
            $draft = $request->user()->drafts()->where('id', $id)->firstOrFail();
            if (isset($validated['content'])) {
                $validated['content'] = array_merge($draft->content ?? [], $validated['content']);
            }
            $draft->update($validated);

            return response()->json($draft->fresh());
        }, 'DraftController@update');
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        return $this->safeCall(function () use ($request, $id) {
            $request->user()->drafts()->where('id', $id)->firstOrFail()->delete();

            return response()->json(['message' => 'Removed.']);
        }, 'DraftController@destroy');
    }
}
