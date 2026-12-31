<?php

namespace App\Http\Controllers;

use App\Models\CvTailoring;
use App\Models\Setting;
use App\Models\UserProfile;
use App\Services\Cv\CvDocument;
use App\Services\Cv\CvTailor;
use App\Services\Cv\JobMatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Fitting a CV to one job: suggest edits, remember what the person accepts, save a copy. */
class CvTailoringController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return $this->safeCall(function () use ($request) {
            $tailorings = $request->user()->tailorings()
                ->when($request->query('job_id'), fn ($query, $jobId) => $query->where('job_application_id', $jobId))
                ->latest()
                ->limit(30)
                ->get();

            return response()->json(['data' => $tailorings->map->summary()]);
        }, 'CvTailoringController@index');
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return $this->safeCall(
            fn () => response()->json($request->user()->tailorings()->where('id', $id)->firstOrFail()),
            'CvTailoringController@show'
        );
    }

    public function store(Request $request, CvTailor $tailor): JsonResponse
    {
        return $this->safeCall(function () use ($request, $tailor) {
            $validated = $request->validate([
                'job_id' => 'nullable|string',
                'cv_id' => 'nullable|string',
                'job_description' => 'nullable|string|max:20000',
            ]);

            $user = $request->user();
            $job = isset($validated['job_id']) ? $user->jobApplications()->where('id', $validated['job_id'])->firstOrFail() : null;
            $description = trim((string) (($validated['job_description'] ?? '') ?: $job?->description));
            if (mb_strlen($description) < 60) {
                return $this->failure('Paste the job description first, so there’s something to tailor to.', 'NEEDS_DESCRIPTION', 422);
            }

            $cvs = $user->cvs()->whereNotNull('parsed_data')->latest()->get();
            $cv = $cvs->firstWhere('id', $validated['cv_id'] ?? null)
                ?? $cvs->firstWhere('is_active', true)
                ?? $cvs->first(fn (UserProfile $profile) => ! $profile->isTailored())
                ?? $cvs->first();
            if (! $cv || CvDocument::plainText($cv->parsed_data) === '') {
                return $this->failure('Upload your CV on your profile first.', 'NO_CV', 422);
            }

            $cost = Setting::getVal('credit_cost_cv_optimization', 5);
            if (! $user->hasCredits($cost)) {
                return $this->failure('You don’t have enough credits for this.', 'NOT_ENOUGH_CREDITS', 402, ['required' => $cost, 'available' => $user->credits ?? 0]);
            }

            $result = $tailor->tailor($cv->parsed_data, $description, $job ? "{$job->title} at {$job->company}" : null);
            $user->deductCredits($cost, 'Resume Architect: Optimized for Job Description');

            $tailoring = $user->tailorings()->create([
                'job_application_id' => $job?->id,
                'user_profile_id' => $cv->id,
                'job_title' => $job?->title ?: ($result['job']['title'] ?: null),
                'company' => $job?->company ?: ($result['job']['company'] ?: null),
                'job_description' => $description,
                'result' => $result,
                // Safe edits start accepted; anything the CV can't back up waits for the person.
                'decisions' => [
                    'edits' => (object) collect($result['edits'])->mapWithKeys(fn ($edit) => [$edit['id'] => ['on' => $edit['check'] === null, 'text' => $edit['after']]])->all(),
                    'skills' => $result['skills_to_add'],
                ],
                'score_before' => $result['score']['before'],
                'score_after' => $result['score']['after'],
            ]);

            if ($job) {
                $missing = array_column($result['gaps'], 'requirement');
                $job->update([
                    'description' => $job->description ?: $description,
                    'cv_match_score' => $result['score']['before'],
                    'cv_match_details' => [
                        'strengths' => array_values(array_diff(array_column($result['requirements'], 'label'), $missing)),
                        'gaps' => $missing,
                        'tip' => $result['gaps'][0]['advice'] ?? '',
                    ],
                ]);
            }

            return response()->json($tailoring->fresh(), 201);
        }, 'CvTailoringController@store');
    }

    /**
     * Remember which edits are on and any wording the person changed.
     */
    public function update(Request $request, string $id, JobMatcher $matcher): JsonResponse
    {
        return $this->safeCall(function () use ($request, $id, $matcher) {
            $decisions = $this->validateDecisions($request);
            $tailoring = $request->user()->tailorings()->where('id', $id)->firstOrFail();
            $cv = $this->applied($tailoring, $decisions);
            $tailoring->update([
                'decisions' => $decisions,
                'score_after' => $matcher->score($tailoring->result['requirements'], $cv),
            ]);

            return response()->json($tailoring->summary());
        }, 'CvTailoringController@update');
    }

    /**
     * Save the tailored CV as its own copy. The CV it came from is never changed.
     */
    public function save(Request $request, string $id, JobMatcher $matcher): JsonResponse
    {
        return $this->safeCall(function () use ($request, $id, $matcher) {
            $request->validate([
                'document' => 'nullable|array',
                'profile_name' => 'nullable|string|max:255',
            ]);
            $user = $request->user();
            $tailoring = $user->tailorings()->where('id', $id)->firstOrFail();
            $decisions = $request->has('decisions') ? $this->validateDecisions($request) : ($tailoring->decisions ?? []);
            $document = CvDocument::toStored($request->input('document') ?: $this->applied($tailoring, $decisions));

            $label = implode(' at ', array_filter([$tailoring->job_title, $tailoring->company]));
            $source = $user->cvs()->where('id', $tailoring->user_profile_id)->first();
            $values = [
                'profile_name' => $request->input('profile_name') ?: ($label ? "CV for {$label}" : 'Tailored CV'),
                'parsed_data' => $document,
                'cv_raw_text' => CvDocument::plainText($document),
                'parsed_at' => now(),
            ];

            $saved = $tailoring->saved_profile_id ? $user->cvs()->where('id', $tailoring->saved_profile_id)->first() : null;
            if ($saved) {
                $saved->update($values);
            } else {
                $saved = $user->cvs()->create($values + [
                    'cv_filename' => $source?->cv_filename ?? 'optimized_resume.json',
                    'source_profile_id' => $source?->id ?? $tailoring->user_profile_id,
                    'job_application_id' => $tailoring->job_application_id,
                    'is_active' => false,
                ]);
            }

            $score = $matcher->score($tailoring->result['requirements'], $document);
            $tailoring->update(['saved_profile_id' => $saved->id, 'decisions' => $decisions, 'score_after' => $score]);
            $tailoring->jobApplication?->update(['cv_match_score' => $score]);

            return response()->json(['message' => 'Tailored CV saved.', 'profile' => $saved->fresh(), 'tailoring' => $tailoring->fresh()->summary()]);
        }, 'CvTailoringController@save');
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        return $this->safeCall(function () use ($request, $id) {
            $request->user()->tailorings()->where('id', $id)->firstOrFail()->delete();

            return response()->json(['message' => 'Removed.']);
        }, 'CvTailoringController@destroy');
    }

    /** @return array{edits: array<string, array{on: bool, text: string}>, skills: list<string>} */
    private function validateDecisions(Request $request): array
    {
        $validated = $request->validate([
            'decisions' => 'required|array',
            'decisions.edits' => 'present|array',
            'decisions.edits.*.on' => 'required|boolean',
            'decisions.edits.*.text' => 'required|string|max:2000',
            'decisions.skills' => 'present|array|max:40',
            'decisions.skills.*' => 'string|max:80',
        ]);

        return $validated['decisions'];
    }

    private function applied(CvTailoring $tailoring, array $decisions): array
    {
        $result = $tailoring->result;
        $accepted = [];
        foreach ($result['edits'] as $edit) {
            $decision = $decisions['edits'][$edit['id']] ?? null;
            if ($decision && $decision['on']) {
                $accepted[] = ['target' => $edit['target'], 'after' => $decision['text']];
            }
        }

        return CvTailor::apply($result['source'], $accepted, $decisions['skills'] ?? []);
    }
}
