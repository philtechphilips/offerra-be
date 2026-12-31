<?php

namespace App\Services\Cv;

/**
 * One CV in one shape. Older CVs were saved in several shapes (a description blob, separate
 * link fields, sections flattened to text), so everything that reads a CV goes through here.
 */
class CvDocument
{
    /**
     * @param  array<string, mixed>|null  $parsed
     * @return array<string, mixed>
     */
    public static function normalize(?array $parsed): array
    {
        $parsed ??= [];

        $experience = [];
        foreach (self::list($parsed['work_experience'] ?? []) as $role) {
            if (! is_array($role)) {
                continue;
            }
            $bullets = isset($role['bullets']) && is_array($role['bullets'])
                ? array_values(array_filter(array_map([self::class, 'text'], $role['bullets'])))
                : self::splitBullets($role['description'] ?? '');
            $entry = [
                'title' => self::text($role['title'] ?? ''),
                'company' => self::text($role['company'] ?? ''),
                'duration' => self::text($role['duration'] ?? ''),
                'location' => self::text($role['location'] ?? ''),
                'bullets' => $bullets,
            ];
            if ($entry['title'] !== '' || $entry['company'] !== '' || $bullets) {
                $experience[] = $entry;
            }
        }

        $projects = [];
        foreach (self::list($parsed['projects'] ?? []) as $project) {
            $entry = is_array($project)
                ? ['name' => self::text($project['name'] ?? $project['title'] ?? ''), 'description' => self::text($project['description'] ?? ''), 'url' => self::text($project['url'] ?? $project['link'] ?? '')]
                : ['name' => self::text($project), 'description' => '', 'url' => ''];
            if ($entry['name'] !== '' || $entry['description'] !== '') {
                $projects[] = $entry;
            }
        }

        $education = [];
        foreach (self::list($parsed['education'] ?? []) as $school) {
            $entry = is_array($school)
                ? ['degree' => self::text($school['degree'] ?? ''), 'institution' => self::text($school['institution'] ?? $school['school'] ?? ''), 'year' => self::text($school['year'] ?? $school['duration'] ?? ''), 'gpa' => self::text($school['gpa'] ?? '')]
                : ['degree' => self::text($school), 'institution' => '', 'year' => '', 'gpa' => ''];
            if ($entry['degree'] !== '' || $entry['institution'] !== '') {
                $education[] = $entry;
            }
        }

        $sections = [];
        foreach (self::list($parsed['custom_sections'] ?? []) as $section) {
            if (is_array($section) && (self::text($section['title'] ?? '') !== '' || self::text($section['content'] ?? '') !== '')) {
                $sections[] = ['title' => self::text($section['title'] ?? ''), 'content' => trim((string) (is_scalar($section['content'] ?? '') ? $section['content'] : ''))];
            }
        }

        return [
            'full_name' => self::text($parsed['full_name'] ?? ''),
            'email' => self::text($parsed['email'] ?? ''),
            'phone' => self::text($parsed['phone'] ?? ''),
            'location' => self::text($parsed['location'] ?? ''),
            'current_title' => self::text($parsed['current_title'] ?? ''),
            'summary' => self::text($parsed['summary'] ?? ''),
            'links' => self::links($parsed),
            'skills' => self::strings($parsed['skills'] ?? []),
            'work_experience' => $experience,
            'projects' => $projects,
            'education' => $education,
            'certifications' => self::strings($parsed['certifications'] ?? []),
            'languages' => self::strings($parsed['languages'] ?? []),
            'custom_sections' => $sections,
        ];
    }

    /**
     * The shape stored in user_profiles.parsed_data. Keeps the older `description` and link
     * fields as well, because the extension, public profile and DocSign still read them.
     *
     * @param  array<string, mixed>  $cv
     * @return array<string, mixed>
     */
    public static function toStored(array $cv): array
    {
        $cv = self::normalize($cv);
        $cv['work_experience'] = array_map(
            fn (array $role) => $role + ['description' => implode("\n", $role['bullets'])],
            $cv['work_experience']
        );
        foreach ($cv['links'] as $link) {
            $key = strtolower($link['label']);
            if (in_array($key, ['linkedin', 'github', 'portfolio'], true)) {
                $cv[$key] = $link['value'];
            }
        }

        return $cv;
    }

    /** Every word on the CV, for checking what it does and doesn't say. */
    public static function plainText(array $cv): string
    {
        $cv = self::normalize($cv);
        $parts = [$cv['current_title'], $cv['summary'], implode(', ', $cv['skills'])];
        foreach ($cv['work_experience'] as $role) {
            $parts[] = implode(' ', [$role['title'], $role['company'], $role['duration']]);
            array_push($parts, ...$role['bullets']);
        }
        foreach ($cv['projects'] as $project) {
            $parts[] = implode(' ', $project);
        }
        foreach ($cv['education'] as $school) {
            $parts[] = implode(' ', $school);
        }
        array_push($parts, implode(', ', $cv['certifications']), implode(', ', $cv['languages']));
        foreach ($cv['custom_sections'] as $section) {
            $parts[] = $section['title'].' '.$section['content'];
        }

        return trim(implode("\n", array_filter($parts)));
    }

    /**
     * Break a role's description into bullets. PDFs often lose their line breaks, which leaves
     * one long paragraph; that is split into sentences so each point can be edited on its own.
     *
     * @return list<string>
     */
    public static function splitBullets(mixed $description): array
    {
        if (is_array($description)) {
            $lines = array_map([self::class, 'text'], $description);
        } else {
            $text = trim((string) (is_scalar($description) ? $description : ''));
            $lines = preg_split('/\R+|\s*[•●▪◦‣]\s*/u', $text) ?: [];
        }

        $bullets = [];
        foreach ($lines as $line) {
            $line = self::text(preg_replace('/^\s*(?:[-–—*+]|\d+[.)])\s+/u', '', $line));
            if ($line === '') {
                continue;
            }
            if (mb_strlen($line) > 220 || count($lines) === 1) {
                array_push($bullets, ...self::sentences($line));
            } else {
                $bullets[] = $line;
            }
        }

        return $bullets;
    }

    /** @return list<string> */
    private static function sentences(string $text): array
    {
        // End of sentence: . ! or ? then a space and a capital. Not after "e.g.", "Node.js" or initials.
        $parts = preg_split('/(?<!\be\.g\.)(?<!\bi\.e\.)(?<!\betc\.)(?<!\b[A-Z]\.)(?<=[.!?])\s+(?=[A-Z])/u', $text) ?: [$text];

        return array_values(array_filter(array_map([self::class, 'text'], $parts)));
    }

    /** @return list<array{label: string, value: string}> */
    private static function links(array $parsed): array
    {
        $links = [];
        $add = function (string $label, mixed $value) use (&$links) {
            $value = self::text($value);
            if ($value === '') {
                return;
            }
            foreach ($links as $link) {
                if (strcasecmp($link['value'], $value) === 0) {
                    return;
                }
            }
            $links[] = ['label' => $label !== '' ? $label : 'Link', 'value' => $value];
        };

        foreach (self::list($parsed['links'] ?? []) as $link) {
            is_array($link) ? $add(self::text($link['label'] ?? ''), $link['value'] ?? $link['url'] ?? '') : $add('', $link);
        }
        $add('LinkedIn', $parsed['linkedin'] ?? $parsed['linkedin_url'] ?? '');
        $add('GitHub', $parsed['github'] ?? $parsed['github_url'] ?? '');
        $add('Portfolio', $parsed['portfolio'] ?? $parsed['portfolio_url'] ?? $parsed['website'] ?? '');

        return $links;
    }

    /** @return list<string> */
    private static function strings(mixed $value): array
    {
        if (is_string($value)) {
            $value = preg_split('/[,;\n]+/', $value) ?: [];
        }
        $seen = [];
        foreach (self::list($value) as $item) {
            $text = self::text(is_array($item) ? ($item['name'] ?? $item['title'] ?? implode(' ', array_filter($item, 'is_scalar'))) : $item);
            if ($text !== '') {
                $seen[mb_strtolower($text)] ??= $text;
            }
        }

        return array_values($seen);
    }

    private static function list(mixed $value): array
    {
        return is_array($value) ? array_values($value) : [];
    }

    private static function text(mixed $value): string
    {
        if (! is_scalar($value)) {
            return '';
        }

        return trim((string) preg_replace('/\s+/u', ' ', (string) $value));
    }
}
