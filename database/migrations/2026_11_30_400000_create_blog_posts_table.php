<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The public blog at /blog. Written by superadmins in /admin, or through the
 * admin MCP server. A post is a draft while `published_at` is null, and is
 * scheduled while `published_at` is in the future.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('blog_posts', function (Blueprint $table) {
            $table->id();
            $table->string('title', 200);
            $table->string('slug', 200)->unique();
            // One or two sentences for the list and for sharing.
            $table->string('excerpt', 500)->nullable();
            // Markdown. Raw HTML in it is never printed.
            $table->longText('body');
            // A path on the `media` disk, served by the blog.image route.
            $table->string('cover_image', 255)->nullable();
            $table->string('cover_alt', 255)->nullable();
            $table->json('tags')->nullable();
            $table->string('seo_title', 120)->nullable();
            $table->string('seo_description', 320)->nullable();
            $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();

            $table->index('published_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('blog_posts');
    }
};
