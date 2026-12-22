<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Iquesters\Community\Support\CommunityForms;
use Iquesters\Foundation\Support\Author;
use Iquesters\Foundation\Support\Uid;
use Iquesters\Organisation\Models\Organisation;

/**
 * The forms of one organisation are built when they are opened (CommunityForms::live()): the
 * copies saved for every organisation go. They hold nothing of their own; down() builds and
 * saves them again, with new uids (they are named by their slug, never by uid).
 */
return new class extends Migration
{
    /** A slug's end: an organisation's uid (UUID, or the ULID it had before). */
    private const UID = '(?:[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}|[0-9a-z]{26})';

    public function up(): void
    {
        if (! Schema::hasTable('form_schemas')) {
            return;
        }
        foreach (array_keys(CommunityForms::live()) as $prefix) {
            $copies = DB::table('form_schemas')->where('slug', 'like', $prefix.'%')->pluck('slug', 'id')
                ->filter(fn ($slug) => preg_match('/^'.preg_quote($prefix, '/').self::UID.'$/i', (string) $slug));
            foreach ($copies->keys()->chunk(200) as $ids) {
                DB::table('form_schemas')->whereIn('id', $ids->all())->delete();
            }
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('form_schemas') || ! Schema::hasTable('organisations')) {
            return;
        }
        Organisation::query()->where('status', 'active')->lazyById(50)->each(function (Organisation $organisation) {
            foreach (CommunityForms::live() as $prefix => [$name, $build]) {
                $slug = $prefix.strtolower($organisation->uid);
                if (DB::table('form_schemas')->where('slug', $slug)->exists() || ! ($schema = $build($organisation))) {
                    continue;
                }
                DB::table('form_schemas')->insert([
                    ...Author::system(),
                    'uid' => Uid::make(),
                    'slug' => $slug,
                    'name' => $name.': '.Str::limit($organisation->name, 80),
                    'description' => "Community module form ({$slug}); community:seed rebuilds it",
                    'schema' => json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'status' => 'active',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        });
    }
};
