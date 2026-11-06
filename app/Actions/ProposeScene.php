<?php

namespace App\Actions;

use App\Models\Article;
use App\OpenAi\Responses;

/**
 * Chooses and describes the scene of a トップ画像 (UI "Top image") from an
 * article, its material and the style of the hour; DrawImage draws it.
 */
class ProposeScene
{
    /** Fixed instruction sent after the cached policy; shown on the screen under the prompt. */
    public const INSTRUCTIONS = 'The article below goes out at the hour whose style follows it. Choose the one scene of its top image, following the policy above, fitting the theme of that hour, and describe it in `scene`. Then choose its palette in `palette`: four colours, in the character of that hour\'s palette, and plainly different from each palette last drawn at this hour when they are listed.';

    /** Sent with the scenes the image model's safety system refused for this article. */
    public const AFTER_REFUSAL = 'The image model\'s safety system refused the scenes below. Choose a plainly different scene: stay in the world of the article, but show its setting, its tools or its everyday effect rather than a sensitive subject itself (elections and voting, politics, violence, medical harm, identifiable people).';

    /**
     * Sends the request and returns the answer and usage.
     *
     * @param  array<string, mixed>  $material
     * @param  list<string>  $recentPalettes  the palettes last drawn at this hour
     * @param  list<string>  $refusedScenes  this article's scenes the image model's safety system refused
     * @return array{json: array<string, mixed>, usage: array{input_tokens: ?int, cached_tokens: ?int, cache_write_tokens: ?int, output_tokens: ?int, latency_ms: int}}
     */
    public function __invoke(string $policy, string $model, Article $article, array $material, string $style, array $recentPalettes = [], array $refusedScenes = []): array
    {
        return Responses::send(self::request($policy, $model, $article, $material, $style, $recentPalettes, $refusedScenes));
    }

    /**
     * The request: cached policy, instruction, then article, material parts, style, the recent palettes of the hour and the refused scenes.
     *
     * @param  array<string, mixed>  $material
     * @param  list<string>  $recentPalettes
     * @param  list<string>  $refusedScenes
     * @return array<string, mixed>
     */
    public static function request(string $policy, string $model, Article $article, array $material, string $style, array $recentPalettes = [], array $refusedScenes = []): array
    {
        $recent = $recentPalettes === [] ? '' : "\n\nPalettes last drawn at this hour (choose another):\n- ".implode("\n- ", $recentPalettes);
        $refused = $refusedScenes === [] ? '' : "\n\n".self::AFTER_REFUSAL."\n".Responses::tagged('refused_scenes', '- '.implode("\n- ", $refusedScenes));

        // Only the parts about what becomes possible; not the figures, so no drawing is copied.
        $parts = array_intersect_key($material, array_flip(['angle', 'change', 'after', 'future_society', 'winners']));

        return Responses::request($model, [
            Responses::policy($policy),
            Responses::dataRule(),
            ['role' => 'developer', 'content' => self::INSTRUCTIONS],
            ['role' => 'user', 'content' => "Article:\n\n".Responses::tagged('article', "# {$article->headline}\n\n{$article->body}")."\n\nMaterial (JSON):\n".Responses::tagged('material', json_encode($parts, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR))."\n\nThe style of the hour it goes out at:\n{$style}{$recent}{$refused}"],
        ], 'scene', [
            'type' => 'object',
            'properties' => ['scene' => ['type' => 'string'], 'palette' => ['type' => 'string']],
            'required' => ['scene', 'palette'],
            'additionalProperties' => false,
        ]);
    }
}
