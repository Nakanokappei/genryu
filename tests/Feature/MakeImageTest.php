<?php

use App\Actions\DrawImage;
use App\Actions\ProposeScene;
use App\Jobs\MakeImage;
use App\Models\Article;
use App\Models\ArticleImage;
use App\Models\EditorialPolicy;
use App\Models\ImageStyle;
use App\Models\Prompt;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

const IMAGE_POLICY = "記事の未来の場面を1つ選ぶ。\n";

beforeEach(function () {
    // Placeholder styles: the real ones are prompts, kept in the database, never in the repository.
    foreach (ImageStyle::DEFAULTS as $band => $settings) {
        ImageStyle::query()->create(['band' => $band, ...$settings, 'style' => "Style of {$band} (test)."]);
    }
    Http::preventStrayRequests();
    Queue::fake();
    Storage::fake('local');
    config(['services.openai.key' => 'test-key', 'services.openai.prices' => ['gpt-5.6-luna' => ['input' => 1, 'cached' => 0.1, 'output' => 2]]]);
    EditorialPolicy::query()->create(['layer' => 'image', 'body' => IMAGE_POLICY, 'model' => 'gpt-5.6-luna', 'image_model' => 'gpt-image-2.5-flare']);
    $this->actingAs(User::factory()->create());
});

/** A written Japanese original going out at 12:00 Tokyo time on 2026-09-24. */
function scheduledArticle(): Article
{
    return Article::factory()->create(['language' => 'ja', 'headline' => '工業炉の炎はアンモニアでも燃える', 'scheduled_at' => '2026-09-24 03:00:00']);
}

function makeImage(Article $article): ArticleImage
{
    $image = MakeImage::queueFor($article);
    (new MakeImage($image))->handle(app(ProposeScene::class), app(DrawImage::class));

    return $image->refresh();
}

// The day is cut into bands; a time falls in the last band to have started, and before the first one in the band that ran past midnight.
it('finds the band of a time of day', function () {
    expect(ImageStyle::bandFor('07:00'))->toBe('before_work')
        ->and(ImageStyle::bandFor('09:00'))->toBe('before_lunch')
        ->and(ImageStyle::bandFor('12:30'))->toBe('lunch_break')
        ->and(ImageStyle::bandFor('13:00'))->toBe('afternoon')
        ->and(ImageStyle::bandFor('16:59'))->toBe('before_closing')
        ->and(ImageStyle::bandFor('18:00'))->toBe('after_work')
        ->and(ImageStyle::bandFor('23:00'))->toBe('late_night')
        ->and(ImageStyle::bandFor('03:00'))->toBe('late_night');
});

// The writer chooses the scene fitting the hour, the image model draws it in that hour's style, and the article carries the image and the time it was made for.
it('draws the top image of a scheduled article in the style of its hour', function () {
    Http::fake([
        'api.openai.com/v1/responses' => Http::response([
            'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => json_encode(['scene' => 'A family eats lunch beside a quiet chemical plant.'])]]]],
            'usage' => ['input_tokens' => 2000, 'output_tokens' => 100],
        ]),
        'api.openai.com/v1/images/generations' => Http::response(['data' => [['b64_json' => base64_encode('JPEG')]], 'usage' => ['input_tokens' => 300, 'output_tokens' => 1500]]),
    ]);
    $article = scheduledArticle();
    $article->material->update(['parts' => ['future_society' => ['千葉のコンビナートがアンモニアで動く'], 'figures' => [['url' => 'https://example.jp/fig1.jpg']]]]);

    $image = makeImage($article);

    expect($image->status)->toBe('made')
        ->and($image->time)->toBe('12:00')
        ->and($image->band)->toBe('lunch_break')
        ->and($image->scene)->toBe('A family eats lunch beside a quiet chemical plant.')
        ->and($image->image_prompt)->toContain('Style of lunch_break (test).')->toContain(DrawImage::NEVER)
        ->and($image->estimated_total_cost)->toBeGreaterThan(0.0);
    Storage::disk('local')->assertExists($image->path);
    expect($article->refresh())->toMatchArray(['image_path' => $image->path, 'image_time' => '12:00'])
        ->and($article->publicationStatus())->toBe('scheduled');

    // The writer is told the hour's style and given what could change, never the source's figures.
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/responses')
        && $request['input'][0]['content'][0]['text'] === IMAGE_POLICY
        && str_contains($request['input'][3]['content'], 'Style of lunch_break (test).')
        && str_contains($request['input'][3]['content'], '千葉のコンビナート')
        && ! str_contains($request['input'][3]['content'], 'fig1.jpg'));
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/images/generations')
        && $request['model'] === 'gpt-image-2.5-flare' && $request['size'] === DrawImage::SIZE);

    // Moved to another hour, it needs another image.
    $article->update(['scheduled_at' => '2026-09-24 09:00:00']);
    expect($article->publicationStatus())->toBe('imaging');
});

it('fails without a scene, and draws only a scheduled original', function () {
    Http::fake(['api.openai.com/*' => Http::response(['output' => []])]);

    expect(makeImage(scheduledArticle())->status)->toBe('failed');

    $unscheduled = Article::factory()->create(['scheduled_at' => null]);
    expect(makeImage($unscheduled)->status)->toBe('failed')->and($unscheduled->refresh()->image_path)->toBeNull();
});

/** A scene answer followed by the given image answers, in order. */
function fakeDrawings(mixed ...$drawings): void
{
    Http::fake([
        'api.openai.com/v1/responses' => Http::response([
            'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => json_encode(['scene' => 'Hands drop a ballot into a box.', 'palette' => 'plum, sage, sand and charcoal'])]]]],
            'usage' => ['input_tokens' => 2000, 'output_tokens' => 100],
        ]),
        'api.openai.com/v1/images/generations' => Http::sequence($drawings),
    ]);
}

/** The image model's answer when its safety system refuses a prompt. */
function refusedDrawing(): mixed
{
    return Http::response(['error' => ['message' => 'Your request was rejected by the safety system.', 'code' => 'moderation_blocked']], 400);
}

// A refused scene is kept, another drawing is queued, and the next scene is written knowing what was refused.
it('writes another scene when the safety system refuses one', function () {
    fakeDrawings(refusedDrawing(), Http::response(['data' => [['b64_json' => base64_encode('JPEG')]], 'usage' => ['input_tokens' => 300, 'output_tokens' => 1500]]));
    $article = scheduledArticle();

    $refused = makeImage($article);

    expect($refused->status)->toBe('refused')
        ->and($refused->scene)->toBe('Hands drop a ballot into a box.')
        ->and($refused->image_prompt)->toContain('Hands drop a ballot into a box.')
        ->and($refused->status_message)->toBe(__('The safety system of the image model refused this scene.'));
    Queue::assertPushed(MakeImage::class, 2);
    expect($article->images()->where('status', 'making')->count())->toBe(1);

    $retry = $article->images()->where('status', 'making')->sole();
    (new MakeImage($retry))->handle(app(ProposeScene::class), app(DrawImage::class));

    expect($retry->refresh()->status)->toBe('made')->and($article->refresh()->image_path)->toBe($retry->path);
    Queue::assertPushed(MakeImage::class, 2);
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/responses')
        && str_contains($request['input'][3]['content'], 'refused')
        && str_contains($request['input'][3]['content'], 'Hands drop a ballot into a box.'));
});

// The third refusal of an article ends the retries; a later day or a person may still try.
it('stops writing scenes after three refusals', function () {
    fakeDrawings(refusedDrawing(), refusedDrawing(), refusedDrawing());
    $article = scheduledArticle();

    makeImage($article);
    foreach ([2, 3] as $attempt) {
        $next = $article->images()->where('status', 'making')->sole();
        (new MakeImage($next))->handle(app(ProposeScene::class), app(DrawImage::class));
    }

    expect($article->images()->where('status', 'refused')->count())->toBe(3)
        ->and($article->images()->where('status', 'making')->count())->toBe(0)
        ->and($article->refresh()->image_path)->toBeNull();
    Queue::assertPushed(MakeImage::class, 3);
});

// An outage is not the scene's fault: the same scene is drawn later, without a second call to the writer.
it('waits out an outage of the API and draws the same scene', function (mixed $outage) {
    fakeDrawings($outage(), Http::response(['data' => [['b64_json' => base64_encode('JPEG')]], 'usage' => ['input_tokens' => 300, 'output_tokens' => 1500]]));
    $article = scheduledArticle();

    $image = makeImage($article);

    expect($image->status)->toBe('making')->and($image->status_message)->toContain('1 分後');
    Queue::assertPushed(MakeImage::class, fn (MakeImage $job): bool => $job->outages === 1 && $job->image->is($image) && $job->delay !== null);

    (new MakeImage($image, 1))->handle(app(ProposeScene::class), app(DrawImage::class));

    expect($image->refresh()->status)->toBe('made')
        ->and($image->estimated_total_cost)->toBeGreaterThan(0.0)
        ->and($article->images()->count())->toBe(1)
        ->and($article->refresh()->image_path)->toBe($image->path);
    Http::assertSentCount(3); // the scene once, the drawing twice
})->with([
    'server error' => fn () => fn () => Http::response(['error' => ['message' => 'Server error.']], 503),
    'rate limit' => fn () => fn () => Http::response(['error' => ['message' => 'Slow down.', 'code' => 'rate_limit_exceeded']], 429),
    'no answer' => fn () => fn () => Http::failedConnection(),
]);

it('fails the drawing when the outage outlasts the waits', function () {
    fakeDrawings(Http::response([], 500));
    $image = MakeImage::queueFor(scheduledArticle());

    (new MakeImage($image, count(MakeImage::OUTAGE_WAITS_MINUTES)))->handle(app(ProposeScene::class), app(DrawImage::class));

    expect($image->refresh()->status)->toBe('failed')->and($image->status_message)->toContain('6 回');
    Queue::assertPushed(MakeImage::class, 1);
});

// An empty account answers 429 too, but waiting does not fill it.
it('does not wait when the account has no credit left', function () {
    fakeDrawings(Http::response(['error' => ['message' => 'No quota.', 'code' => 'insufficient_quota']], 429));

    expect(makeImage(scheduledArticle())->status)->toBe('failed');
    Queue::assertPushed(MakeImage::class, 1);
});

// A job the worker killed left its drawing 作成中 for ever, and the daily run passes those over.
it('tries again when the worker ended the job, unless the drawing was settled', function () {
    $image = MakeImage::queueFor(scheduledArticle());

    (new MakeImage($image))->failed(new RuntimeException('MakeImage has timed out.'));
    expect($image->refresh()->status)->toBe('making');
    Queue::assertPushed(MakeImage::class, 2);

    $image->update(['status' => 'made']);
    (new MakeImage($image))->failed(new RuntimeException('MakeImage has timed out.'));
    Queue::assertPushed(MakeImage::class, 2);
});

// Any other error of the image model is a failure: the scene stays on the row, and nothing is queued again.
it('keeps the scene of a drawing that failed otherwise, without trying again', function () {
    fakeDrawings(Http::response(['error' => ['message' => 'Invalid size.', 'code' => 'invalid_value']], 400));

    $image = makeImage(scheduledArticle());

    expect($image->status)->toBe('failed')->and($image->scene)->toBe('Hands drop a ballot into a box.');
    Queue::assertPushed(MakeImage::class, 1);
});

// The policy, both models and the styles of the bands live on the images screen; the button draws what has no image for its hour.
it('keeps the image settings on the images screen and queues the drawings', function () {
    $waiting = scheduledArticle();
    $drawn = scheduledArticle();
    $drawn->update(['image_path' => 'images/x.jpg', 'image_time' => '12:00']);

    Livewire::test('pages::production.images.index')
        ->set('imageModel', 'gpt-image-2.5-sunburst')
        ->set('bands.lunch_break.style', 'Watercolour, pastel.')
        ->call('savePolicy')->assertHasNoErrors()
        ->call('make');

    expect(EditorialPolicy::imageModel())->toBe('gpt-image-2.5-sunburst')
        ->and(ImageStyle::bands()['lunch_break']['style'])->toBe('Watercolour, pastel.');
    Queue::assertPushed(MakeImage::class, 1);
    expect($waiting->images()->sole()->band)->toBe('lunch_break');

    Livewire::test('pages::production.images.index')->set('bands.late_night.starts_at', '12:00')->call('savePolicy')->assertHasErrors(['bands.late_night.starts_at']);

    $this->get(route('production.images.index'))->assertSee('時間帯ごとの絵柄')->assertSee('お昼休み中')->assertSee('作成中');
});

// The palette changes from picture to picture: the writer sees the palettes last drawn at this hour, picks another, and the image model is told it.
it('picks a palette other than the ones last drawn at the same hour', function () {
    Http::fake([
        'api.openai.com/v1/responses' => Http::response([
            'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => json_encode(['scene' => 'A quiet control room.', 'palette' => 'plum, sage, sand and charcoal'])]]]],
            'usage' => ['input_tokens' => 2000, 'output_tokens' => 100],
        ]),
        'api.openai.com/v1/images/generations' => Http::response(['data' => [['b64_json' => base64_encode('JPEG')]], 'usage' => ['input_tokens' => 300, 'output_tokens' => 1500]]),
    ]);
    $earlier = scheduledArticle();
    $drawing = ['prompt_id' => Prompt::current('image', IMAGE_POLICY)->id, 'scene_model' => 'gpt-5.6-luna', 'image_model' => 'gpt-image-2.5-flare', 'time' => '12:00', 'status' => 'made'];
    $earlier->images()->create([...$drawing, 'band' => 'lunch_break', 'palette' => 'navy, teal, mustard and warm grey']);
    $earlier->images()->create([...$drawing, 'band' => 'before_work', 'palette' => 'cobalt, chartreuse, coral and pink']);

    $image = makeImage(scheduledArticle());

    expect($image->palette)->toBe('plum, sage, sand and charcoal')
        ->and($image->image_prompt)->toContain('Palette of this picture: plum, sage, sand and charcoal.');
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/responses')
        && str_contains($request['input'][3]['content'], 'navy, teal, mustard and warm grey')
        && ! str_contains($request['input'][3]['content'], 'cobalt, chartreuse')
        && $request['text']['format']['schema']['required'] === ['scene', 'palette']);
});
