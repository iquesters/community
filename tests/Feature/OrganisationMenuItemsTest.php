<?php

namespace Iquesters\Community\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Iquesters\Community\Database\Seeders\CommunitySeeder;
use Iquesters\Community\Enums\Module as CommunityModule;
use Iquesters\Community\Support\ApplicationTable;
use Iquesters\Community\Support\CommunityCategories;
use Iquesters\Community\Support\OrganisationMenuItems;
use Iquesters\Community\Tests\TestCase;
use Iquesters\Foundation\Models\Module;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Organisation\Database\Seeders\OrganisationSeeder;
use Iquesters\Organisation\Support\OrganisationContext;
use Iquesters\Organisation\Support\OrganisationRoles;

/**
 * Setting organisation_menu (e.g. Shoz): organisers find Members, Applications,
 * Membership form, Bulk upload and (a school alumni association) School levels in the Organisation menu, and nobody sees the Community menu,
 * super-admins too. Off (the default, e.g. the alumni app): the Community menu as it is.
 */
class OrganisationMenuItemsTest extends TestCase
{
    private const ITEMS = ['community-members', 'community-directory', 'community-applications', 'community-membership-form', 'community-members-import', 'community-school-levels'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(OrganisationSeeder::class);
        $this->seed(CommunitySeeder::class);
    }

    private function setting(bool $on): void
    {
        ConfProvider::from(CommunityModule::COMMUNITY)->update(['organisation_menu' => $on]);
        ConfProvider::forget();
        OrganisationMenuItems::apply();
    }

    /** @return array<string, string> the Organisation menu's items from community: key => status */
    private function items(): array
    {
        return DB::table('navigation_items')
            ->whereIn('key', array_map(fn (string $key) => 'organisation.'.$key, self::ITEMS))
            ->pluck('status', 'key')->all();
    }

    private function sees(string $role, string $module): bool
    {
        return Module::getForUser($this->makeUser($role))->contains('name', $module);
    }

    public function test_off_the_community_menu_stays_as_it_is(): void
    {
        $this->assertFalse(OrganisationMenuItems::on());
        $this->assertSame([], array_filter($this->items(), fn (string $status) => $status === 'active'));
        $this->assertTrue($this->sees('admin', CommunitySeeder::MODULE_NAME));
        $this->assertTrue($this->sees('user', CommunitySeeder::MODULE_NAME));
    }

    public function test_on_members_applications_and_the_form_are_in_the_organisation_menu(): void
    {
        $this->setting(true);

        $expected = array_fill_keys(array_map(fn (string $key) => 'organisation.'.$key, self::ITEMS), 'active');
        $items = $this->items();
        ksort($expected);
        ksort($items);
        $this->assertSame($expected, $items);

        $members = DB::table('navigation_items')->where('key', 'organisation.community-members')->first();
        $this->assertSame(DB::table('table_schemas')->where('slug', CommunitySeeder::MEMBER_TABLE)->value('uid'), $members->table_schema_uid);
        $this->assertSame(CommunitySeeder::MANAGE_PERMISSION, $members->permission);

        $applications = DB::table('navigation_items')->where('key', 'organisation.community-applications')->first();
        $this->assertSame(DB::table('table_schemas')->where('slug', ApplicationTable::SLUG)->value('uid'), $applications->table_schema_uid);
        $this->assertSame(['Waiting', 'On hold', 'Approved', 'Rejected', 'All'],
            DB::table('navigation_items')->where('ref_parent', $applications->id)->where('status', 'active')->orderBy('sort')->pluck('label')->all());

        $this->assertSame('community.membership-form.index',
            DB::table('navigation_items')->where('key', 'organisation.community-membership-form')->value('route'));

        $import = DB::table('navigation_items')->where('key', 'organisation.community-members-import')->first();
        $this->assertSame(['community.members.import.index', 'Bulk upload', CommunitySeeder::MANAGE_PERMISSION], [$import->route, $import->label, $import->permission]);
        $levels = DB::table('navigation_items')->where('key', 'organisation.community-school-levels')->first();
        $this->assertSame(['community.school-levels.index', 'School levels', OrganisationMenuItems::SCHOOL_LEVELS], [$levels->route, $levels->label, $levels->permission]);

        // No Community menu, super-admins too. Organisers still open the pages (permissions).
        $this->assertFalse($this->sees('super-admin', CommunitySeeder::MODULE_NAME));
        $this->assertTrue($this->sees('super-admin', OrganisationSeeder::MODULE_NAME));
        $this->assertFalse($this->sees('admin', CommunitySeeder::MODULE_NAME));
        $this->assertFalse($this->sees('user', CommunitySeeder::MODULE_NAME));
        $this->assertTrue($this->sees('admin', OrganisationSeeder::MODULE_NAME));

        $club = $this->makeOrganisation('Lakeside Runners');
        $admin = $this->makeUser('admin');
        OrganisationRoles::join($admin, $club, 'org-admin');
        $this->actingAs($admin)->get('/community/membership-form')->assertOk()->assertSee('Membership form of Lakeside Runners');
    }

    public function test_seeding_again_keeps_the_choice_and_turning_it_off_brings_the_community_menu_back(): void
    {
        $this->setting(true);
        $this->seed(OrganisationSeeder::class);
        $this->seed(CommunitySeeder::class);
        $this->assertSame(['active'], array_values(array_unique($this->items())));
        $this->assertFalse($this->sees('admin', CommunitySeeder::MODULE_NAME));

        $this->setting(false);
        $this->assertSame(['inactive'], array_values(array_unique($this->items())));
        $this->assertTrue($this->sees('admin', CommunitySeeder::MODULE_NAME));
    }

    public function test_bulk_upload_for_every_organisation_school_levels_only_for_a_school_alumni_association(): void
    {
        $this->setting(true);

        $club = $this->makeOrganisation('Lakeside Runners');
        $admin = $this->makeUser('admin');
        OrganisationRoles::join($admin, $club, 'org-admin');

        // A running club: Bulk upload yes, School levels no (menu and page).
        $this->assertTrue($admin->can(CommunitySeeder::MANAGE_PERMISSION));
        $this->assertFalse($admin->can(OrganisationMenuItems::SCHOOL_LEVELS));
        $this->actingAs($admin)->get('/community/members/import')->assertOk();
        $this->actingAs($admin)->get('/community/school-levels')->assertNotFound();

        // The same organisation as a school alumni association: School levels too.
        $club->setMetaValue(CommunityCategories::META, CommunityCategories::SCHOOL_ALUMNI);
        $this->assertTrue($admin->fresh()->can(OrganisationMenuItems::SCHOOL_LEVELS));
        $this->actingAs($admin)->get('/community/school-levels')->assertOk()->assertSee('School levels of');
        $this->actingAs($admin)->get("/community/school-levels/{$club->uid}")->assertRedirect('/community/school-levels');

        // An organiser of a school and a club sees School levels only while working in the school.
        $runners = $this->makeOrganisation('Hill Runners');
        OrganisationRoles::join($admin, $runners, 'org-admin');
        $this->actingAs($admin)->withSession([OrganisationContext::SESSION_KEY => $runners->uid]);
        $this->assertFalse($admin->fresh()->can(OrganisationMenuItems::SCHOOL_LEVELS));
        $this->get("/community/school-levels/{$runners->uid}")->assertNotFound();
        $this->get('/community/school-levels')->assertOk()->assertSee('Choose an organisation first');

        // Members (no organiser role) never see it.
        $this->assertFalse($this->makeUser('user')->can(OrganisationMenuItems::SCHOOL_LEVELS));
    }

    public function test_off_school_levels_open_for_any_organisation_as_before(): void
    {
        $club = $this->makeOrganisation('Lakeside Runners');
        $admin = $this->makeUser('admin');
        OrganisationRoles::join($admin, $club, 'org-admin');

        $this->actingAs($admin)->get('/community/school-levels')->assertOk()->assertSee('School levels of');
        $this->actingAs($admin)->get("/community/school-levels/{$club->uid}")->assertRedirect('/community/school-levels');
    }
}
