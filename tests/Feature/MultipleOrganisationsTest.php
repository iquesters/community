<?php

namespace Iquesters\Community\Tests\Feature;

use Iquesters\Community\Enums\Module;
use Iquesters\Community\Models\MemberRecord;
use Iquesters\Community\Services\Membership\MembershipService;
use Iquesters\Community\Support\CommunityForms;
use Iquesters\Community\Support\OrganisationResolver;
use Iquesters\Community\Tests\TestCase;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Organisation\Support\OrganisationContext;

/**
 * Multiple-organisation mode (the alumni app: one organisation per school).
 * Regression: the Membership page crashed (500) before a school was chosen:
 * the organisation choice form inherited the page's $formData array.
 */
class MultipleOrganisationsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        CommunityForms::syncAll();
        ConfProvider::from(Module::COMMUNITY)->update(['organisation_mode' => 'multiple']);
        ConfProvider::forget();
    }

    public function test_the_membership_page_asks_for_the_school_first_then_shows_its_form(): void
    {
        $ttv = $this->makeOrganisation('TTV Alumni');
        $this->makeOrganisation('Second School');
        $this->actingAs($this->makeUser('user'));

        $this->get('/community/membership')->assertOk()
            ->assertSee('id="'.CommunityForms::ORGANISATION_CHOICE.'"', false);

        $this->getJson('/community/membership/organisations')->assertOk()->assertJsonCount(3, 'data');

        $this->get('/community/membership?organisation='.$ttv->uid)->assertOk()
            ->assertSee('Apply to TTV Alumni')
            ->assertSee('id="community-membership-application-'.strtolower($ttv->uid).'"', false);
    }

    public function test_only_a_super_admin_uploads_into_an_inactive_organisation(): void
    {
        $closed = $this->makeOrganisation('Closed School');
        $closed->update(['status' => 'inactive']);
        $names = fn () => array_column($this->getJson('/community/members/import/organisations')->assertOk()->json('data'), 'label');

        $this->actingAs($this->makeUser('super-admin'));
        $this->assertContains('Closed School', $names());
        $this->assertSame($closed->id, OrganisationResolver::resolve($closed->uid, [$closed->id])->id);

        // Joining: not offered, nor accepted.
        $this->assertNotContains('Closed School', OrganisationResolver::choices()->pluck('name')->all());
        $this->expectException(\InvalidArgumentException::class);
        OrganisationResolver::resolve($closed->uid);
    }

    public function test_a_super_admin_reads_the_directory_of_the_inactive_organisation_they_work_in(): void
    {
        $open = $this->makeOrganisation('Alpha');
        $closed = $this->makeOrganisation('Beta');
        $service = app(MembershipService::class);
        foreach (['Ann Roy' => $open, 'Bob Sen' => $closed] as $name => $organisation) {
            $service->approve($service->apply($this->makeUser('user'), $organisation, ['name' => $name, 'email' => strtolower(strtok($name, ' ')).'@example.test', 'phone' => '+919800000001', 'school_records' => [['level' => 'icse', 'year' => 2003]]]), null);
        }
        $closed->update(['status' => 'inactive']);
        $super = $this->makeUser('super-admin');
        $this->actingAs($super);
        $names = fn () => array_column($this->getJson('/community/directory/data')->assertOk()->json('response_schema.data'), 'name');
        $bob = MemberRecord::query()->where('name', 'Bob Sen')->sole()->uid;

        // None chosen: everyone, and each can be opened.
        $this->assertEqualsCanonicalizing(['Ann Roy', 'Bob Sen'], $names());
        $this->getJson("/community/directory/data/{$bob}")->assertOk()->assertJsonPath('response_schema.data.name', 'Bob Sen');

        // Working in the inactive one: its members, not the first active one's.
        app(OrganisationContext::class)->set($super, (string) $closed->uid);
        $this->assertSame(['Bob Sen'], $names());

        // A member of the other organisation doesn't find him.
        $this->actingAs(MemberRecord::query()->where('name', 'Ann Roy')->sole()->user);
        $this->getJson("/community/directory/data/{$bob}")->assertNotFound();
    }

    public function test_the_school_they_came_through_is_already_chosen(): void
    {
        $ttv = $this->makeOrganisation('TTV Alumni');
        $this->makeOrganisation('Second School');
        // E.g. they opened TTV's public event page, then signed up.
        app(\Iquesters\Organisation\Support\OrganisationContext::class)->rememberVisit($ttv);
        $this->actingAs($this->makeUser('user'));

        $this->get('/community/membership')->assertOk()
            ->assertSee('Apply to TTV Alumni')
            ->assertDontSee('id="'.CommunityForms::ORGANISATION_CHOICE.'"', false);
    }
}
