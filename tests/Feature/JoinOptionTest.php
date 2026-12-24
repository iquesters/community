<?php

namespace Iquesters\Community\Tests\Feature;

use Iquesters\Community\Enums\Module;
use Iquesters\Community\Services\Membership\MembershipService;
use Iquesters\Community\Support\CommunityForms;
use Iquesters\Community\Support\JoinButton;
use Iquesters\Community\Support\Joining;
use Iquesters\Community\Tests\TestCase;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Organisation\Support\OrganisationContext;
use Iquesters\Organisation\Support\OrganisationProfile;
use Iquesters\Organisation\Support\OrganisationQuestions;
use Laravel\Sanctum\Sanctum;

/** "Can people join as members?": each organisation's own answer, yes until its admins say no. */
class JoinOptionTest extends TestCase
{
    private const API = '/api/community/v1/me/membership/';

    private const PERSON = [
        'name' => 'Ann Roy', 'email' => 'ann@example.test', 'phone_code' => '+91', 'phone' => '9800000001',
        'school_records' => [['level' => 'icse', 'year' => 2003]], 'accept_terms' => true,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        CommunityForms::syncAll();
        ConfProvider::from(Module::COMMUNITY)->update(['organisation_mode' => 'multiple']);
        ConfProvider::forget();
    }

    public function test_the_question_is_on_the_organisations_forms_and_starts_as_yes(): void
    {
        $organisation = $this->makeOrganisation();
        $questions = app(OrganisationQuestions::class);

        $field = collect($questions->fields(OrganisationQuestions::PROFILE))->firstWhere('id', Joining::META);
        $this->assertSame(['yes', 'no'], array_column($field['options'], 'value'));
        $this->assertSame('yes', $questions->values($organisation)[Joining::META]);

        $questions->save($organisation, [Joining::META => 'no']);
        $this->assertSame('no', $questions->values($organisation->fresh())[Joining::META]);
        $this->assertFalse(Joining::open($organisation->fresh()));

        $questions->save($organisation, [Joining::META => 'yes']);
        $this->assertTrue(Joining::open($organisation->fresh()));
    }

    public function test_no_means_no_button_and_no_form_there_only(): void
    {
        $closed = $this->makeOrganisation('Runners');
        $open = $this->makeOrganisation('TTV Alumni');
        foreach ([$closed, $open] as $organisation) {
            $organisation->setMetaValue(OrganisationProfile::PUBLIC_PAGE, '1');
        }
        $closed->setMetaValue(Joining::META, 'no');

        $this->get('/o/'.$closed->uid)->assertOk()->assertDontSee('Join as member');
        $this->get('/o/'.$open->uid)->assertOk()->assertSee('Join as member');

        Sanctum::actingAs($user = $this->makeUser('user'));
        $this->assertNull(JoinButton::for($closed, $user));
        $this->assertSame('Join as member', JoinButton::for($open, $user)['label']);
        $this->assertSame([$open->id], Joining::among(collect([$closed, $open]))->pluck('id')->all());

        $this->getJson(self::API.$closed->uid)->assertOk()
            ->assertJsonPath('response_schema.data.may_apply', false)
            ->assertJsonPath('response_schema.data.form', null);
        $this->postJson(self::API.$closed->uid, self::PERSON)->assertStatus(422);
        $this->assertDatabaseMissing('memberships', ['organisation_id' => $closed->id]);
        $this->postJson(self::API.$open->uid, self::PERSON)->assertOk();
    }

    public function test_what_people_have_at_a_closed_organisation_still_shows_without_the_form(): void
    {
        $closed = $this->makeOrganisation('Runners');
        $service = app(MembershipService::class);
        $rejected = $service->apply($user = $this->makeUser('user'), $closed, ['name' => 'Bina Das', 'school_records' => [['level' => 'icse', 'year' => 2003]]]);
        $service->reject($rejected, $this->makeUser('super-admin')->id, 'No record found.');
        $closed->setMetaValue(Joining::META, 'no');

        $this->actingAs($user)->get('/community/membership?organisation='.$closed->uid)->assertOk()
            ->assertSee('No record found.')->assertDontSee('You can apply again')->assertDontSee('Apply to Runners');
        // Nothing of theirs there: 404 when asked for, else the organisations still open.
        $this->actingAs($this->makeUser('user'))->get('/community/membership?organisation='.$closed->uid)->assertNotFound();
        $this->makeOrganisation('TTV Alumni');
        app(OrganisationContext::class)->rememberVisit($closed);
        $this->get('/community/membership')->assertOk()->assertDontSee('Apply to Runners');
    }

    public function test_members_and_those_who_applied_before_are_not_affected(): void
    {
        $organisation = $this->makeOrganisation();
        $service = app(MembershipService::class);
        $admin = $this->makeUser('super-admin');
        $record = ['name' => 'Rahul Sen', 'school_records' => [['level' => 'icse', 'year' => 2003]]];
        $service->approve($service->apply($member = $this->makeUser('user'), $organisation, $record), $admin->id);
        $held = $service->apply($waiting = $this->makeUser('user'), $organisation, ['name' => 'Bina Das'] + $record);
        $service->hold($held, $admin->id, 'Which year?');
        $organisation->setMetaValue(Joining::META, 'no');

        $this->assertSame("You're a member", JoinButton::for($organisation, $member)['label']);
        $this->assertSame('Membership under review', JoinButton::for($organisation, $waiting)['label']);
        Sanctum::actingAs($waiting);
        $this->getJson(self::API.$organisation->uid)->assertOk()->assertJsonPath('response_schema.data.may_apply', true);
        $service->approve($held->fresh(), $admin->id);
        $this->assertSame("You're a member", JoinButton::for($organisation, $waiting)['label']);
    }
}
