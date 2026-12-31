<?php

namespace App\Services\Cv;

/**
 * Scores a CV against a job's requirements with plain rules, so the same CV and job always get
 * the same number. The front end repeats this sum (app/lib/cv.ts) as people accept edits, so
 * keep the two in step.
 *
 * Each requirement earns:
 *   1.0  said in the job's own words in the summary, a role or a project
 *   0.7  only listed as a skill, or in another section
 *   0.4  shown by the CV but in different words
 *   0    not on the CV
 * "Must have" requirements count three times as much as "nice to have" ones.
 */
class JobMatcher
{
    public const STATED = 'stated';

    public const LISTED = 'listed';

    public const IMPLIED = 'implied';

    public const MISSING = 'missing';

    private const POINTS = [self::STATED => 1.0, self::LISTED => 0.7, self::IMPLIED => 0.4, self::MISSING => 0.0];

    /** @param  list<array<string, mixed>>  $requirements */
    public function score(array $requirements, array $cv): int
    {
        $total = 0;
        $earned = 0.0;
        foreach ($requirements as $requirement) {
            $weight = ($requirement['importance'] ?? 'must') === 'nice' ? 1 : 3;
            $total += $weight;
            $earned += $weight * self::POINTS[$this->status($requirement, $cv)];
        }

        return $total === 0 ? 0 : (int) round($earned / $total * 100);
    }

    /** How well the CV shows one requirement. `evidence` is a quote already checked against the CV. */
    public function status(array $requirement, array $cv): string
    {
        $cv = CvDocument::normalize($cv);
        $terms = $requirement['terms'] ?? [];

        $body = [$cv['summary']];
        foreach ($cv['work_experience'] as $role) {
            $body[] = $role['title'];
            array_push($body, ...$role['bullets']);
        }
        foreach ($cv['projects'] as $project) {
            $body[] = $project['name'].' '.$project['description'];
        }

        if ($this->mentions(implode("\n", $body), $terms)) {
            return self::STATED;
        }
        if ($this->mentions(CvDocument::plainText($cv), $terms)) {
            return self::LISTED;
        }
        if (trim((string) ($requirement['evidence'] ?? '')) !== '') {
            // Experience such as "5+ years" has no keyword to repeat, so proof is enough.
            return ($requirement['type'] ?? 'skill') === 'experience' ? self::STATED : self::IMPLIED;
        }

        return self::MISSING;
    }

    /** @param  list<string>  $terms */
    public function mentions(string $text, array $terms): bool
    {
        foreach ($terms as $term) {
            $pattern = self::pattern((string) $term);
            if ($pattern !== null && preg_match($pattern, $text) === 1) {
                return true;
            }
        }

        return false;
    }

    /** Matches whole words, and treats "Node.js", "NodeJS" and "node js" as the same. */
    private static function pattern(string $term): ?string
    {
        $term = trim($term);
        if ($term === '') {
            return null;
        }
        $pieces = preg_split('/[\s.\-\/]+/u', $term, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($pieces === []) {
            return null;
        }
        $body = implode('[\s.\-\/]*', array_map(fn ($piece) => preg_quote($piece, '/'), $pieces));
        if (str_starts_with($term, '.')) {
            $body = '\.'.$body;
        }
        if (mb_strlen($term) >= 4 && preg_match('/[a-z]$/i', $term)) {
            $body .= 's?';
        }
        // "Go", "R" and "C" are ordinary letters or words in lower case, so match them as written.
        $flags = mb_strlen($term) <= 2 ? 'u' : 'iu';

        return '/(?<![\p{L}\p{N}])'.$body.'(?![\p{L}\p{N}+#])/'.$flags;
    }
}
