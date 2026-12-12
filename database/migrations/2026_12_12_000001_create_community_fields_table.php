<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An organisation's own membership questions: the fields its kind of community
 * starts with (Support\CommunityCategories) and the ones its admins add. Only
 * organisations that chose a kind of community use them; the others keep the
 * app's directory form. The answers are member record metas (key = meta key).
 * Adds a table only; no data changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('community_fields')) {
            return;
        }
        Schema::create('community_fields', function (Blueprint $table) {
            $table->id();
            $table->string('uid', 36)->unique();
            $table->unsignedBigInteger('organisation_id');
            // The answer's meta key (member_record_metas.meta_key); never changes once made.
            $table->string('key', 64);
            $table->string('label', 120);
            // text, textarea, number, date, email, tel, url, select, radio, checkboxes, yesno
            $table->string('type', 24)->default('text');
            $table->boolean('required')->default(false);
            // select, radio, checkboxes: the choices (a list of strings).
            $table->json('options')->nullable();
            $table->string('help_text', 255)->nullable();
            $table->unsignedSmallInteger('sort')->default(0);
            // active: asked; hidden: kept with its answers, not asked.
            $table->string('status', 16)->default('active');
            // category: came with the kind of community; custom: added by an admin.
            $table->string('source', 16)->default('custom');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();

            $table->unique(['organisation_id', 'key']);
            $table->index(['organisation_id', 'status', 'sort']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('community_fields');
    }
};
