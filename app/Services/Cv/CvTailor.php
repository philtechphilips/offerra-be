<?php

namespace App\Services\Cv;

use App\Services\Ai\AiChatService;
use App\Services\Ai\AiException;

/**
 * Suggests edits that fit a CV to one job. It never rewrites the CV itself: it returns a list
 * of changes to single lines, and the person decides on each one.
 *
 * The AI proposes; this class checks. Anything the CV can't back up (a skill it never mentions,
 * a number that isn't there) is marked so it is off by default and explained to the person.
 */
class CvTailor
{
    private const MAX_JOB_CHARS = 16000;

    private const MAX_REQUIREMENTS = 16;

    private const MAX_EDITS = 14;

    public function __construct(private AiChatService $ai, private JobMatcher $matcher) {}

    /** @return array<string, mixed> */
    public function tailor(array $parsedCv, string $jobDescription, ?string $jobLabel = null): array
    {
        $cv = CvDocument::normalize($parsedCv);
        $lines = $this->lines($cv);

        $answer = $this->ai->json($this->prompt($cv, $lines, mb_substr($jobDescription, 0, self::MAX_JOB_CHARS), $jobLabel), 75);

        $source = CvDocument::plainText($cv);
        $requirements = $this->requirements($answer['requirements'] ?? [], $source);
        if ($requirements === []) {
            throw new AiException('No requirements were found in the job description.');
        }

        $status = [];
        foreach ($requirements as $i => $requirement) {
            $requirements[$i]['status'] = $status[$requirement['id']] = $this->matcher->status($requirement, $cv);
        }

        $edits = $this->edits($answer['edits'] ?? [], $lines, $requirements, $source);
        $skills = $this->skills($answer['skills_to_add'] ?? [], $cv, $requirements);
        $after = self::apply($cv, array_filter($edits, fn ($edit) => $edit['check'] === null), $skills);

        return [
            'job' => [
                'title' => $this->short($answer['job']['title'] ?? ''),
                'company' => $this->short($answer['job']['company'] ?? ''),
            ],
            'source' => $cv,
            'requirements' => $requirements,
            'edits' => $edits,
            'skills_to_add' => $skills,
            'gaps' => $this->gaps($answer['gaps'] ?? [], $requirements),
            'score' => [
                'before' => $this->matcher->score($requirements, $cv),
                'after' => $this->matcher->score($requirements, $after),
            ],
        ];
    }

    /**
     * How well a CV fits a job, without suggesting edits. Same requirements and same sum as
     * tailor(), so the extension and the app show the same kind of number.
     *
     * @return array{score: int, requirements: list<array<string, mixed>>, strengths: list<string>, gaps: list<string>, tip: string}
     */
    public function assess(array $parsedCv, string $jobDescription, ?string $jobLabel = null): array
    {
        $cv = CvDocument::normalize($parsedCv);
        $source = CvDocument::plainText($cv);
        $shape = json_encode([
            'requirements' => [[
                'label' => 'Kubernetes in production', 'type' => 'skill | experience', 'importance' => 'must | nice',
                'terms' => ['Kubernetes', 'K8s'], 'evidence' => 'exact words copied from the CV that show this, or empty',
            ]],
            'tip' => 'one specific, honest thing to do before applying',
        ], JSON_PRETTY_PRINT);

        $answer = $this->ai->json([
            [
                'role' => 'system',
                'content' => 'You read a job post and a CV. List the 8 to 14 things the job really asks for, most important first. '
                    .'Use type "skill" for a tool, technology or method and "experience" for years, seniority, a degree or a kind of work. '
                    .'"terms" are the exact words a recruiter or tracking system would search for. "evidence" must be copied word for word from the CV, or left empty when the CV does not show it. Reply with JSON only.',
            ],
            [
                'role' => 'user',
                'content' => 'JOB'.($jobLabel ? " ({$jobLabel})" : '').":\n".mb_substr($jobDescription, 0, self::MAX_JOB_CHARS)."\n\nCV:\n{$source}\n\nReply with JSON in this shape:\n{$shape}",
            ],
        ], 45);

        $requirements = $this->requirements($answer['requirements'] ?? [], $source);
        if ($requirements === []) {
            throw new AiException('No requirements were found in the job description.');
        }
        $strengths = [];
        $gaps = [];
        foreach ($requirements as $i => $requirement) {
            $status = $this->matcher->status($requirement, $cv);
            $requirements[$i]['status'] = $status;
            if ($status === JobMatcher::MISSING) {
                $gaps[] = $requirement['label'];
            } elseif ($status !== JobMatcher::IMPLIED) {
                $strengths[] = $requirement['label'];
            }
        }

        return [
            'score' => $this->matcher->score($requirements, $cv),
            'requirements' => $requirements,
            'strengths' => $strengths,
            'gaps' => $gaps,
            'tip' => $this->short($answer['tip'] ?? '', 260),
        ];
    }

    /**
     * Apply accepted edits and skills to a CV.
     *
     * @param  iterable<array<string, mixed>>  $edits
     * @param  list<string>  $skills
     */
    public static function apply(array $cv, iterable $edits, array $skills = []): array
    {
        $cv = CvDocument::normalize($cv);
        foreach ($edits as $edit) {
            if ($edit['target'] === 'summary') {
                $cv['summary'] = $edit['after'];
            } elseif (preg_match('/^e(\d+)b(\d+)$/', $edit['target'], $m) && isset($cv['work_experience'][(int) $m[1]]['bullets'][(int) $m[2]])) {
                $cv['work_experience'][(int) $m[1]]['bullets'][(int) $m[2]] = $edit['after'];
            } elseif (preg_match('/^p(\d+)$/', $edit['target'], $m) && isset($cv['projects'][(int) $m[1]])) {
                $cv['projects'][(int) $m[1]]['description'] = $edit['after'];
            }
        }
        $cv['skills'] = CvDocument::normalize(['skills' => [...$cv['skills'], ...$skills]])['skills'];

        return $cv;
    }

    /**
     * Every line that can be edited, by id.
     *
     * @return array<string, array{section: string, label: string, text: string}>
     */
    private function lines(array $cv): array
    {
        $lines = ['summary' => ['section' => 'summary', 'label' => 'Summary', 'text' => $cv['summary']]];
        foreach ($cv['work_experience'] as $i => $role) {
            $label = implode(', ', array_filter([$role['title'], $role['company']]));
            foreach ($role['bullets'] as $j => $bullet) {
                $lines["e{$i}b{$j}"] = ['section' => 'experience', 'label' => $label, 'text' => $bullet];
            }
        }
        foreach ($cv['projects'] as $i => $project) {
            if ($project['description'] !== '') {
                $lines["p{$i}"] = ['section' => 'project', 'label' => $project['name'], 'text' => $project['description']];
            }
        }

        return $lines;
    }

    /** @return list<array{role: string, content: string}> */
    private function prompt(array $cv, array $lines, string $jobDescription, ?string $jobLabel): array
    {
        $numbered = '';
        $lastLabel = null;
        foreach ($lines as $id => $line) {
            if ($line['label'] !== $lastLabel) {
                $numbered .= "\n## {$line['label']}\n";
                $lastLabel = $line['label'];
            }
            $numbered .= "[{$id}] ".($line['text'] !== '' ? $line['text'] : '(empty)')."\n";
        }
        $dates = implode('; ', array_map(fn ($r) => trim("{$r['title']} at {$r['company']}: {$r['duration']}"), $cv['work_experience']));
        $other = array_filter([
            'Skills list: '.implode(', ', $cv['skills']),
            $dates !== '' ? "Dates: {$dates}" : null,
            $cv['education'] ? 'Education: '.implode('; ', array_map(fn ($e) => trim(implode(' ', $e)), $cv['education'])) : null,
            $cv['certifications'] ? 'Certifications: '.implode(', ', $cv['certifications']) : null,
        ]);

        $shape = json_encode([
            'job' => ['title' => '', 'company' => ''],
            'requirements' => [[
                'label' => 'Kubernetes in production',
                'type' => 'skill | experience',
                'importance' => 'must | nice',
                'terms' => ['Kubernetes', 'K8s'],
                'evidence' => 'exact words copied from the CV that show this, or empty',
            ]],
            'edits' => [[
                'target' => 'e0b2',
                'after' => 'the new line',
                'reason' => 'why this helps, in 12 words or fewer',
                'requirements' => ['Kubernetes in production'],
                'question' => 'one question that would get a missing number from the person, or empty',
            ]],
            'skills_to_add' => ['skills the CV already shows in a role or project but does not list'],
            'gaps' => [['requirement' => 'Kafka', 'advice' => 'one honest, practical sentence']],
        ], JSON_PRETTY_PRINT);

        return [
            [
                'role' => 'system',
                'content' => <<<'TXT'
You help someone fit their own CV to one job. You suggest edits to single lines. They will read each one and decide.

The CV must stay true. This matters more than a better match:
- Never add a skill, tool, employer, title, date, result or number that the CV does not already contain.
- If a line would be stronger with a number the CV does not give, leave the number out and ask for it in "question".
- If the job asks for something the CV does not show, put it in "gaps". Do not work it into an edit.
- When the CV shows something in other words, you may use the job's word for it. Copy the proof into "evidence".

Good edits:
- Change only lines where it makes a real difference for this job: at most 12, most useful first. Leave good lines alone.
- Lead with what the person did and what came of it. Keep every fact, tool and number in the original line.
- One or two lines of plain, specific English in the person's own voice. No "spearheaded", "leveraged", "results-driven", "passionate" or similar filler.
- For "summary", write two or three sentences on who they are for this role, using only facts from the CV.

Requirements: the 8 to 14 things the job really asks for, most important first. Use type "skill" for a tool, technology or method, and "experience" for years, seniority, a degree or a kind of work. "terms" are the exact words a recruiter or tracking system would search for. "evidence" must be copied word for word from the CV.

Reply with JSON only.
TXT,
            ],
            [
                'role' => 'user',
                'content' => 'JOB'.($jobLabel ? " ({$jobLabel})" : '').":\n{$jobDescription}\n\nCV, one line per id:\n{$numbered}\n".implode("\n", $other)
                    ."\n\nReply with JSON in this shape:\n{$shape}",
            ],
        ];
    }

    /** @return list<array<string, mixed>> */
    private function requirements(mixed $raw, string $source): array
    {
        $haystack = self::squash($source);
        $requirements = [];
        foreach (is_array($raw) ? $raw : [] as $item) {
            $label = $this->short($item['label'] ?? '');
            if ($label === '' || count($requirements) >= self::MAX_REQUIREMENTS) {
                continue;
            }
            $terms = array_values(array_filter(array_map(fn ($t) => $this->short($t), is_array($item['terms'] ?? null) ? $item['terms'] : [])));
            $quote = trim(is_string($item['evidence'] ?? null) ? $item['evidence'] : '');
            $real = mb_strlen($quote) >= 3 && str_contains($haystack, self::squash($quote));
            $type = ($item['type'] ?? '') === 'experience' ? 'experience' : 'skill';

            $requirements[] = [
                'id' => 'r'.count($requirements),
                'label' => $label,
                'type' => $type,
                'importance' => ($item['importance'] ?? '') === 'nice' ? 'nice' : 'must',
                'terms' => array_slice($type === 'skill' && $terms === [] ? [$label] : $terms, 0, 6),
                'evidence' => $real ? mb_substr($quote, 0, 300) : null,
            ];
        }

        return $requirements;
    }

    /** @return list<array<string, mixed>> */
    private function edits(mixed $raw, array $lines, array $requirements, string $source): array
    {
        $byLabel = [];
        foreach ($requirements as $requirement) {
            $byLabel[mb_strtolower($requirement['label'])] = $requirement['id'];
        }

        $edits = [];
        $used = [];
        foreach (is_array($raw) ? $raw : [] as $item) {
            $target = is_string($item['target'] ?? null) ? trim($item['target'], ' []') : '';
            $after = trim((string) preg_replace('/\s+/u', ' ', is_string($item['after'] ?? null) ? $item['after'] : ''));
            if (! isset($lines[$target]) || isset($used[$target]) || $after === '' || mb_strlen($after) > 900 || count($edits) >= self::MAX_EDITS) {
                continue;
            }
            $before = $lines[$target]['text'];
            if (self::squash($after) === self::squash($before)) {
                continue;
            }
            $used[$target] = true;

            $linked = [];
            foreach (is_array($item['requirements'] ?? null) ? $item['requirements'] : [] as $label) {
                if (is_string($label) && isset($byLabel[mb_strtolower(trim($label))])) {
                    $linked[] = $byLabel[mb_strtolower(trim($label))];
                }
            }
            $question = is_string($item['question'] ?? null) ? trim($item['question']) : '';

            $edits[] = [
                'id' => $target,
                'target' => $target,
                'section' => $lines[$target]['section'],
                'label' => $lines[$target]['label'],
                'before' => $before,
                'after' => $after,
                'reason' => $this->short($item['reason'] ?? '', 160),
                'requirement_ids' => array_values(array_unique($linked)),
                'question' => $question !== '' ? mb_substr($question, 0, 200) : null,
                'check' => $this->unsupported($after, $requirements, $source),
            ];
        }

        return $edits;
    }

    /** What an edited line claims that the CV doesn't, in words for the person; null when it is all backed up. */
    private function unsupported(string $after, array $requirements, string $source): ?string
    {
        $claims = [];
        foreach ($requirements as $requirement) {
            if (($requirement['status'] ?? null) === JobMatcher::MISSING && $this->matcher->mentions($after, $requirement['terms'])) {
                $claims[] = $requirement['label'];
            }
        }
        $numbers = array_values(array_diff(self::numbers($after), self::numbers($source)));

        if ($claims) {
            return 'Your CV doesn’t mention '.implode(' or ', $claims).'. Only use this if it’s true.';
        }
        if ($numbers) {
            return 'Your CV doesn’t give the number '.implode(' or ', $numbers).'. Check it before you use this.';
        }

        return null;
    }

    /** @return list<string> */
    private function skills(mixed $raw, array $cv, array $requirements): array
    {
        $withoutSkills = CvDocument::plainText(['skills' => []] + $cv);
        $listed = implode("\n", $cv['skills']);

        $candidates = array_filter(array_map(fn ($s) => $this->short($s, 60), is_array($raw) ? $raw : []));
        // A requirement the CV proves in other words can go on the list too.
        foreach ($requirements as $requirement) {
            if ($requirement['type'] === 'skill' && in_array($requirement['status'], [JobMatcher::STATED, JobMatcher::IMPLIED], true)) {
                $candidates[] = $requirement['terms'][0];
            }
        }

        $skills = [];
        foreach ($candidates as $skill) {
            $backed = $this->matcher->mentions($withoutSkills, [$skill]) || $this->provenElsewhere($skill, $requirements);
            if ($backed && mb_strlen($skill) <= 40 && ! $this->matcher->mentions($listed, [$skill])) {
                $skills[mb_strtolower($skill)] ??= $skill;
            }
        }

        return array_slice(array_values($skills), 0, 10);
    }

    private function provenElsewhere(string $skill, array $requirements): bool
    {
        foreach ($requirements as $requirement) {
            if ($requirement['evidence'] !== null && in_array(mb_strtolower($skill), array_map('mb_strtolower', $requirement['terms']), true)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<array{requirement: string, importance: string, advice: string}> */
    private function gaps(mixed $raw, array $requirements): array
    {
        $advice = [];
        foreach (is_array($raw) ? $raw : [] as $gap) {
            if (is_array($gap) && is_string($gap['requirement'] ?? null)) {
                $advice[mb_strtolower(trim($gap['requirement']))] = $this->short($gap['advice'] ?? '', 260);
            }
        }

        $gaps = [];
        foreach ($requirements as $requirement) {
            if ($requirement['status'] !== JobMatcher::MISSING) {
                continue;
            }
            $gaps[] = [
                'requirement' => $requirement['label'],
                'importance' => $requirement['importance'],
                'advice' => $advice[mb_strtolower($requirement['label'])]
                    ?? 'Not on your CV. If you’ve done this, add it to the role where you did it.',
            ];
        }

        return $gaps;
    }

    /** @return list<string> */
    private static function numbers(string $text): array
    {
        preg_match_all('/\d[\d,]*(?:\.\d+)?/', $text, $m);

        return array_values(array_unique(array_map(fn ($n) => str_replace(',', '', $n), $m[0])));
    }

    /** Letters and digits only, so quotes match whatever the spacing and punctuation. */
    private static function squash(string $text): string
    {
        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($text));
    }

    private function short(mixed $value, int $max = 120): string
    {
        return is_scalar($value) ? mb_substr(trim((string) preg_replace('/\s+/u', ' ', (string) $value)), 0, $max) : '';
    }
}
