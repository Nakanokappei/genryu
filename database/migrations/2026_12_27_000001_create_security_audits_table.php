<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** セキュリティ監査 (UI "Security audit"): one row per run, with the result of every check. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('security_audits', function (Blueprint $table): void {
            $table->id();
            $table->json('checks');
            $table->unsignedInteger('attention_count');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('security_audits');
    }
};
