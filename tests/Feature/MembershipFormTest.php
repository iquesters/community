<?php

namespace Iquesters\Community\Tests\Feature;

use Illuminate\Support\Facades\Route;
use Iquesters\Community\Enums\Module;
use Iquesters\Community\Models\CommunityField;
use Iquesters\Community\Models\MemberRecord;
use Iquesters\Community\Models\Membership;
use Iquesters\Community\Services\Membership\MembershipService;
use Iquesters\Community\Support\ApplicationForm;
use Iquesters\Community\Support\CommunityCategories;
use Iquesters\Community\Support\CommunityForms;
use Iquesters\Community\Support\DirectoryFields;
use Iquesters\Community\Support\MembershipApplication;
use Iquesters\Community\Support\SchoolLevels;
use Iquesters\Community\Tests\TestCase;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Organisation\Models\Organisation;
use Iquesters\Organisation\Support\OrganisationRoles;
use Laravel\Sanctum\Sanctum;

/**
 * Membership form: an organisation chooses its kind of community (its usual
 * questions), its admins change them and add their own, and people apply with
 * them. Organisations that didn't choose keep the school form.
 */
class MembershipFormTest extends TestCase
{
    private const API = '/api/community/v1/me/membership/';

    private const PERSON = ['name' => 'Ann Roy', 'email' => 'ann@example.test', 'phone_code' => '+91', 'phone' => '9800000001', 'accept_terms' => true];

    protected function setUp(): void
    {
        parent::setUp();
        CommunityForms::syncAll();
        ConfProvider::from(Module::COMMUNITY)->update(['organisation_mode' => 'multiple']);
        ConfProvider::forget();
        Route::middleware('web')->get('pay/{uid}', fn () => 'pay')->name('payment.pay');
        app('router')->getRoutes()->refreshNameLookups();
    }

    private function adminOf(Organisation $organisation)
    {
        $admin = $this->makeUser('admin');
        OrganisationRoles::join($admin, $organisation, 'org-admin');

        return $admin;
    }

    private function ids(Organisation $organisation): array
    {
        return array_column(ApplicationForm::schema($organisation)['fields'], 'id');
    }

    public function test_an_admin_chooses_the_kind_of_community_and_adds_their_own_questions(): void
    {
        $club = $this->makeOrganisation('Salt Lake Runners');
        $this->actingAs($this->adminOf($club));

        $this->get('/community/membership-form')->assertOk()->assertSee('Membership form of '.$club->name);
        $this->followingRedirects()->get("/community/membership-form/{$club->uid}")->assertOk()->assertSee('Not chosen yet')->assertSee('What you completed at the school');

        $this->putJson("/community/membership-form/{$club->uid}/category", ['category' => 'nonsense'])->assertStatus(422);
        $this->putJson("/community/membership-form/{$club->uid}/category", ['category' => 'sports'])->assertOk();
        $this->assertSame(['gender', 'date_of_birth', 'blood_group', 'emergency_contact', 'emergency_phone', 'tshirt_size'],
            CommunityField::query()->where('organisation_id', $club->id)->orderBy('sort')->pluck('key')->all());

        // The form asks them, and nothing about a school.
        $ids = $this->ids($club);
        $this->assertContains('emergency_contact', $ids);
        $this->assertNotContains('school_records', $ids);
        $this->assertNotContains('roll_number', $ids);

        // Their own: a short answer, and tick boxes with choices.
        $this->postJson("/community/membership-form/{$club->uid}/fields", ['label' => 'Club you ran with before', 'type' => 'text'])->assertCreated();
        $this->postJson("/community/membership-form/{$club->uid}/fields", ['label' => 'Distances you run', 'type' => 'checkboxes', 'options' => "5K\n10K"])->assertCreated();
        $this->postJson("/community/membership-form/{$club->uid}/fields", ['label' => 'Shoe size', 'type' => 'select', 'options' => 'Only one'])
            ->assertStatus(422)->assertJsonValidationErrors('options');
        $this->postJson("/community/membership-form/{$club->uid}/fields", ['label' => 'Name', 'type' => 'text'])->assertCreated();

        $keys = CommunityField::query()->where('organisation_id', $club->id)->where('source', 'custom')->orderBy('sort')->pluck('key')->all();
        // "Name" is the form's own: the question gets another key.
        $this->assertSame(['club_you_ran_with_before', 'distances_you_run', 'q_name'], $keys);
        $distances = collect(ApplicationForm::schema($club)['fields'])->firstWhere('id', 'distances_you_run');
        $this->assertSame(['checkbox', ['5K', '10K']], [$distances['type'], array_column($distances['options'], 'value')]);

        $this->getJson("/community/membership-form/{$club->uid}/fields")->assertOk()->assertJsonCount(9, 'response_schema.data');
        $this->followingRedirects()->get("/community/membership-form/{$club->uid}")->assertOk()->assertSee('Sports or fitness group')->assertSee('Distances you run');
    }

    public function test_people_apply_with_the_organisations_own_questions(): void
    {
        $club = $this->makeOrganisation('Salt Lake Runners');
        CommunityCategories::apply($club, 'sports');
        CommunityField::create(['organisation_id' => $club->id, 'key' => 'distances', 'label' => 'Distances you run', 'type' => 'checkboxes', 'options' => ['5K', '10K', 'Half marathon'], 'required' => true, 'sort' => 100]);
        CommunityField::create(['organisation_id' => $club->id, 'key' => 'first_aid', 'label' => 'I know first aid', 'type' => 'yesno', 'sort' => 110]);
        $user = $this->makeUser('user');
        Sanctum::actingAs($user);

        $fields = $this->getJson(self::API.$club->uid)->assertOk()->json('response_schema.data.form.fields');
        $this->assertContains('distances', array_column($fields, 'id'));

        // Required questions, and choices from the list only.
        $this->postJson(self::API.$club->uid, self::PERSON)->assertStatus(422)
            ->assertJsonValidationErrors(['emergency_contact', 'emergency_phone', 'distances'], 'response_schema.errors');
        $answers = ['emergency_contact' => 'Raj Roy', 'emergency_phone' => '9800000002', 'tshirt_size' => 'M', 'first_aid' => true];
        $this->postJson(self::API.$club->uid, self::PERSON + $answers + ['distances' => ['5K', 'Marathon']])->assertStatus(422)
            ->assertJsonValidationErrors('distances', 'response_schema.errors');

        $this->postJson(self::API.$club->uid, self::PERSON + $answers + ['distances' => ['5K', '10K']])->assertOk();
        $membership = Membership::query()->sole();
        $this->assertSame('5K, 10K', $membership->application_data['distances']);
        $this->assertSame('Yes', $membership->application_data['first_aid']);

        // Approved: the answers are on their member record.
        app(MembershipService::class)->approve($membership, $this->adminOf($club)->id);
        $record = MemberRecord::query()->where('organisation_id', $club->id)->sole();
        $this->assertSame(['Raj Roy', '5K, 10K', 'M'], [$record->getMetaValue('emergency_contact'), $record->getMetaValue('distances'), $record->getMetaValue('tshirt_size')]);

        // The admin sees them in the record's Answers section.
        $this->actingAs($this->adminOf($club))->get("/community/members/{$record->uid}/answers")->assertOk()->assertSee('Emergency contact name')->assertSee('5K, 10K');
    }

    public function test_approving_with_an_existing_record_keeps_the_answers(): void
    {
        $club = $this->makeOrganisation('Salt Lake Runners');
        CommunityCategories::apply($club, 'sports');
        $record = MemberRecord::create(['organisation_id' => $club->id, 'name' => 'Ann Roy', 'email' => 'ann@example.test', 'source' => 'bulk_upload']);
        $record->setMetaValue('tshirt_size', 'L');
        $record->setMetaValue('emergency_phone', '');
        $membership = Membership::create([
            'organisation_id' => $club->id, 'user_id' => $this->makeUser('user')->id, 'status' => Membership::STATUS_APPLIED,
            'application_data' => self::PERSON + ['emergency_contact' => 'Raj Roy', 'emergency_phone' => '9800000002', 'tshirt_size' => 'M'],
        ]);

        app(MembershipService::class)->approve($membership, $this->adminOf($club)->id, $record->uid);
        $this->assertSame($record->id, (int) $membership->fresh()->member_record_id);
        // The answers it had none for; its own T-shirt size stays.
        $this->assertSame(['Raj Roy', '9800000002', 'L'], array_map($record->getMetaValue(...), ['emergency_contact', 'emergency_phone', 'tshirt_size']));
        $this->assertSame(['emergency_contact' => 1], CommunityCategories::answeredCounts($club, ['emergency_contact']));
    }

    public function test_answered_questions_are_hidden_not_removed_and_survive_a_new_kind(): void
    {
        $club = $this->makeOrganisation('Lake Club');
        CommunityCategories::apply($club, 'club');
        $record = MemberRecord::create(['organisation_id' => $club->id, 'name' => 'Ann Roy', 'source' => 'manual']);
        $record->setMetaValue('membership_number', '42');
        $number = CommunityField::query()->where('organisation_id', $club->id)->where('key', 'membership_number')->sole();
        $this->actingAs($this->adminOf($club));

        $this->deleteJson("/community/fields/{$number->uid}")->assertStatus(422)->assertJsonPath('message', '1 member has answered it. Hide it instead: the answers stay.');
        $this->putJson("/community/fields/{$number->uid}", ['label' => 'Membership number', 'type' => 'text', 'status' => 'hidden'])->assertOk();
        $this->assertNull(DirectoryFields::find('membership_number', $club));

        // A new kind: the old kind's unanswered question goes; the answered one stays hidden.
        $this->putJson("/community/membership-form/{$club->uid}/category", ['category' => 'hobby'])->assertOk();
        $keys = CommunityField::query()->where('organisation_id', $club->id)->pluck('status', 'key')->all();
        $this->assertArrayNotHasKey('joined_year', $keys);
        $this->assertSame('hidden', $keys['membership_number']);
        $this->assertSame('active', $keys['interests']);
        $this->assertSame('42', $record->getMetaValue('membership_number'));

        // An unanswered question can be removed.
        $interests = CommunityField::query()->where('organisation_id', $club->id)->where('key', 'interests')->sole();
        $this->deleteJson("/community/fields/{$interests->uid}")->assertOk();
    }

    public function test_school_records_saved_before_a_new_kind_are_kept_not_wiped(): void
    {
        // A school's alumni with records, then a kind that keeps none (review of #17, P1).
        $club = $this->makeOrganisation('Old Boys');
        $record = MemberRecord::create(['organisation_id' => $club->id, 'name' => 'Ann Roy', 'source' => 'manual']);
        SchoolLevels::attach($record, [['level' => 'icse', 'year' => 2003]]);
        CommunityCategories::apply($club, 'club');
        $this->actingAs($this->adminOf($club));

        $this->putJson("/community/members/{$record->uid}/school-records", ['school_records' => []])->assertStatus(422)
            ->assertJsonPath('message', "This community doesn't keep school records, so they can't be changed here.");
        $this->get("/community/members/{$record->uid}/school/edit")->assertNotFound();
        $this->assertSame(1, $record->schoolRecords()->count());
        // The record says so, for its At school section.
        $this->getJson("/community/members/data/{$record->uid}")->assertOk()->assertJsonFragment(['school_records' => '0']);
    }

    public function test_choosing_the_same_kind_again_keeps_hidden_questions_hidden(): void
    {
        $club = $this->makeOrganisation('Salt Lake Runners');
        CommunityCategories::apply($club, 'sports');
        $this->actingAs($this->adminOf($club));
        $contact = CommunityField::query()->where('organisation_id', $club->id)->where('key', 'emergency_contact')->sole();
        $this->putJson("/community/fields/{$contact->uid}", ['label' => $contact->label, 'type' => 'text', 'status' => 'hidden'])->assertOk();

        $this->putJson("/community/membership-form/{$club->uid}/category", ['category' => 'sports'])->assertOk()
            ->assertJsonPath('message', 'That is already its kind of community: nothing changed.');
        $this->assertSame('hidden', $contact->fresh()->status);
    }

    public function test_answers_of_waiting_applications_count_and_reach_the_record(): void
    {
        $club = $this->makeOrganisation('Salt Lake Runners');
        CommunityCategories::apply($club, 'sports');
        CommunityField::create(['organisation_id' => $club->id, 'key' => 'distances', 'label' => 'Distances you run', 'type' => 'checkboxes', 'options' => ['5K', '10K'], 'sort' => 100]);
        CommunityField::create(['organisation_id' => $club->id, 'key' => 'first_aid', 'label' => 'I know first aid', 'type' => 'yesno', 'sort' => 110]);
        $user = $this->makeUser('user');
        Sanctum::actingAs($user);
        $answers = ['emergency_contact' => 'Raj Roy', 'emergency_phone' => '9800000002', 'tshirt_size' => 'M', 'distances' => ['5K', '10K'], 'first_aid' => true];
        $this->postJson(self::API.$club->uid, self::PERSON + $answers)->assertOk();
        $membership = Membership::query()->sole();

        // Waiting: its answer counts, so the question can only be hidden.
        $this->assertSame(1, CommunityCategories::answered($club, 'tshirt_size'));
        $admin = $this->adminOf($club);
        $size = CommunityField::query()->where('organisation_id', $club->id)->where('key', 'tshirt_size')->sole();
        $this->actingAs($admin)->deleteJson("/community/fields/{$size->uid}")->assertStatus(422);
        $size->update(['status' => CommunityField::STATUS_HIDDEN]);

        // Put on hold and opened again: the ticks come back as ticks.
        $membership->forceFill(['status' => Membership::STATUS_ON_HOLD])->save();
        $values = MembershipApplication::prefill($user, $club, $membership->fresh());
        $this->assertSame(['5K', '10K'], $values['distances']);
        $this->assertTrue($values['first_aid']);

        // Approved: the hidden question's answer is on the record too.
        $membership->forceFill(['status' => Membership::STATUS_APPLIED])->save();
        app(MembershipService::class)->approve($membership->fresh(), $admin->id);
        $record = MemberRecord::query()->where('organisation_id', $club->id)->sole();
        $this->assertSame(['M', '5K, 10K'], [$record->getMetaValue('tshirt_size'), $record->getMetaValue('distances')]);
    }

    public function test_starting_a_community_and_its_profile_ask_the_kind(): void
    {
        ConfProvider::from(\Iquesters\Foundation\Enums\Module::ORGANISATION)->self_start = true;
        $person = $this->makeUser('user');
        $this->actingAs($person);

        // Start hosting a community: the kind must be chosen; just me isn't asked.
        $this->postJson('/start', ['host_type' => 'community', 'name' => 'Salt Lake Runners'])
            ->assertUnprocessable()->assertJsonValidationErrors(['community_category']);
        $this->postJson('/start', ['host_type' => 'community', 'name' => 'Salt Lake Runners', 'community_category' => 'sports'])->assertOk();
        $club = Organisation::query()->where('name', 'Salt Lake Runners')->sole();
        $this->assertSame('sports', CommunityCategories::of($club));
        $this->assertContains('emergency_contact', CommunityField::query()->where('organisation_id', $club->id)->pluck('key')->all());
        $this->assertNotContains('school_records', $this->ids($club));

        $this->postJson('/start?another=1', ['host_type' => 'personal', 'name' => 'Ann Roy'])->assertOk();
        $this->assertNull(CommunityCategories::of(Organisation::query()->where('name', 'Ann Roy')->sole()));

        // The profile shows it; saving the same kind keeps a question the admins hid hidden.
        $form = $this->get("/organisations/{$club->uid}/profile/edit")->assertOk()->viewData('formData');
        $this->assertSame('sports', $form['community_category']);
        $contact = CommunityField::query()->where('organisation_id', $club->id)->where('key', 'emergency_contact')->sole();
        $contact->update(['status' => CommunityField::STATUS_HIDDEN]);
        $this->put("/organisations/{$club->uid}/profile", ['community_category' => 'sports'])->assertRedirect();
        $this->assertSame(CommunityField::STATUS_HIDDEN, $contact->fresh()->status);

        // Another kind from the profile: the same as on the membership form.
        $this->put("/organisations/{$club->uid}/profile", ['community_category' => 'club'])->assertRedirect();
        $this->assertSame('club', CommunityCategories::of(Organisation::find($club->id)));
        $this->assertContains('membership_number', CommunityField::query()->where('organisation_id', $club->id)->pluck('key')->all());
    }

    public function test_organisations_without_a_kind_keep_the_school_form_and_others_cannot_change_it(): void
    {
        $school = $this->makeOrganisation('TTVians');
        $ids = $this->ids($school);
        $this->assertContains('school_records', $ids);
        $this->assertSame(array_column(DirectoryFields::all(), 'id'), array_column(DirectoryFields::all($school), 'id'));
        $this->assertSame('As the school would have them, so we can find your record.', collect(ApplicationForm::schema($school)['fields'])->firstWhere('id', 'details')['description']);

        // A school's alumni who choose their kind still give their school years.
        CommunityCategories::apply($school, CommunityCategories::SCHOOL_ALUMNI);
        $this->assertContains('school_records', $this->ids($school));

        // Another organisation's admin: nothing to see or change.
        $field = CommunityField::query()->where('organisation_id', $school->id)->firstOrFail();
        $this->actingAs($this->adminOf($this->makeOrganisation('Others')));
        $this->get("/community/membership-form/{$school->uid}")->assertNotFound();
        $this->putJson("/community/fields/{$field->uid}", ['label' => 'X', 'type' => 'text', 'status' => 'active'])->assertNotFound();
    }

    public function test_the_page_follows_the_organisation_chosen_in_the_header(): void
    {
        [$a, $b] = [$this->makeOrganisation('First Club'), $this->makeOrganisation('Second Club')];
        $admin = $this->adminOf($a);
        OrganisationRoles::join($admin, $b, 'org-admin');
        $this->actingAs($admin);

        foreach (['/community/membership-form' => 'Membership form of', '/community/school-levels' => 'School levels of'] as $page => $title) {
            session()->forget(\Iquesters\Organisation\Support\OrganisationContext::SESSION_KEY);
            $this->get($page)->assertOk()->assertSee('Choose an organisation first')->assertDontSee($title);
            $this->get($page.'/'.$b->uid)->assertRedirect($page);
            $this->get($page)->assertOk()->assertSee($title.' Second Club')->assertDontSee('First Club</a>', false);
        }
    }
}
