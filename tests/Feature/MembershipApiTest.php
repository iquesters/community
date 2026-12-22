<?php

namespace Iquesters\Community\Tests\Feature;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Iquesters\Commerce\Models\Order;
use Iquesters\Commerce\Models\Product;
use Iquesters\Community\Enums\Module;
use Iquesters\Community\Models\Membership;
use Iquesters\Community\Models\MembershipPeriod;
use Iquesters\Community\Services\Membership\MembershipService;
use Iquesters\Community\Support\CommunityForms;
use Iquesters\Community\Tests\TestCase;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Foundation\Support\PersonGender;
use Laravel\Sanctum\Sanctum;

/** Joining from an app: /api/community/v1/me/membership/{organisation uid}, the website's form and code. */
class MembershipApiTest extends TestCase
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
        Route::middleware('web')->get('pay/{uid}', fn () => 'pay')->name('payment.pay');
        app('router')->getRoutes()->refreshNameLookups();
    }

    public function test_a_free_membership_is_applied_for_and_then_under_review(): void
    {
        $organisation = $this->makeOrganisation('TTV Alumni');
        Sanctum::actingAs($this->makeUser('user'));

        $data = $this->getJson(self::API.$organisation->uid)->assertOk()
            ->assertJsonPath('response_schema.data.status', 'none')
            ->assertJsonPath('response_schema.data.may_apply', true)
            ->assertJsonPath('response_schema.data.paid', false)
            ->assertJsonPath('response_schema.data.values.organisation_uid', $organisation->uid)
            ->json('response_schema.data');
        $ids = array_column($data['form']['fields'], 'id');
        $this->assertContains('accept_terms', $ids);
        $this->assertContains('name', $ids);

        // The terms not agreed: the error under that field.
        $this->postJson(self::API.$organisation->uid, ['accept_terms' => false] + self::PERSON)
            ->assertStatus(422)->assertJsonValidationErrors('accept_terms', 'response_schema.errors');

        $this->postJson(self::API.$organisation->uid, self::PERSON)->assertOk()
            ->assertJsonPath('response_schema.data.status', 'under_review')
            ->assertJsonPath('response_schema.data.to_pay', false);
        $this->assertSame(Membership::STATUS_APPLIED, Membership::query()->sole()->status);

        $this->getJson(self::API.$organisation->uid)->assertJsonPath('response_schema.data.status', 'under_review')
            ->assertJsonPath('response_schema.data.may_apply', false)
            ->assertJsonPath('response_schema.data.form', null);
    }

    /** Where user-management keeps it, as a list here. */
    private function genderStore(): \ArrayObject
    {
        $kept = new \ArrayObject;
        PersonGender::storedUsing(fn (object $u) => $kept[$u->id] ?? null, function (object $u, string $g) use ($kept) {
            $kept[$u->id] = $g;
        });
        $this->beforeApplicationDestroyed(fn () => PersonGender::storedUsing(null, null));

        return $kept;
    }

    public function test_their_gender_is_saved_when_ticked_and_filled_in_next_time(): void
    {
        $kept = $this->genderStore();
        [$first, $second, $third] = [$this->makeOrganisation('First'), $this->makeOrganisation('Second'), $this->makeOrganisation('Third')];
        Sanctum::actingAs($user = $this->makeUser('user'));

        $data = $this->getJson(self::API.$first->uid)->assertOk()->assertJsonPath('response_schema.data.values.ask_gender', true)->json('response_schema.data');
        $ids = array_column($data['form']['fields'], 'id');
        $this->assertSame(['gender', 'ask_gender', 'save_gender'], array_slice($ids, array_search('gender', $ids, true), 3));

        $this->postJson(self::API.$first->uid, ['gender' => 'female'] + self::PERSON)->assertOk();
        $this->assertCount(0, $kept, 'not ticked');
        $this->postJson(self::API.$second->uid, ['gender' => 'female', 'save_gender' => true] + self::PERSON)->assertOk();
        $this->assertSame([$user->id => 'female'], $kept->getArrayCopy());
        // The answer is saved with the application as before; the tick box isn't an answer.
        $saved = Membership::query()->where('organisation_id', $second->id)->sole()->application_data;
        $this->assertSame('female', $saved['gender']);
        $this->assertArrayNotHasKey('save_gender', $saved);

        $this->getJson(self::API.$third->uid)->assertOk()
            ->assertJsonPath('response_schema.data.values.gender', 'female')
            ->assertJsonMissingPath('response_schema.data.values.ask_gender');
        // A member's own details form doesn't ask.
        $slug = \Iquesters\Community\Support\ApplicationForm::detailsSlugFor($third);
        $this->assertStringNotContainsString('save_gender', (string) json_encode($this->openedForm($slug)));
    }

    public function test_an_app_sends_the_proof_file_with_the_form_as_multipart(): void
    {
        Storage::fake(MembershipService::PROOF_DISK);
        $organisation = $this->makeOrganisation('TTV Alumni');
        Sanctum::actingAs($this->makeUser('user'));

        $this->getJson(self::API.$organisation->uid)->assertOk()
            ->assertJsonPath('response_schema.data.file_fields', ['proof__proof_document']);

        // As the app sends it: multipart, nested fields as school_records[0][level], true as 1.
        $person = ['accept_terms' => '1'] + self::PERSON;
        $this->post(self::API.$organisation->uid, $person + [
            'proof__proof_document' => UploadedFile::fake()->create('id.pdf', 10, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertOk()
            ->assertJsonPath('response_schema.data.status', 'under_review');

        $proof = Membership::query()->sole()->proofs()->where('field', 'proof_document')->sole();
        Storage::disk(MembershipService::PROOF_DISK)->assertExists($proof->file_path);

        // A file of a type not allowed: the error under that field.
        Membership::query()->delete();
        $this->post(self::API.$organisation->uid, $person + [
            'proof__proof_document' => UploadedFile::fake()->create('notes.txt', 1, 'text/plain'),
        ], ['Accept' => 'application/json'])->assertStatus(422)
            ->assertJsonValidationErrors('proof__proof_document', 'response_schema.errors');
    }

    public function test_a_paid_membership_gives_an_order_to_pay_and_may_change_before_paying(): void
    {
        $organisation = $this->makeOrganisation('TTV Alumni');
        Product::create(['organisation_id' => $organisation->id, 'name' => 'Membership 2027', 'type' => 'membership', 'kind' => 'virtual', 'price' => 300, 'currency' => 'INR',
            'validity' => Product::VALIDITY_FIXED, 'valid_from' => '2027-01-01', 'valid_until' => '2027-12-31']);
        $donation = Product::create(['organisation_id' => $organisation->id, 'name' => 'Donation', 'type' => 'donation', 'kind' => 'virtual', 'price' => 10, 'currency' => 'INR', 'custom_amount' => true, 'min_amount' => 10]);
        $donation->setMetaValue(Product::META_OFFER_WITH_EVERY_ORDER, '1');
        $donation->setMetaValue(Product::META_DONATION_AMOUNTS, '100, 200, 500');
        Sanctum::actingAs($this->makeUser('user'));

        $this->getJson(self::API.$organisation->uid)->assertOk()
            ->assertJsonPath('response_schema.data.paid', true)
            ->assertJsonPath('response_schema.data.price', 300)
            ->assertJsonPath('response_schema.data.form.submit_label', 'Continue to payment');

        $orderUid = $this->postJson(self::API.$organisation->uid, ['donation_choice' => '200'] + self::PERSON)->assertOk()
            ->assertJsonPath('response_schema.data.status', 'to_pay')
            ->assertJsonPath('response_schema.data.to_pay', true)
            ->json('response_schema.data.order_uid');
        $this->assertSame('500.00', (string) Order::query()->where('uid', $orderUid)->value('total'));

        // Waiting for payment: the form again to change it, with the donation as given.
        $this->getJson(self::API.$organisation->uid)
            ->assertJsonPath('response_schema.data.status', 'to_pay')
            ->assertJsonPath('response_schema.data.order_uid', $orderUid)
            ->assertJsonPath('response_schema.data.changing', true)
            ->assertJsonPath('response_schema.data.values.donation_choice', '200');
        $this->postJson(self::API.$organisation->uid, ['donation_choice' => 'none'] + self::PERSON)->assertOk()
            ->assertJsonPath('response_schema.data.order_uid', $orderUid);
        $this->assertSame('300.00', (string) Order::query()->where('uid', $orderUid)->value('total'));
    }

    public function test_my_communities_lists_where_they_stand_and_how_long_each_is_good_for(): void
    {
        $this->travelTo('2027-03-10 10:00:00');
        $user = $this->makeUser('user');
        $ttv = $this->makeOrganisation('TTV Alumni');
        $chess = $this->makeOrganisation('Chess Circle');
        $runners = $this->makeOrganisation('Runners');
        $old = $this->makeOrganisation('Old School');
        $refused = $this->makeOrganisation('Not In');
        $product = Product::create(['organisation_id' => $ttv->id, 'name' => 'Membership 2027', 'type' => 'membership', 'kind' => 'virtual', 'price' => 300, 'currency' => 'INR',
            'validity' => Product::VALIDITY_FIXED, 'valid_from' => '2027-01-01', 'valid_until' => '2027-12-31']);
        $member = fn ($organisation, $status = Membership::STATUS_APPROVED) => Membership::create([
            'organisation_id' => $organisation->id, 'user_id' => $user->id, 'status' => $status,
            'decided_at' => $status === Membership::STATUS_APPROVED ? now() : null,
        ]);
        $period = fn ($membership, $from, $until, $productId = null) => MembershipPeriod::create([
            'organisation_id' => $membership->organisation_id, 'membership_id' => $membership->id, 'user_id' => $user->id,
            'product_id' => $productId, 'valid_from' => $from, 'valid_until' => $until, 'amount' => 300,
        ]);
        // This year's, and next year's bought already.
        $paid = $member($ttv);
        $period($paid, '2027-01-01', '2027-12-31', $product->id);
        $period($paid, '2028-01-01', '2028-12-31', $product->id);
        $member($chess);
        $member($runners, Membership::STATUS_APPLIED);
        $period($member($old), '2026-01-01', '2026-12-31');
        $member($refused, Membership::STATUS_REJECTED);

        $this->getJson('/api/community/v1/me/memberships')->assertUnauthorized();
        Sanctum::actingAs($user);
        $items = collect($this->getJson('/api/community/v1/me/memberships')->assertOk()
            ->json('response_schema.data.memberships'))->keyBy('organisation.name');

        // Members first (by name), then the one being checked, then the ended one; not the refused one.
        $this->assertSame(['Chess Circle', 'TTV Alumni', 'Runners', 'Old School'], $items->keys()->all());
        $this->assertSame(['name' => 'Membership 2027', 'from' => '2027-01-01', 'until' => '2027-12-31', 'state' => 'active', 'days_left' => 296], $items['TTV Alumni']['validity']);
        $this->assertSame('2028-12-31', $items['TTV Alumni']['next']['until']);
        $this->assertSame($ttv->uid, $items['TTV Alumni']['organisation']['uid']);
        $this->assertSame('no_end', $items['Chess Circle']['validity']['state']);
        $this->assertSame(['under_review', null], [$items['Runners']['status'], $items['Runners']['validity']]);
        $this->assertSame(['member', 'expired', '2026-12-31'], [$items['Old School']['status'], $items['Old School']['validity']['state'], $items['Old School']['validity']['until']]);
    }

    public function test_an_unknown_organisation_and_signed_out(): void
    {
        $organisation = $this->makeOrganisation('TTV Alumni');
        $this->getJson(self::API.$organisation->uid)->assertUnauthorized();

        Sanctum::actingAs($this->makeUser('user'));
        $this->getJson(self::API.'01HZZZZZZZZZZZZZZZZZZZZZZZ')->assertNotFound();
    }
}
