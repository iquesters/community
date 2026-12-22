<?php

namespace Iquesters\Community\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Iquesters\Community\Tests\TestCase;
use Iquesters\Foundation\Testing\StopsMigrations;

/** The data conversions of 22 Dec run again after they stopped halfway: nothing lost, nothing twice. */
class StoppedMigrationsTest extends TestCase
{
    use StopsMigrations;

    public function test_membership_answers(): void
    {
        $migration = $this->migration('2026_12_22_000001_membership_answers_to_tables');
        $migration->down();
        $answers = ['name' => 'Asha', 'email' => 'asha@example.test', 'phone' => '+919800000001', 'batch' => '1998', 'interests' => ['Music', 'Sports'],
            'school_records' => [['level' => 'icse', 'year' => 1998, 'class_left' => null, 'stream' => 'Science'], ['level' => 'left', 'year' => 1996, 'class_left' => 8, 'stream' => null]],
            '_terms' => ['version' => 'v1', 'accepted_at' => '2026-12-01T10:00:00+05:30']];
        $id = $this->oldRow('memberships', ['application_data' => json_encode($answers)]);
        // What the old JSON could hold and a column can't.
        $odd = $this->oldRow('memberships', ['application_data' => json_encode(['name' => 'Ravi', 'school_records' => [['level' => 'icse', 'year' => 199800, 'class_left' => -1]], '_terms' => ['version' => 'v1', 'accepted_at' => 'yesterday-ish']])]);

        $this->stopAndRunAgain($migration, '/drop.*`application_data`/');
        $row = DB::table('memberships')->where('id', $id)->first();
        $this->assertSame(['Asha', 'v1', '2026-12-01 04:30:00'], [$row->applicant_name, $row->terms_version, (string) $row->terms_accepted_at]);
        $this->assertSame(['batch' => '1998', 'interests.0' => 'Music', 'interests.1' => 'Sports'], DB::table('membership_metas')->where('ref_parent', $id)->orderBy('meta_key')->pluck('meta_value', 'meta_key')->all());
        $this->assertSame(0, DB::table('membership_metas')->whereNull('created_by')->count());
        $this->assertSame(2, DB::table('membership_school_records')->where('membership_id', $id)->count());
        $this->assertNull(DB::table('memberships')->where('id', $odd)->value('terms_accepted_at'));
        $school = DB::table('membership_school_records')->where('membership_id', $odd)->first();
        $this->assertSame([null, null], [$school->year, $school->class_left]);

        $this->stopAndRunAgain($migration, '/^update `memberships`/', 'down');
        $answers['_terms']['accepted_at'] = '2026-12-01T04:30:00+00:00';
        $this->assertEquals($answers, json_decode(DB::table('memberships')->where('id', $id)->value('application_data'), true));
        $migration->up();
    }

    private function migration(string $name): object
    {
        return require __DIR__."/../../database/migrations/{$name}.php";
    }
}
