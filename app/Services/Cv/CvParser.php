<?php

namespace App\Services\Cv;

use App\Services\Ai\AiChatService;

/** Turns raw CV text into a structured CV, copying the person's own words. */
class CvParser
{
    /** Enough for a long CV of five or six pages. */
    private const MAX_CHARS = 24000;

    public function __construct(private AiChatService $ai) {}

    /** @return array<string, mixed> */
    public function parse(string $text): array
    {
        $text = mb_substr($text, 0, self::MAX_CHARS);

        $data = $this->ai->json([
            [
                'role' => 'system',
                'content' => 'You turn CV text into structured JSON. Copy the wording exactly: never summarise, improve, merge or drop anything. '
                    .'Put each responsibility or achievement in its own bullet. If the text lost its line breaks, split it where one point ends and the next begins. '
                    .'Leave a field empty when the CV does not say.',
            ],
            [
                'role' => 'user',
                'content' => "CV text:\n\n{$text}\n\nReply with JSON in exactly this shape:\n".json_encode([
                    'full_name' => '', 'email' => '', 'phone' => '', 'location' => '',
                    'current_title' => '', 'summary' => '',
                    'linkedin' => '', 'github' => '', 'portfolio' => '',
                    'skills' => ['one skill per item'],
                    'work_experience' => [['title' => '', 'company' => '', 'location' => '', 'duration' => '', 'bullets' => ['one point per item']]],
                    'projects' => [['name' => '', 'description' => '', 'url' => '']],
                    'education' => [['degree' => '', 'institution' => '', 'year' => '', 'gpa' => '']],
                    'certifications' => [], 'languages' => [],
                    'custom_sections' => [['title' => 'any other section', 'content' => '']],
                ], JSON_PRETTY_PRINT),
            ],
        ], 75);

        return CvDocument::toStored($data);
    }
}
