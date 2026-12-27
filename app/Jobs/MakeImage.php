<?php

namespace App\Jobs;

use App\Actions\DrawImage;
use App\Actions\ProposeScene;
use App\Models\Article;
use App\Models\ArticleImage;
use App\Models\EditorialPolicy;
use App\Models\ImageStyle;
use App\Models\Prompt;
use App\OpenAi\Client;
use App\OpenAi\Usage;
use App\Support\ErrorMessage;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * トップ画像 (UI: "Top image", 編成 › 画像): choose a scene from a scheduled
 * original and draw it in the style of its slot's time band. A refused scene
 * is written again; an outage of the API is waited out with the same scene.
 */
class MakeImage implements ShouldQueue
{
    use Queueable;

    /** How many of the latest palettes at the same hour the scene writer must differ from. */
    private const RECENT_PALETTES = 3;

    /** How many refusals of an article's scenes end the automatic attempts. */
    private const MAX_REFUSALS = 3;

    /** Minutes waited before each new try when the API is out of order; after the last the drawing fails. */
    public const OUTAGE_WAITS_MINUTES = [1, 5, 15, 30, 60];

    public int $tries = 1;

    public int $timeout = 600;

    /** @param  int  $outages  how many tries of this drawing the API's outages have ended */
    public function __construct(public ArticleImage $image, public int $outages = 0) {}

    /** Create the drawing (作成中) pinning prompt, both models, time and band, and queue it. */
    public static function queueFor(Article $article): ArticleImage
    {
        $time = (string) $article->scheduledLocal()?->format('H:i');

        $image = $article->images()->create([
            'prompt_id' => Prompt::forLayer('image')->id,
            'scene_model' => EditorialPolicy::modelFor('image'),
            'image_model' => EditorialPolicy::imageModel(),
            'time' => $time,
            'band' => ImageStyle::bandFor($time),
            'status' => 'making',
        ]);

        self::dispatch($image);

        return $image;
    }

    /**
     * Queue an image for every scheduled, unpublished original waiting for one (画像作成中); returns how many.
     */
    public static function queueWaiting(): int
    {
        $articles = Article::query()->originals()->whereNotNull('scheduled_at')->whereNull('published_at')->with('image')->get()
            ->filter(fn (Article $article): bool => $article->publicationStatus() === 'imaging' && $article->image?->status !== 'making');
        $articles->each(fn (Article $article) => self::queueFor($article));

        return $articles->count();
    }

    /**
     * The palettes of the latest pictures drawn at the same hour, newest first.
     *
     * @return list<string>
     */
    private static function recentPalettes(ArticleImage $image): array
    {
        return array_values(ArticleImage::query()->where('band', $image->band)->where('status', 'made')->whereNotNull('palette')->whereKeyNot($image->id)
            ->latest('id')->limit(self::RECENT_PALETTES)->pluck('palette')->map(fn ($palette): string => (string) $palette)->all());
    }

    /**
     * The scenes of this article the image model's safety system refused, oldest first.
     *
     * @return list<string>
     */
    private static function refusedScenes(Article $article): array
    {
        return array_values($article->images()->where('status', 'refused')->whereNotNull('scene')->oldest('id')->pluck('scene')->map(fn ($scene): string => (string) $scene)->all());
    }

    /** Propose the scene, draw it, store it, and give it to the article; an error goes to recover(). */
    public function handle(ProposeScene $propose, DrawImage $draw): void
    {
        $image = $this->image;
        $article = $image->article;

        try {
            // Only a scheduled original.
            if ($article->translated_from_id !== null || $article->body === null || $article->scheduled_at === null) {
                throw new RuntimeException(__('Only a scheduled original article gets a top image.'));
            }

            // A scene kept from a try the API's outage ended is drawn as it is.
            if ($image->image_prompt === null) {
                self::writeScene($propose, $image, $article);
            }

            $drawn = $draw((string) $image->image_model, (string) $image->image_prompt);
            $path = "images/{$article->id}/{$image->id}.jpg";
            Storage::disk('local')->put($path, $drawn['bytes']);

            $image->update([
                'status' => 'made',
                'status_message' => __('Drawn by :model.', ['model' => $image->image_model]),
                'path' => $path,
                'image_input_tokens' => $drawn['usage']['input_tokens'],
                'image_output_tokens' => $drawn['usage']['output_tokens'],
                'latency_ms' => (int) $image->latency_ms + $drawn['usage']['latency_ms'],
                'estimated_total_cost' => self::cost($image, $drawn['usage']),
            ]);

            // The image and the time of day it was made for.
            $article->update(['image_path' => $path, 'image_time' => $image->time]);
        } catch (Throwable $exception) {
            $this->recover($exception);
        }
    }

    /** The worker ended the job (out of time, or killed): the drawing must not stay 作成中 for ever. */
    public function failed(?Throwable $exception): void
    {
        // Already settled by handle().
        if ($this->image->refresh()->status === 'making') {
            $this->waitOutOutage($exception?->getMessage() ?? '');
        }
    }

    /** Try again in the way that fits the error: another scene when refused, the same later in an outage; else fail. */
    private function recover(Throwable $exception): void
    {
        $image = $this->image;

        // Refused by the safety system: write another scene, up to the limit.
        if (DrawImage::isRefusal($exception)) {
            $image->update(['status' => 'refused', 'status_message' => __('The safety system of the image model refused this scene.')]);

            if ($image->article->images()->where('status', 'refused')->count() < self::MAX_REFUSALS) {
                self::queueFor($image->article);
            }

            return;
        }

        // The API is out of order: the scene is not at fault.
        if (Client::isOutage($exception)) {
            $this->waitOutOutage(ErrorMessage::of($exception, 300));

            return;
        }

        $image->update(['status' => 'failed', 'status_message' => ErrorMessage::of($exception)]);
    }

    /** Queue the same drawing again after a wait that grows with each outage; fail it after the last. */
    private function waitOutOutage(string $error): void
    {
        $minutes = self::OUTAGE_WAITS_MINUTES[$this->outages] ?? null;

        // Waited long enough.
        if ($minutes === null) {
            $this->image->update(['status' => 'failed', 'status_message' => __('The API was still out of order after :count tries: :error', ['count' => $this->outages + 1, 'error' => $error])]);

            return;
        }

        $this->image->update(['status_message' => __('The API is out of order; trying again in :minutes minutes: :error', ['minutes' => $minutes, 'error' => $error])]);
        self::dispatch($this->image, $this->outages + 1)->delay(now()->addMinutes($minutes));
    }

    /** Have the scene and palette written and kept, with the image prompt, before anything is drawn. */
    private static function writeScene(ProposeScene $propose, ArticleImage $image, Article $article): void
    {
        $policy = Prompt::textOf($image->prompt, 'image');
        $style = ImageStyle::bands()[$image->band]['style'] ?? '';
        $scene = $propose($policy, (string) $image->scene_model, $article, (array) $article->material?->parts, $style, self::recentPalettes($image), self::refusedScenes($article));
        $sceneText = trim((string) ($scene['json']['scene'] ?? ''));

        // No scene, no drawing.
        if ($sceneText === '') {
            throw new RuntimeException(__('The agent did not return a scene.'));
        }

        $palette = trim((string) ($scene['json']['palette'] ?? ''));

        $image->update([
            'scene' => $sceneText,
            'palette' => $palette !== '' ? $palette : null,
            'image_prompt' => DrawImage::prompt($sceneText, $style, $palette),
            'input_tokens' => $scene['usage']['input_tokens'],
            'output_tokens' => $scene['usage']['output_tokens'],
            'latency_ms' => $scene['usage']['latency_ms'],
            'estimated_total_cost' => Usage::estimatedCost((string) $image->scene_model, $scene['usage'])['estimated_total_cost'],
        ]);
    }

    /**
     * The cost of both calls in USD, the scene's already on the drawing; null when either price is unknown.
     *
     * @param  array{input_tokens: ?int, output_tokens: ?int, latency_ms: int}  $drawn
     */
    private static function cost(ArticleImage $image, array $drawn): ?float
    {
        $writing = $image->estimated_total_cost;
        // By key, not dot path: model ids contain dots.
        $prices = ((array) config('services.openai.image_prices'))[$image->image_model] ?? null;

        // Any price or token count unknown: no cost.
        if ($writing === null || ! is_array($prices) || $drawn['input_tokens'] === null || $drawn['output_tokens'] === null) {
            return null;
        }

        return $writing + ($drawn['input_tokens'] * (float) $prices['input'] + $drawn['output_tokens'] * (float) $prices['output']) / 1_000_000;
    }
}
