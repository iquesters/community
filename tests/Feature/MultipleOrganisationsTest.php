<?php

namespace Iquesters\Community\Tests\Feature;

use Iquesters\Community\Enums\Module;
use Iquesters\Community\Support\CommunityForms;
use Iquesters\Community\Support\OrganisationResolver;
use Iquesters\Community\Tests\TestCase;
use Iquesters\Foundation\Support\ConfProvider;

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
