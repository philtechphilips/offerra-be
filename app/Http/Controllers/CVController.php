<?php

namespace App\Http\Controllers;

use App\Models\CvTailoring;
use App\Models\Draft;
use App\Models\JobApplication;
use App\Models\Setting;
use App\Models\User;
use App\Models\UserProfile;
use App\Notifications\GenericNotification;
use App\Services\Ai\AiChatService;
use App\Services\Cv\CvDocument;
use App\Services\Cv\CvParser;
use App\Services\Cv\CvTailor;
use App\Services\Cv\CvTextExtractor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class CVController extends Controller
{
    private const HONESTY = "\n\nSTAY TRUE TO THE CV: use only employers, titles, dates, tools, numbers and results that are in the CV data. Never invent or estimate a number. If the job asks for something the CV doesn't show, leave it out or lead with the closest real experience.";

    public function __construct(private AiChatService $aiChatService) {}

    /**
     * Upload a CV, read it and turn it into structured data.
     */
    public function upload(Request $request, CvTextExtractor $extractor, CvParser $parser): JsonResponse
    {
        return $this->safeCall(function () use ($request, $extractor, $parser) {
            $request->validate([
                'cv' => 'required|file|mimes:pdf,txt,docx|max:5120',
            ], [
                'cv.mimes' => 'Upload a PDF, Word (.docx) or text file. If yours is an older .doc, open it and save it as .docx first.',
                'cv.max' => 'That file is over 5 MB. Try a smaller one.',
            ]);

            $file = $request->file('cv');
            $user = $request->user();
            $filename = $file->getClientOriginalName();

            try {
                $rawText = $extractor->extract($file->getRealPath(), $file->getClientOriginalExtension());
            } catch (\Throwable $e) {
                Log::warning('CV text extraction failed', ['error' => $e->getMessage()]);
                $rawText = '';
            }

            if (mb_strlen($rawText) < 40) {
                return $this->failure('We couldn’t read any text in that file. If it’s a scan or a photo, export it from Word or Google Docs as a PDF and try again.', 'UNREADABLE_CV', 422);
            }

            $parsed = null;
            if ($this->aiChatService->isConfigured()) {
                try {
                    $parsed = $parser->parse($rawText);
                } catch (\Throwable $e) {
                    Log::warning('CV parsing failed', ['error' => $e->getMessage()]);
                }
            }

            $path = $file->store('cvs/'.$user->id, 'local');
            UserProfile::where('user_id', $user->id)->update(['is_active' => false]);
            $profile = UserProfile::create([
                'user_id' => $user->id,
                'cv_filename' => $filename,
                'profile_name' => pathinfo($filename, PATHINFO_FILENAME),
                'cv_raw_text' => $rawText,
                'file_path' => $path,
                'parsed_data' => $parsed,
                'parsed_at' => $parsed ? now() : null,
                'is_active' => true,
            ]);

            $user->notify(new GenericNotification(
                $parsed ? 'Your CV is ready' : 'We saved your CV but couldn’t read it all',
                $parsed ? 'Offerra will use it for matching, tailoring and auto-fill.' : 'Open your profile and press “Read again”.',
                $parsed ? 'info' : 'warning',
                '/dashboard/profile'
            ));

            return response()->json([
                'message' => $parsed ? 'CV uploaded.' : 'CV saved, but we couldn’t read all of it. Try “Read again” on your profile.',
                'filename' => $filename,
                'parsed' => (bool) $parsed,
                'profile' => $profile->fresh(),
            ]);
        }, 'CVController@upload');
    }

    /**
     * Read a saved CV again, for one that failed or was read badly the first time.
     */
    public function reparse(Request $request, string $id, CvTextExtractor $extractor, CvParser $parser): JsonResponse
    {
        return $this->safeCall(function () use ($request, $id, $extractor, $parser) {
            $profile = $request->user()->cvs()->where('id', $id)->firstOrFail();
            if ($profile->isTailored()) {
                return $this->failure('This version was made from another CV, so there’s no file to read again.', 'NO_SOURCE_FILE', 422);
            }

            $rawText = (string) $profile->cv_raw_text;
            if ($profile->file_path && Storage::disk('local')->exists($profile->file_path)) {
                $rawText = $extractor->extract(
                    Storage::disk('local')->path($profile->file_path),
                    pathinfo((string) $profile->cv_filename, PATHINFO_EXTENSION)
                ) ?: $rawText;
            }

            $profile->update([
                'cv_raw_text' => $rawText,
                'parsed_data' => $parser->parse($rawText),
                'parsed_at' => now(),
            ]);

            return response()->json(['message' => 'CV read again.', 'profile' => $profile->fresh()]);
        }, 'CVController@reparse');
    }

    /**
     * The person's CVs, with the default one first described at the top level for the extension.
     */
    public function show(Request $request): JsonResponse
    {
        return $this->safeCall(function () use ($request) {
            $profiles = $request->user()->cvs()->latest()->get();
            $default = $profiles->firstWhere('is_active', true) ?? $profiles->first();
            $jobs = JobApplication::where('user_id', $request->user()->id)
                ->whereIn('id', $profiles->pluck('job_application_id')->filter())
                ->get(['id', 'title', 'company'])
                ->keyBy('id');

            return response()->json([
                'has_cv' => $profiles->isNotEmpty(),
                'filename' => $default?->cv_filename,
                'profile_name' => $default?->profile_name,
                'parsed_data' => $default?->parsed_data,
                'is_active' => (bool) $default?->is_active,
                'cvs' => $profiles->map(fn (UserProfile $profile) => [
                    'id' => $profile->id,
                    'filename' => $profile->cv_filename,
                    'profile_name' => $profile->profile_name,
                    'parsed_data' => $profile->parsed_data,
                    'document' => CvDocument::normalize($profile->parsed_data),
                    'is_active' => $profile->is_active,
                    'is_tailored' => $profile->isTailored(),
                    'source_profile_id' => $profile->source_profile_id,
                    'job' => $profile->job_application_id ? $jobs->get($profile->job_application_id)?->only(['id', 'title', 'company']) : null,
                    'parsed_at' => $profile->parsed_at,
                    'created_at' => $profile->created_at,
                    'updated_at' => $profile->updated_at,
                ]),
            ]);
        }, 'CVController@show');
    }

    /**
     * Save edits made to a CV by hand.
     */
    public function update(Request $request, string $id): JsonResponse
    {
        return $this->safeCall(function () use ($request, $id) {
            $validated = $request->validate([
                'profile_name' => 'sometimes|required|string|max:255',
                'document' => 'sometimes|required|array',
            ]);
            $profile = $request->user()->cvs()->where('id', $id)->firstOrFail();

            if (isset($validated['document'])) {
                $profile->parsed_data = CvDocument::toStored($validated['document']);
                $profile->parsed_at = now();
                if ($profile->isTailored()) {
                    $profile->cv_raw_text = CvDocument::plainText($validated['document']);
                }
            }
            if (isset($validated['profile_name'])) {
                $profile->profile_name = $validated['profile_name'];
            }
            $profile->save();

            return response()->json(['message' => 'CV saved.', 'profile' => $profile->fresh()]);
        }, 'CVController@update');
    }

    /**
     * Delete a CV and its uploaded file.
     */
    public function destroy(Request $request, $id): JsonResponse
    {
        return $this->safeCall(function () use ($request, $id) {
            $profile = $request->user()->cvs()->where('id', $id)->firstOrFail();
            $wasActive = $profile->is_active;

            if ($profile->file_path) {
                Storage::disk('local')->delete($profile->file_path);
            }
            CvTailoring::where('user_id', $request->user()->id)->where('saved_profile_id', $profile->id)->update(['saved_profile_id' => null]);
            $profile->delete();

            if ($wasActive) {
                $remaining = $request->user()->cvs()->latest()->get();
                $next = $remaining->first(fn (UserProfile $cv) => ! $cv->isTailored()) ?? $remaining->first();
                $next?->update(['is_active' => true]);
            }

            return response()->json(['message' => 'CV deleted.']);
        }, 'CVController@destroy');
    }

    /**
     * Make a CV the default for every tool.
     */
    public function activate(Request $request, $id): JsonResponse
    {
        return $this->safeCall(function () use ($request, $id) {
            $profile = $request->user()->cvs()->where('id', $id)->firstOrFail();
            $request->user()->cvs()->where('id', '!=', $profile->id)->update(['is_active' => false]);
            $profile->update(['is_active' => true]);

            return response()->json(['message' => 'CV activated.']);
        }, 'CVController@activate');
    }

    /**
     * AI Auto-fill: Takes form field descriptions and returns values from CV data.
     */
    public function autofill(Request $request): JsonResponse
    {
        return $this->safeCall(function () use ($request) {
            $request->validate([
                'fields' => 'required|array|max:120',
                'fields.*.id' => 'required|string',
                'fields.*.label' => 'nullable|string',
                'fields.*.type' => 'nullable|string',
                'fields.*.placeholder' => 'nullable|string',
                'fields.*.options' => 'nullable|array',
                'job_context' => 'nullable|string',
            ]);

            $profile = $this->cvFor($request);
            if (! $profile) {
                return $this->noCv();
            }

            $cv = CvDocument::plainText($profile->parsed_data);
            $contact = json_encode(array_intersect_key(CvDocument::normalize($profile->parsed_data), array_flip(['full_name', 'email', 'phone', 'location', 'links', 'current_title'])));
            $fields = json_encode($request->input('fields'));
            $job = mb_substr((string) $request->input('job_context', 'Not specified'), 0, 6000);

            $filled = $this->aiChatService->json([
                [
                    'role' => 'system',
                    'content' => "You draft answers to a job application form in the applicant's own voice: first person, natural and specific. They will read every answer before they send it.

RULES:
1. Use only facts from their CV. Never claim a skill, tool, number of years or result it doesn't show.
2. When the CV doesn't answer a question, return null for that field so the applicant fills it in. That includes years with a tool the CV doesn't mention, salary, notice period, start date, referrals, and yes/no questions about experience it doesn't show.
3. Always return null for: work authorisation, visa or sponsorship, criminal record, disability, veteran status, gender, race, ethnicity, religion, age, consent and agreement boxes, signatures, passwords, ID, bank or card numbers.
4. For a related skill, say plainly what they have used (\"I've worked mostly with PostgreSQL\") rather than implying more.
5. For a field with options, return one option exactly as written, or null.
6. Contact details: copy them exactly.
7. Short text fields: one or two sentences. Text areas: three to five sentences with a real example from the CV.
8. Don't mention a CV, a résumé or AI.",
                ],
                [
                    'role' => 'user',
                    'content' => "Contact details:\n{$contact}\n\nCV:\n{$cv}\n\nJob:\n{$job}\n\nForm fields:\n{$fields}\n\nReply with a JSON object: {\"answers\": {\"field id\": \"value or null\"}}",
                ],
            ], 60);

            $answers = is_array($filled['answers'] ?? null) ? $filled['answers'] : $filled;
            $asked = array_column($request->input('fields'), 'id');
            $answers = array_filter($answers, fn ($value, $key) => in_array((string) $key, $asked, true) && is_scalar($value) && $value !== '', ARRAY_FILTER_USE_BOTH);

            return response()->json([
                'success' => true,
                'filled_fields' => (object) $answers,
                'left_blank' => array_values(array_diff($asked, array_map('strval', array_keys($answers)))),
            ]);
        }, 'CVController@autofill');
    }

    /**
     * How well the person's CV matches a job. Saved on the job when job_id is given.
     */
    public function matchScore(Request $request, CvTailor $tailor): JsonResponse
    {
        return $this->safeCall(function () use ($request, $tailor) {
            $request->validate([
                'job_id' => 'nullable|string',
                'job_title' => 'required_without:job_id|nullable|string|max:500',
                'job_context' => 'required_without:job_id|nullable|string',
            ]);

            $job = $this->jobFor($request);
            $description = trim((string) ($request->input('job_context') ?: $job?->description));
            if (mb_strlen($description) < 60) {
                return $this->failure('Add the job description first, so there’s something to match against.', 'NEEDS_DESCRIPTION', 422);
            }

            $profile = $this->cvFor($request);
            if (! $profile) {
                return $this->noCv();
            }
            $cost = Setting::getVal('credit_cost_match_score', 1);
            if ($refusal = $this->cannotPay($request->user(), $cost)) {
                return $refusal;
            }

            $title = $request->input('job_title') ?: $job?->title;
            $match = $tailor->assess($profile->parsed_data, $description, $title);
            $details = ['strengths' => $match['strengths'], 'gaps' => $match['gaps'], 'tip' => $match['tip']];

            $request->user()->deductCredits($cost, mb_substr("Match Analysis: {$title}", 0, 250));
            $job?->update(['cv_match_score' => $match['score'], 'cv_match_details' => $details]);

            return response()->json(['match_percentage' => $match['score']] + $details);
        }, 'CVController@matchScore');
    }

    /**
     * Generate Social bios & titles using the active CV.
     */
    public function generateBios(Request $request): JsonResponse
    {
        return $this->safeCall(function () use ($request) {
            $profile = $this->cvFor($request);
            if (! $profile) {
                return $this->noCv();
            }
            $cost = Setting::getVal('credit_cost_social_bios', 3);
            if ($refusal = $this->cannotPay($request->user(), $cost)) {
                return $refusal;
            }

            $cv = CvDocument::plainText($profile->parsed_data);
            $result = $this->aiChatService->json([
                [
                    'role' => 'system',
                    'content' => 'You write short, specific profile bios in a real person’s voice: plain words, concrete work, no buzzwords, hashtags or emoji.'.self::HONESTY,
                ],
                [
                    'role' => 'user',
                    'content' => "CV:\n{$cv}\n\nWrite a LinkedIn headline (under 200 characters) and About section (three short paragraphs), an X bio (under 160 characters), an Upwork headline and overview, and a GitHub bio (under 160 characters). Reply with JSON:\n{\"linkedin\": {\"headline\": \"\", \"about\": \"\"}, \"twitter\": \"\", \"upwork\": {\"headline\": \"\", \"description\": \"\"}, \"github\": \"\"}",
                ],
            ], 60);

            $request->user()->deductCredits($cost, 'Social Bio Generation for Profile');

            return response()->json($result);
        }, 'CVController@generateBios');
    }

    /**
     * The older one-shot rewrite. Kept so an open browser tab or older extension still works;
     * the app now uses CvTailoringController.
     */
    public function refactorResume(Request $request, CvTailor $tailor): JsonResponse
    {
        return $this->safeCall(function () use ($request, $tailor) {
            $request->validate([
                'job_description' => 'required|string|max:20000',
                'cv_id' => 'nullable|string',
            ]);
            $profile = $this->cvFor($request);
            if (! $profile) {
                return $this->noCv();
            }
            $cost = Setting::getVal('credit_cost_cv_optimization', 5);
            if ($refusal = $this->cannotPay($request->user(), $cost)) {
                return $refusal;
            }

            $result = $tailor->tailor($profile->parsed_data, $request->input('job_description'));
            $cv = CvTailor::apply($result['source'], array_filter($result['edits'], fn ($edit) => $edit['check'] === null), $result['skills_to_add']);
            $request->user()->deductCredits($cost, 'Resume Architect: Optimized for Job Description');

            $sections = [];
            foreach (['education' => 'Education', 'projects' => 'Projects'] as $key => $title) {
                if ($cv[$key]) {
                    $sections[] = ['title' => $title, 'content' => implode("\n", array_map(fn ($item) => '• '.implode(', ', array_filter($item)), $cv[$key]))];
                }
            }
            if ($cv['certifications']) {
                $sections[] = ['title' => 'Certifications', 'content' => implode("\n", array_map(fn ($c) => "• {$c}", $cv['certifications']))];
            }

            return response()->json([
                'optimized_summary' => $cv['summary'],
                'key_skills_to_highlight' => $cv['skills'],
                'experience_optimization' => array_map(fn ($role) => [
                    'company' => $role['company'],
                    'original_title' => $role['title'],
                    'duration' => $role['duration'],
                    'tailored_bullets' => $role['bullets'],
                ], $cv['work_experience']),
                'additional_sections' => [...$sections, ...$cv['custom_sections']],
                'strategic_advice' => implode(' ', array_map(fn ($gap) => "{$gap['requirement']}: {$gap['advice']}", array_slice($result['gaps'], 0, 3))),
            ]);
        }, 'CVController@refactorResume');
    }

    /**
     * Save from the older editor. Always a separate copy: it must never replace the CV it came from
     * or become the default without being asked.
     */
    public function storeRefactored(Request $request): JsonResponse
    {
        return $this->safeCall(function () use ($request) {
            $request->validate([
                'resume_data' => 'required|array',
                'profile_name' => 'required|string|max:255',
                'cv_id' => 'nullable|string',
            ]);

            $data = $request->input('resume_data');
            $existing = $request->filled('cv_id')
                ? $request->user()->cvs()->where('id', $request->input('cv_id'))->first()
                : null;
            $source = $existing ?? $this->cvFor($request);

            $document = CvDocument::toStored([
                'full_name' => $data['fullName'] ?? '',
                'email' => $data['email'] ?? '',
                'phone' => $data['phone'] ?? '',
                'location' => $data['location'] ?? '',
                'current_title' => $data['jobTitle'] ?? '',
                'links' => $data['links'] ?? [],
                'summary' => $data['summary'] ?? '',
                'skills' => $data['skills'] ?? [],
                'work_experience' => $data['experience'] ?? [],
                'custom_sections' => $data['customSections'] ?? [],
            ]);
            $values = [
                'profile_name' => $request->input('profile_name'),
                'parsed_data' => $document,
                'cv_raw_text' => CvDocument::plainText($document),
                'parsed_at' => now(),
            ];

            $profile = $existing?->isTailored()
                ? tap($existing)->update($values)
                : $request->user()->cvs()->create($values + [
                    'cv_filename' => 'optimized_resume.json',
                    'source_profile_id' => $source?->id,
                    'is_active' => false,
                ]);

            return response()->json(['message' => 'CV saved.', 'profile' => $profile]);
        }, 'CVController@storeRefactored');
    }

    /**
     * Write Proposal: Generates a persuasive job proposal (e.g., for Upwork) using CV data.
     */
    public function generateProposal(Request $request): JsonResponse
    {
        return $this->safeCall(function () use ($request) {
            $request->validate([
                'job_description' => 'required_without:job_id|nullable|string|max:20000',
                'job_id' => 'nullable|string',
                'cv_id' => 'nullable|string',
                'channel' => 'nullable|string|in:upwork,referral,outreach',
            ]);
            $channel = $request->input('channel', 'upwork');
            $brief = match ($channel) {
                'referral' => 'A short, friendly message to someone they know at the company, asking for a referral. Under 150 words. Make the ask clear and easy to say yes to, with one or two of their strongest proof points.',
                'outreach' => 'A short email or LinkedIn message to the hiring manager. Under 180 words. Open with something specific to the role, give one or two proof points, and ask for a short call.',
                default => 'An Upwork proposal. 120 to 200 words. The first line must speak to what the client needs, not introduce the writer. Say how they would approach the work, point to one or two relevant projects with their links, and end with an easy next step or one good question.',
            };

            return $this->write($request, Draft::PROPOSAL, 'credit_cost_proposal_generation', 2, 'High-Impact Proposal Generation', [
                'system' => "You write messages that win work, in the sender's own voice: first person, direct and warm, plain words, no hype. Refer to details from the post so it's clear they read it.\n\nWRITE: {$brief}".self::HONESTY,
                'shape' => '{"proposal": "the full message, with line breaks", "strategy_used": "one or two sentences on why it opens and argues this way"}',
                'field' => 'proposal',
                'meta' => ['channel' => $channel],
            ]);
        }, 'CVController@generateProposal');
    }

    /**
     * Generate Cover Letter: Creates a professional cover letter based on CV and JD.
     */
    public function generateCoverLetter(Request $request): JsonResponse
    {
        return $this->safeCall(function () use ($request) {
            $request->validate([
                'job_description' => 'required_without:job_id|nullable|string|max:20000',
                'job_id' => 'nullable|string',
                'cv_id' => 'nullable|string',
                'tone' => 'nullable|string|in:professional,conversational,executive',
            ]);
            $tone = $request->input('tone') ?? match ($request->user()->ai_tone) {
                'Creative' => 'conversational',
                'Aggressive', 'Concise' => 'executive',
                default => 'professional',
            };
            $voice = match ($tone) {
                'conversational' => 'Relaxed and friendly, with short sentences and plain words, still polished.',
                'executive' => 'Brief and authoritative: outcomes, scope and leadership first.',
                default => 'Professional, confident and warm.',
            };

            return $this->write($request, Draft::COVER_LETTER, 'credit_cost_cover_letter', 5, 'Professional Cover Letter Generation', [
                'system' => "You write a cover letter for one specific job, in the candidate's own voice.

- Work from the job post: the role, the company and its two or three main needs. Meet each need with one concrete thing from the CV.
- Open with something specific to this company or role. Never \"I am writing to apply\", \"My name is\" or \"I am passionate\".
- 200 to 320 words, three or four short paragraphs, ending with a simple invitation to talk.
- Greet the hiring manager by name only if the post gives one; otherwise \"Dear hiring team,\" or \"Dear {company} team,\". No address block, date or placeholders in brackets.
- Sign off with the candidate's name.

TONE: {$voice}".self::HONESTY,
                'shape' => '{"cover_letter": "the full letter, with line breaks", "strategic_approach": "one or two sentences: which needs it answers and what it uses as proof"}',
                'field' => 'cover_letter',
                'meta' => ['tone' => $tone],
            ]);
        }, 'CVController@generateCoverLetter');
    }

    /**
     * Interview Prep: Generates interview questions and suggested answers.
     */
    public function generateInterviewPrep(Request $request): JsonResponse
    {
        return $this->safeCall(function () use ($request) {
            $request->validate([
                'job_description' => 'required_without:job_id|nullable|string|max:20000',
                'job_id' => 'nullable|string',
                'cv_id' => 'nullable|string',
            ]);
            $job = $this->jobFor($request);
            $description = trim((string) ($request->input('job_description') ?: $job?->description));
            if (mb_strlen($description) < 60) {
                return $this->failure('Add the job description first, so the questions fit the role.', 'NEEDS_DESCRIPTION', 422);
            }
            $profile = $this->cvFor($request);
            if (! $profile) {
                return $this->noCv();
            }
            $cost = Setting::getVal('credit_cost_interview_prep', 10);
            if ($refusal = $this->cannotPay($request->user(), $cost)) {
                return $refusal;
            }

            $cv = CvDocument::plainText($profile->parsed_data);
            $answer = $this->aiChatService->json([
                [
                    'role' => 'system',
                    'content' => "You are an experienced hiring manager helping a candidate rehearse. Write the questions this team is likely to ask this person, including the hard ones: claims on the CV they'll be pressed on, trade-offs, failures, and gaps against the job.

For each question:
- \"category\": one of Technical, Behavioural, Curveball, Your CV, Motivation.
- \"question\": one sharp question, as it would be said out loud.
- \"suggested_answer\": in the first person, from the CV. For behavioural questions use four lines starting 'Situation: ', 'Task: ', 'Action: ' and 'Result: '. Otherwise answer directly. Where the CV has no example, say what to talk about instead of making one up.
- \"why_this_works\": one sentence on what a good answer shows.".self::HONESTY,
                ],
                [
                    'role' => 'user',
                    'content' => "CV:\n{$cv}\n\nJob:\n".mb_substr($description, 0, 16000)."\n\nWrite 14 to 18 questions, a good mix of categories, most likely first. Reply with JSON:\n{\"prep_guide\": [{\"category\": \"\", \"question\": \"\", \"suggested_answer\": \"\", \"why_this_works\": \"\"}], \"general_tips\": [\"five short, practical tips for this interview\"]}",
                ],
            ], 85);

            $guide = [];
            foreach (is_array($answer['prep_guide'] ?? null) ? $answer['prep_guide'] : [] as $item) {
                $question = trim((string) (is_array($item) ? ($item['question'] ?? '') : ''));
                if ($question === '') {
                    continue;
                }
                $guide[] = [
                    'category' => trim((string) ($item['category'] ?? '')) ?: 'General',
                    'question' => $question,
                    'suggested_answer' => trim((string) ($item['suggested_answer'] ?? '')),
                    'why_this_works' => trim((string) ($item['why_this_works'] ?? '')),
                ];
            }
            if (count($guide) < 5) {
                throw new \App\Services\Ai\AiException('Too few interview questions: '.count($guide));
            }
            $tips = array_values(array_filter(array_map(fn ($tip) => is_string($tip) ? trim($tip) : '', $answer['general_tips'] ?? [])));

            $request->user()->deductCredits($cost, 'Interview Prep Guide: Analysis & STAR Method Answers');
            $draft = $this->saveDraft($request, Draft::INTERVIEW_PREP, $job, $description, ['prep_guide' => $guide, 'general_tips' => $tips]);

            return response()->json([
                'draft_id' => $draft->id,
                'prep_guide' => $guide,
                'general_tips' => $tips,
                'meta' => [
                    'generated_at' => now()->toIso8601String(),
                    'question_count' => count($guide),
                    'credit_cost' => $cost,
                ],
            ]);
        }, 'CVController@generateInterviewPrep');
    }

    /**
     * Shared by the cover letter and proposal writers.
     *
     * @param  array{system: string, shape: string, field: string, meta: array<string, string>}  $spec
     */
    private function write(Request $request, string $kind, string $costKey, int $defaultCost, string $usage, array $spec): JsonResponse
    {
        $job = $this->jobFor($request);
        $description = trim((string) ($request->input('job_description') ?: $job?->description));
        if (mb_strlen($description) < 60) {
            return $this->failure('Add the job description first. A few lines about the role is enough.', 'NEEDS_DESCRIPTION', 422);
        }
        $profile = $this->cvFor($request);
        if (! $profile) {
            return $this->noCv();
        }
        $cost = Setting::getVal($costKey, $defaultCost);
        if ($refusal = $this->cannotPay($request->user(), $cost)) {
            return $refusal;
        }

        $document = CvDocument::normalize($profile->parsed_data);
        $name = $document['full_name'] ?: $request->user()->name;
        $links = implode(', ', array_column($document['links'], 'value'));
        $label = $job ? "{$job->title} at {$job->company}" : null;

        $result = $this->aiChatService->json([
            ['role' => 'system', 'content' => $spec['system'].$this->preferredStyle($request->user())],
            [
                'role' => 'user',
                'content' => "Name: {$name}\nLinks: {$links}\n\nCV:\n".CvDocument::plainText($document)."\n\nJob".($label ? " ({$label})" : '').":\n".mb_substr($description, 0, 16000)."\n\nReply with JSON:\n{$spec['shape']}",
            ],
        ], 70);

        if (trim((string) ($result[$spec['field']] ?? '')) === '') {
            throw new \App\Services\Ai\AiException("The {$spec['field']} came back empty.");
        }

        $request->user()->deductCredits($cost, $usage);
        $draft = $this->saveDraft($request, $kind, $job, $description, $result + $spec['meta']);

        return response()->json($result + ['draft_id' => $draft->id]);
    }

    /** The writing tone chosen in Settings. */
    private function preferredStyle(User $user): string
    {
        return match ($user->ai_tone) {
            'Aggressive' => "\n\nThey like to sound confident and direct about what they bring.",
            'Creative' => "\n\nThey like some personality in their writing.",
            'Concise' => "\n\nThey like it short. Cut anything that isn't needed.",
            default => '',
        };
    }

    private function saveDraft(Request $request, string $kind, ?JobApplication $job, string $description, array $content): Draft
    {
        $firstLine = trim((string) strtok($description, "\n"));

        return $request->user()->drafts()->create([
            'job_application_id' => $job?->id,
            'kind' => $kind,
            'title' => mb_substr($job ? "{$job->title} at {$job->company}" : ($firstLine ?: 'Untitled'), 0, 160),
            'job_description' => $description,
            'content' => $content,
        ]);
    }

    /** The chosen CV, else the default, else the newest one that was read properly. */
    private function cvFor(Request $request): ?UserProfile
    {
        $cvs = $request->user()->cvs()->whereNotNull('parsed_data')->latest()->get();
        if ($request->filled('cv_id')) {
            $chosen = $cvs->firstWhere('id', $request->input('cv_id'));
            if ($chosen) {
                return $chosen;
            }
        }

        return $cvs->firstWhere('is_active', true) ?? $cvs->first(fn (UserProfile $cv) => ! $cv->isTailored()) ?? $cvs->first();
    }

    private function jobFor(Request $request): ?JobApplication
    {
        return $request->filled('job_id')
            ? $request->user()->jobApplications()->where('id', $request->input('job_id'))->firstOrFail()
            : null;
    }

    private function cannotPay(User $user, int $cost): ?JsonResponse
    {
        return $user->hasCredits($cost)
            ? null
            : $this->failure('You don’t have enough credits for this.', 'NOT_ENOUGH_CREDITS', 402, ['required' => $cost, 'available' => $user->credits ?? 0]);
    }

    private function noCv(): JsonResponse
    {
        return $this->failure('Upload your CV on your profile first.', 'NO_CV', 422);
    }
}
