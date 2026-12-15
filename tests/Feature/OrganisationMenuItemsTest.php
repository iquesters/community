<?php

namespace Iquesters\Community\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Iquesters\Community\Database\Seeders\CommunitySeeder;
use Iquesters\Community\Enums\Module as CommunityModule;
use Iquesters\Community\Support\ApplicationTable;
use Iquesters\Community\Support\OrganisationMenuItems;
use Iquesters\Community\Tests\TestCase;
use Iquesters\Foundation\Models\Module;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Organisation\Database\Seeders\OrganisationSeeder;
use Iquesters\Organisation\Support\OrganisationRoles;

/**
 * Setting organisation_menu (e.g. Shoz): organisers find Members, Applications and
 * Membership form in the Organisation menu, and nobody sees the Community menu,
 * super-admins too. Off (the default, e.g. the alumni app): the Community menu as it is.
 */
class OrganisationMenuItemsTest extends TestCase
{
    private const ITEMS = ['community-members', 'community-applications', 'community-membership-form'];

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

        // No Community menu, super-admins too. Organisers still open the pages (permissions).
        $this->assertFalse($this->sees('super-admin', CommunitySeeder::MODULE_NAME));
        $this->assertTrue($this->sees('super-admin', OrganisationSeeder::MODULE_NAME));
        $this->assertFalse($this->sees('admin', CommunitySeeder::MODULE_NAME));
        $this->assertFalse($this->sees('user', CommunitySeeder::MODULE_NAME));
        $this->assertTrue($this->sees('admin', OrganisationSeeder::MODULE_NAME));

        $club = $this->makeOrganisation('Lakeside Runners');
        $admin = $this->makeUser('admin');
        OrganisationRoles::join($admin, $club, 'org-admin');
        $this->actingAs($admin)->get('/community/membership-form')->assertRedirect("/community/membership-form/{$club->uid}");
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
}
