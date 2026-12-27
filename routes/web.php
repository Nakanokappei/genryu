<?php

use App\Actions\FetchFavicon;
use App\Enums\Language;
use App\Http\Controllers\MediaController;
use App\Models\Article;
use App\Models\ArticleImage;
use App\Models\Document;
use App\Models\SemanticFilterExample;
use App\Models\Source;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

// The site opens on the media site.
Route::redirect('/', '/media')->name('home');

// メディアサイト (UI "Media site"), open to anyone.
Route::prefix('media')->name('media.')->group(function () {
    Route::get('/', [MediaController::class, 'index'])->name('index');
    Route::get('images/{article}', [MediaController::class, 'image'])->name('image');
    Route::get('{language}', [MediaController::class, 'index'])->whereIn('language', Language::codes())->name('language');
    Route::get('{language}/articles/{article}', [MediaController::class, 'show'])->whereIn('language', Language::codes())->name('article');
});

Route::middleware(['auth', 'verified'])->group(function () {
    Route::view('dashboard', 'dashboard')->name('dashboard');

    // 編集 (Editorial): the stages that make an article.
    Route::prefix('editorial')->name('editorial.')->group(function () {
        Route::livewire('sources', 'pages::editorial.sources.index')->name('sources.index');
        Route::livewire('sources/{source}', 'pages::editorial.sources.show')->name('sources.show');
        // ベンチマーク: the secondary-source sites the documents are compared with.
        Route::livewire('benchmarks', 'pages::editorial.benchmarks.index')->name('benchmarks.index');
        // The source's favicon from the local disk, always as an image; not found when it has none.
        Route::get('sources/{source}/favicon', function (Source $source) {
            $type = FetchFavicon::SERVED_TYPES[pathinfo((string) $source->favicon_path, PATHINFO_EXTENSION)] ?? null;
            abort_if($type === null || ! Storage::disk('local')->exists((string) $source->favicon_path), 404);

            return Storage::disk('local')->response((string) $source->favicon_path, null, ['Content-Type' => $type, 'Content-Security-Policy' => "default-src 'none'; sandbox"]);
        })->name('sources.favicon');
        Route::livewire('documents', 'pages::editorial.documents.index')->name('documents.index');
        Route::livewire('documents/{document}', 'pages::editorial.documents.show')->name('documents.show');
        // A document's original file (UI "Original") from the local disk.
        Route::get('documents/{document}/original', fn (Document $document) => Storage::disk('local')->download((string) $document->original_path, basename((string) $document->original_path)))->name('documents.original');
        // 意味フィルタ: one side's definitions and examples (like / unlike).
        Route::livewire('semantic-filter/{side}', 'pages::editorial.semantic-filter.show')->whereIn('side', array_keys(SemanticFilterExample::SIDES))->name('semantic-filter.show');
        Route::livewire('materials', 'pages::editorial.materials.index')->name('materials.index');
        Route::livewire('materials/{material}', 'pages::editorial.materials.show')->name('materials.show');
        Route::livewire('articles', 'pages::editorial.articles.index')->name('articles.index');
        Route::livewire('articles/{article}', 'pages::editorial.articles.show')->name('articles.show');
    });

    // 編成 (Production): from written article to publication.
    Route::prefix('production')->name('production.')->group(function () {
        Route::livewire('quality', 'pages::production.quality.index')->name('quality.index');
        Route::livewire('schedule', 'pages::production.schedule.index')->name('schedule.index');
        Route::livewire('images', 'pages::production.images.index')->name('images.index');
        // One drawing of a top image from the local disk.
        Route::get('images/{image}/file', fn (ArticleImage $image) => Storage::disk('local')->response((string) $image->path))->name('images.file');
        Route::livewire('articles', 'pages::production.articles.index')->name('articles.index');
    });

    // 監督 (Supervision): a person looking over the stages after the fact.
    Route::prefix('supervision')->name('supervision.')->group(function () {
        Route::livewire('spot-checks', 'pages::supervision.spot-checks.index')->name('spot-checks.index');
        Route::livewire('security-audits', 'pages::supervision.security-audits.index')->name('security-audits.index');
    });
});

require __DIR__.'/settings.php';
