<?php

namespace Iquesters\Community\Tests\Feature;

use Iquesters\Community\Support\ApplicationForm;
use Iquesters\Community\Support\SchoolLevels;
use Iquesters\Community\Tests\TestCase;

/** The year someone passed out or left: not in the future, not before the earliest year of passing. */
class SchoolYearsTest extends TestCase
{
    public function test_years_run_from_the_earliest_year_of_passing_to_this_year(): void
    {
        $organisation = $this->makeOrganisation();
        $now = (int) now()->year;

        // Not set: from 1900.
        $this->assertSame([1900, $now], SchoolLevels::yearRange($organisation));

        // The profile's "Founded (year)" is the association's, not the school's: it doesn't limit the years.
        $organisation->setMetaValue('founded_year', 2026);
        $this->assertSame([1900, $now], SchoolLevels::yearRange($organisation->fresh()));

        // The earliest year of passing (Community → School levels): 1962.
        $organisation->setMetaValue(SchoolLevels::META_FIRST_YEAR, '1962');
        $this->assertSame([1962, $now], SchoolLevels::yearRange($organisation->fresh()));

        $level = SchoolLevels::options($organisation->fresh())[0]['value'];
        $check = fn (int $year) => SchoolLevels::validate($organisation->fresh(), [['level' => $level, 'year' => $year]])[1];
        $this->assertSame([], $check(2005));
        $this->assertSame([], $check($now));
        $this->assertSame(['school_records.0.year' => "The year can't be in the future (up to {$now})."], $check($now + 1));
        $this->assertSame(['school_records.0.year' => "Enter the year (1962–{$now})."], $check(1955));

        // The application form's year field says the same.
        $year = collect(collect(ApplicationForm::schoolFields($organisation->fresh()))->firstWhere('id', 'school_records')['fields'])->firstWhere('id', 'year');
        $this->assertSame([1962, $now], [$year['min'], $year['max']]);
    }
}
