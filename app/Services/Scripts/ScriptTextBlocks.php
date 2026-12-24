<?php

namespace App\Services\Scripts;

use App\Models\Script;

/**
 * Splits the text of a script into its parts: intro, one block per story and outro.
 */
class ScriptTextBlocks
{
    /**
     * @return array<int, array{type: string, title: string, headline: string|null, content: string}>
     */
    public function for(Script $script): array
    {
        $blocks = [];

        if (filled($script->intro)) {
            $blocks[] = ['type' => 'intro', 'title' => 'Intro', 'headline' => null, 'content' => trim($script->intro)];
        }

        $chunks = preg_split('/\R\s*\R/u', trim((string) $script->body)) ?: [];

        // Generated scripts mark each story with a "[Headline]" line; blocks without one continue the story above.
        $bodyBlocks = [];
        foreach (array_filter(array_map('trim', $chunks)) as $chunk) {
            if (preg_match('/^\[([^\]\r\n]+)\]\s*\R(.+)$/su', $chunk, $matches)) {
                $bodyBlocks[] = ['type' => 'news_item', 'title' => trim($matches[1]), 'headline' => trim($matches[1]), 'content' => trim($matches[2])];

                continue;
            }

            $last = array_key_last($bodyBlocks);
            if ($last !== null && $bodyBlocks[$last]['headline'] !== null) {
                $bodyBlocks[$last]['content'] .= "\n\n".$chunk;

                continue;
            }

            $bodyBlocks[] = ['type' => 'script_block', 'title' => 'Body Block '.(count($bodyBlocks) + 1), 'headline' => null, 'content' => $chunk];
        }

        $blocks = array_merge($blocks, $bodyBlocks);

        if (filled($script->outro)) {
            $blocks[] = ['type' => 'outro', 'title' => 'Outro', 'headline' => null, 'content' => trim($script->outro)];
        }

        return $blocks;
    }

    /**
     * What a voice should read: the same text without the "[Headline]" lines, which are labels.
     */
    public function spokenText(Script $script): string
    {
        return collect($this->for($script))->pluck('content')->implode("\n\n");
    }
}
