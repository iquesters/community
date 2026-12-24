<?php

namespace Iquesters\Community\Tests\Feature;

use Iquesters\Community\Enums\Module;
use Iquesters\Community\Services\Membership\MembershipService;
use Iquesters\Community\Support\CommunityForms;
use Iquesters\Community\Support\DirectoryButton;
use Iquesters\Community\Tests\TestCase;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Organisation\Models\Organisation;
use Iquesters\Organisation\Support\OrganisationRoles;
use Laravel\Sanctum\Sanctum;

/** An organisation's directory for its approved members: the API, the button and the table. */
class DirectoryApiTest extends TestCase
{
    private const API = '/api/community/v1/me/directory/';

    protected function setUp(): void
    {
        parent::setUp();
        CommunityForms::syncAll();
        ConfProvider::from(Module::COMMUNITY)->update(['organisation_mode' => 'multiple', 'directory_public_fields' => 'section']);
        ConfProvider::forget();
    }

    private function member(Organisation $organisation, string $name, int $year, bool $approved = true, ?string $section = null)
    {
        $user = $this->makeUser('user');
        $service = app(MembershipService::class);
        $membership = $service->apply($user, $organisation, [
            'name' => $name, 'email' => strtolower(strtok($name, ' ')).'@example.test', 'phone' => '+919800000001',
            'school_records' => [['level' => 'icse', 'year' => $year]],
        ] + array_filter(['section' => $section]));
        if ($approved) {
            $service->approve($membership, null);
        }

        return $user;
    }

    public function test_a_member_sees_and_searches_the_members_without_contact_details(): void
    {
        $a = $this->makeOrganisation('Alpha');
        $ann = $this->member($a, 'Ann Roy', 2003, true, 'B');
        $this->member($a, 'Bob Sen', 1998);
        $this->member($a, 'Not Yet', 2001, false);
        $this->member($this->makeOrganisation('Beta'), 'Other Org', 2003);
        Sanctum::actingAs($ann);

        $response = $this->getJson(self::API.$a->uid)->assertOk()
            ->assertJsonPath('response_schema.meta.pagination.total', 2)
            ->assertJsonPath('response_schema.meta.pagination.has_more', false)
            ->assertJsonPath('response_schema.meta.organisation.name', 'Alpha');
        $rows = $response->json('response_schema.data');
        $this->assertSame(['Ann Roy', 'Bob Sen'], array_column($rows, 'name'));
        $this->assertSame('ICSE 2003', $rows[0]['school']);
        $this->assertSame(['B'], array_column($rows[0]['details'], 'value'));
        $this->assertSame([], $rows[1]['details']);
        $this->assertStringNotContainsString('example.test', $response->getContent());
        $this->assertStringNotContainsString('9800000001', $response->getContent());

        $found = fn (string $q) => array_column($this->getJson(self::API.$a->uid.'?q='.$q)->json('response_schema.data'), 'name');
        $this->assertSame(['Bob Sen'], $found('bob'));
        $this->assertSame(['Ann Roy'], $found('2003'));
        $this->assertSame([], $found('ann@example.test'));
    }

    public function test_the_next_page(): void
    {
        $a = $this->makeOrganisation('Alpha');
        for ($i = 0; $i < 26; $i++) {
            $last = $this->member($a, sprintf('Member %02d', $i), 2000);
        }
        Sanctum::actingAs($last);

        $this->getJson(self::API.$a->uid)->assertJsonCount(25, 'response_schema.data')->assertJsonPath('response_schema.meta.pagination.has_more', true);
        $this->getJson(self::API.$a->uid.'?page=2')->assertJsonCount(1, 'response_schema.data')
            ->assertJsonPath('response_schema.data.0.name', 'Member 25')->assertJsonPath('response_schema.meta.pagination.has_more', false);
    }

    public function test_people_with_the_same_name_are_each_on_one_page(): void
    {
        $a = $this->makeOrganisation('Alpha');
        for ($i = 0; $i < 27; $i++) {
            $last = $this->member($a, 'Deleted user', 2000);
        }
        Sanctum::actingAs($last);

        $uids = fn (int $page) => array_column($this->getJson(self::API.$a->uid.'?page='.$page)->json('response_schema.data'), 'uid');
        $this->assertCount(27, array_unique([...$uids(1), ...$uids(2)]));
    }

    public function test_only_approved_members_of_that_organisation_get_it(): void
    {
        $a = $this->makeOrganisation('Alpha');
        $b = $this->makeOrganisation('Beta');
        $ann = $this->member($a, 'Ann Roy', 2003);
        $waiting = $this->member($a, 'Not Yet', 2001, false);

        $this->getJson(self::API.$a->uid)->assertUnauthorized();
        Sanctum::actingAs($waiting);
        $this->getJson(self::API.$a->uid)->assertForbidden();
        Sanctum::actingAs($ann);
        $this->getJson(self::API.$b->uid)->assertForbidden();
        $this->getJson(self::API.'01a21261-a374-7817-8fb7-c69b0a818999')->assertNotFound();

        $this->assertSame('Directory', DirectoryButton::for($a, $ann)['label']);
        $this->assertStringContainsString('/community/directory?organisation='.$a->uid, DirectoryButton::for($a, $ann)['url']);
        $this->assertNull(DirectoryButton::for($b, $ann));
        $this->assertNull(DirectoryButton::for($a, $waiting));
        $this->assertNull(DirectoryButton::for($a, null));
    }

    public function test_the_table_has_every_managed_organisation_when_none_is_chosen_and_opens_without_public_pages(): void
    {
        $a = $this->makeOrganisation('Alpha');
        $b = $this->makeOrganisation('Beta');
        $this->member($a, 'Ann Roy', 2003);
        $this->member($b, 'Bob Sen', 1998);
        ConfProvider::from(Module::COMMUNITY)->update(['public_pages' => false]);
        ConfProvider::forget();

        $this->actingAs($this->makeUser('super-admin'))->getJson('/community/directory/data')->assertOk()
            ->assertJsonCount(2, 'response_schema.data')->assertJsonPath('response_schema.data.1.school', 'ICSE 1998');
        $this->getJson('/community/directory/data?organisation='.$a->uid)->assertOk()->assertJsonCount(1, 'response_schema.data')->assertJsonPath('response_schema.data.0.name', 'Ann Roy');
    }

    public function test_the_button_opens_that_organisations_members(): void
    {
        $a = $this->makeOrganisation('Alpha');
        $b = $this->makeOrganisation('Beta');
        $user = $this->member($a, 'Ann Roy', 2003);
        $service = app(MembershipService::class);
        \Iquesters\Community\Support\DirectoryTable::sync();
        $service->approve($service->apply($user, $b, ['name' => 'Ann Beta', 'school_records' => [['level' => 'icse', 'year' => 2003]]]), null);

        foreach ([[$a, 'Ann Roy'], [$b, 'Ann Beta']] as [$organisation, $name]) {
            $this->actingAs($user)->get('/community/directory?organisation='.$organisation->uid)->assertRedirectContains('/list/');
            $this->getJson('/community/directory/data')->assertOk()->assertJsonCount(1, 'response_schema.data')->assertJsonPath('response_schema.data.0.name', $name);
        }
    }

    public function test_a_new_organisation_admin_is_in_the_directory_at_once(): void
    {
        $a = $this->makeOrganisation('Alpha');
        $admin = $this->makeUser('user');
        OrganisationRoles::join($admin, $a, 'org-admin');

        $this->actingAs($admin)->getJson('/community/directory/data')->assertOk()->assertJsonCount(1, 'response_schema.data');
    }
}
