<?php

namespace Iquesters\Community\Tests\Feature;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Iquesters\Commerce\Models\Order;
use Iquesters\Commerce\Models\Product;
use Iquesters\Community\Enums\Module;
use Iquesters\Community\Models\Membership;
use Iquesters\Community\Services\Membership\MembershipService;
use Iquesters\Community\Support\CommunityForms;
use Iquesters\Community\Tests\TestCase;
use Iquesters\Foundation\Support\ConfProvider;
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

    public function test_an_unknown_organisation_and_signed_out(): void
    {
        $organisation = $this->makeOrganisation('TTV Alumni');
        $this->getJson(self::API.$organisation->uid)->assertUnauthorized();

        Sanctum::actingAs($this->makeUser('user'));
        $this->getJson(self::API.'01HZZZZZZZZZZZZZZZZZZZZZZZ')->assertNotFound();
    }
}
