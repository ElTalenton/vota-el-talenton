<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('projects', function (Blueprint $table): void {
            $table->id();
            $table->string('slug')->unique();
            $table->string('team_name');
            $table->string('project_name');
            $table->string('island');
            $table->text('summary');
            $table->text('description');
            $table->unsignedSmallInteger('display_order')->unique();
            $table->string('media_state');
            $table->string('logo_path')->nullable();
            $table->string('image_path')->nullable();
            $table->string('video_url')->nullable();
            $table->string('video_title')->nullable();
            $table->boolean('is_fictitious')->default(false);
            $table->boolean('is_published')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('projects');
    }
};
