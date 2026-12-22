<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Iquesters\Foundation\Database\SchemaHardening;
use Iquesters\Foundation\Support\Author;

/**
 * No JSON in memberships (team rule: entity tables have normal columns only, a list its own
 * table, fields an organisation adds in metas). memberships.application_data, what the applicant
 * entered, becomes:
 *
 * - columns: applicant_name, applicant_email, applicant_phone (the module knows them), and
 *   terms_version, terms_accepted_at (the terms they agreed to);
 * - membership_metas: the organisation's other questions (directory field id => answer);
 * - membership_school_records: what they completed at the school (a list).
 *
 * Every membership is converted; down() puts the JSON back. convert() is public for tools that
 * bring in another app's memberships.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('membership_metas')) {
            Schema::create('membership_metas', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('ref_parent');
                $table->string('meta_key', 191);
                $table->text('meta_value')->nullable();
                $table->string('status', 16)->default('active');
                $table->unsignedBigInteger('created_by')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();

                $table->unique(['ref_parent', 'meta_key']);
                $table->foreign('ref_parent')->references('id')->on('memberships')->cascadeOnDelete();
            });
        }
        if (! Schema::hasTable('membership_school_records')) {
            Schema::create('membership_school_records', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('membership_id');
                $table->unsignedTinyInteger('position')->default(0);
                // As the applicant gave it (a level key, e.g. icse, or "left").
                $table->string('level', 32)->nullable();
                $table->unsignedSmallInteger('year')->nullable();
                $table->unsignedTinyInteger('class_left')->nullable();
                $table->string('stream', 64)->nullable();
                $table->timestamps();

                $table->unique(['membership_id', 'position']);
                $table->foreign('membership_id')->references('id')->on('memberships')->cascadeOnDelete();
            });
        }
        if (! Schema::hasColumn('memberships', 'application_data')) {
            return;
        }
        SchemaHardening::addColumns('memberships', function (Blueprint $table) {
            $table->string('applicant_name')->nullable()->after('status');
            $table->string('applicant_email')->nullable()->after('applicant_name');
            $table->string('applicant_phone', 40)->nullable()->after('applicant_email');
            // Which version of the organisation's terms they agreed to, and when (UTC).
            $table->string('terms_version', 64)->nullable()->after('applicant_phone');
            $table->timestamp('terms_accepted_at')->nullable()->after('terms_version');
        });
        if (! Schema::hasIndex('memberships', ['organisation_id', 'applicant_name'])) {
            Schema::table('memberships', fn (Blueprint $table) => $table->index(['organisation_id', 'applicant_name']));
        }
        foreach (DB::table('memberships')->whereNotNull('application_data')->orderBy('id')->get(['id', 'application_data']) as $membership) {
            $this->convert($membership);
        }
        Schema::table('memberships', fn (Blueprint $table) => $table->dropColumn('application_data'));
    }

    /** One membership's answers as columns, metas and school records. */
    public function convert(object $membership): void
    {
        $data = json_decode((string) $membership->application_data, true);
        if (! is_array($data)) {
            return;
        }
        $terms = is_array($data['_terms'] ?? null) ? $data['_terms'] : [];
        $at = is_string($terms['accepted_at'] ?? null) ? strtotime($terms['accepted_at']) : false;
        // A whole number the column can hold, else empty.
        $number = fn (mixed $value, int $max) => is_numeric($value) && $value >= 0 && $value <= $max ? (int) $value : null;
        DB::table('memberships')->where('id', $membership->id)->update([
            'applicant_name' => self::text($data['name'] ?? null, 255),
            'applicant_email' => self::text($data['email'] ?? null, 255),
            'applicant_phone' => self::text($data['phone'] ?? null, 40),
            'terms_version' => self::text($terms['version'] ?? null, 64),
            'terms_accepted_at' => $at ? gmdate('Y-m-d H:i:s', $at) : null,
        ]);
        // Again after a stop halfway: its rows once.
        DB::table('membership_school_records')->where('membership_id', $membership->id)->delete();
        DB::table('membership_metas')->where('ref_parent', $membership->id)->delete();
        $now = now();
        foreach (array_values(array_filter((array) ($data['school_records'] ?? []), 'is_array')) as $position => $row) {
            DB::table('membership_school_records')->insert([
                'membership_id' => $membership->id,
                'position' => $position,
                'level' => self::text($row['level'] ?? null, 32),
                'year' => $number($row['year'] ?? null, 65535),
                'class_left' => $number($row['class_left'] ?? null, 255),
                'stream' => self::text($row['stream'] ?? null, 64),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
        $rest = array_diff_key($data, array_flip(['name', 'email', 'phone', '_terms', 'school_records']));
        foreach (Arr::dot($rest) as $key => $value) {
            if ($value === null || $value === [] || is_object($value)) {
                continue;
            }
            DB::table('membership_metas')->insert([
                'ref_parent' => $membership->id,
                'meta_key' => mb_substr((string) $key, 0, 191),
                'meta_value' => is_bool($value) ? ($value ? '1' : '0') : (string) $value,
                'status' => 'active',
                'created_at' => $now,
                'updated_at' => $now,
                ...Author::system(),
            ]);
        }
    }

    private static function text(mixed $value, int $max): ?string
    {
        return is_scalar($value) && trim((string) $value) !== '' ? mb_substr((string) $value, 0, $max) : null;
    }

    /** Can run again after it stopped halfway: the new columns and tables go only when the JSON is complete. */
    public function down(): void
    {
        if (Schema::hasColumn('memberships', 'applicant_name')) {
            $this->rebuildAnswers();
        }
        Schema::dropIfExists('membership_school_records');
        Schema::dropIfExists('membership_metas');
    }

    private function rebuildAnswers(): void
    {
        SchemaHardening::addColumns('memberships', fn (Blueprint $table) => $table->json('application_data')->nullable()->after('status'));
        foreach (DB::table('memberships')->lazyById(500) as $m) {
            $metas = DB::table('membership_metas')->where('ref_parent', $m->id)->where('status', 'active')->pluck('meta_value', 'meta_key')->all();
            $schools = DB::table('membership_school_records')->where('membership_id', $m->id)->orderBy('position')->get()
                ->map(fn ($r) => ['level' => $r->level, 'year' => $r->year === null ? null : (int) $r->year, 'class_left' => $r->class_left === null ? null : (int) $r->class_left, 'stream' => $r->stream])->all();
            $data = array_filter(['name' => $m->applicant_name, 'email' => $m->applicant_email, 'phone' => $m->applicant_phone], fn ($v) => $v !== null)
                + Arr::undot($metas)
                + ($schools ? ['school_records' => $schools] : [])
                + ($m->terms_version !== null ? ['_terms' => ['version' => $m->terms_version, 'accepted_at' => $m->terms_accepted_at ? Carbon::parse($m->terms_accepted_at, 'UTC')->toIso8601String() : null]] : []);
            if ($data !== []) {
                DB::table('memberships')->where('id', $m->id)->update(['application_data' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
            }
        }
        if (Schema::hasIndex('memberships', ['organisation_id', 'applicant_name'])) {
            Schema::table('memberships', fn (Blueprint $table) => $table->dropIndex(['organisation_id', 'applicant_name']));
        }
        Schema::table('memberships', fn (Blueprint $table) => $table->dropColumn(['applicant_name', 'applicant_email', 'applicant_phone', 'terms_version', 'terms_accepted_at']));
    }
};
