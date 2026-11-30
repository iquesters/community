<?php

namespace Iquesters\Community\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Iquesters\Commerce\Models\Order;
use Iquesters\Commerce\Models\Product;
use Iquesters\Commerce\Services\OrderService;
use Iquesters\Community\Models\Membership;
use Iquesters\Community\Support\ApplicationForm;
use Iquesters\Community\Support\MembershipPurchase;
use Iquesters\Community\Tests\TestCase;

/**
 * A paid membership: one form (details, the membership's price, a donation, the total),
 * then the order and the pay page; paying approves it; an admin can't approve before.
 * Free membership (or no pay page): the application waits for an admin, as before.
 */
class PaidMembershipTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // The payment module's pay page (not installed in these tests).
        Route::middleware('web')->get('pay/{uid}', fn () => 'pay')->name('payment.pay');
        app('router')->getRoutes()->refreshNameLookups();
    }

    private function products($organisation, float $price = 300): void
    {
        Product::create(['organisation_id' => $organisation->id, 'name' => 'Membership 2027', 'type' => 'membership', 'kind' => 'virtual', 'price' => $price, 'currency' => 'INR',
            'validity' => Product::VALIDITY_FIXED, 'valid_from' => '2027-01-01', 'valid_until' => '2027-12-31']);
        $donation = Product::create(['organisation_id' => $organisation->id, 'name' => 'Donation', 'type' => 'donation', 'kind' => 'virtual', 'price' => 10, 'currency' => 'INR', 'custom_amount' => true, 'min_amount' => 10]);
        $donation->setMetaValue(Product::META_OFFER_WITH_EVERY_ORDER, '1');
        $donation->setMetaValue(Product::META_DONATION_AMOUNTS, '100, 200, 500');
    }

    private function apply(array $data = [])
    {
        return $this->postJson('/community/membership', $data + [
            'name' => 'Ann Roy', 'email' => 'ann@example.test', 'phone_code' => '+91', 'phone' => '9800000001',
            'school_records' => [['level' => 'icse', 'year' => 2003]], 'accept_terms' => '1',
        ]);
    }

    public function test_paying_approves_a_paid_membership_and_an_admin_cannot_before(): void
    {
        $organisation = $this->makeOrganisation();
        $this->products($organisation);
        $user = $this->makeUser('user');
        $this->actingAs($user);

        // One form: details, then the membership's price, the donation buttons and the total.
        $this->assertTrue(MembershipPurchase::paid($organisation));
        $this->get('/community/membership?organisation='.$organisation->uid)->assertOk();
        $schema = json_decode(DB::table('form_schemas')->where('slug', ApplicationForm::slugFor($organisation))->value('schema'), true);
        $fields = collect($schema['fields'])->keyBy('id');
        $this->assertStringContainsString('Membership 2027, valid 1 Jan 2027 – 31 Dec 2027: ₹300', $fields['membership_offer']['description']);
        $this->assertSame(['100', '200', '500', 'other', 'none'], array_column($fields['donation_choice']['options'], 'value'));
        $this->assertTrue($fields->has('summary'));
        $this->assertSame('Continue to payment', $schema['submitButtonLabel']);

        // Sent: the application and its order (membership + donation), then the pay page.
        $response = $this->apply(['donation_choice' => '200'])->assertOk();
        $membership = Membership::query()->sole();
        $order = Order::query()->with('lines')->sole();
        $this->assertSame([Membership::STATUS_APPLIED, '500.00', MembershipPurchase::REF_TYPE], [$membership->status, (string) $order->total, $order->ref_type]);
        $this->assertSame('together', $order->lines->firstWhere('product_type', 'membership')->meta['approval']);
        $this->assertStringContainsString('/pay/'.$order->uid, $response->json('redirect_url'));

        // The page: waiting for the payment (not "waiting for a decision"), Pay now and Change membership.
        $this->get('/community/membership?organisation='.$organisation->uid)->assertOk()
            ->assertSee('Waiting for your payment')->assertDontSee('Your application is waiting for a decision.')
            ->assertSee('Change membership');

        // An admin can't approve it before the payment; the list says so.
        $admin = $this->makeUser('super-admin');
        $this->actingAs($admin)->postJson("/community/applications/{$membership->uid}/decision", ['decision' => 'approve'])
            ->assertStatus(422)->assertJsonPath('message', 'Waiting for payment ('.$order->reference.'): the membership is approved automatically once the payment is verified.');
        $row = collect($this->actingAs($admin)->getJson('/community/applications/data')->json('response_schema.data'))->firstWhere('uid', $membership->uid);
        $this->assertSame('Waiting for payment', $row['status_label']);
        $this->assertSame(Membership::STATUS_APPLIED, $membership->fresh()->status);

        // Change before paying: the form filled in; the same order with the new donation.
        $this->actingAs($user)->get('/community/membership?organisation='.$organisation->uid.'&change=1')->assertOk()
            ->assertSee('Change your membership')
            ->assertViewHas('formData', fn ($d) => ($d['donation_choice'] ?? null) === '200');
        $this->apply(['donation_choice' => 'other', 'donation' => 50])->assertOk();
        $this->assertSame(1, Order::query()->count());
        $this->assertSame('350.00', (string) $order->fresh()->total);

        // Paid (verified): a member, no admin decision needed.
        app(OrderService::class)->markPaid($order->fresh(), 'Verified', $admin->id);
        $this->assertSame(Membership::STATUS_APPROVED, $membership->fresh()->status);
    }

    public function test_a_free_membership_still_waits_for_an_admin(): void
    {
        $organisation = $this->makeOrganisation();
        $this->products($organisation, 0);
        $this->actingAs($this->makeUser('user'));

        $this->assertFalse(MembershipPurchase::paid($organisation));
        $this->get('/community/membership?organisation='.$organisation->uid)->assertOk();
        $fields = collect(json_decode(DB::table('form_schemas')->where('slug', ApplicationForm::slugFor($organisation))->value('schema'), true)['fields'])->keyBy('id');
        $this->assertFalse($fields->has('membership_offer'));

        $this->apply()->assertOk()->assertJsonPath('redirect_url', url('/community/membership'));
        $this->assertSame(0, Order::query()->count());
        $this->get('/community/membership?organisation='.$organisation->uid)->assertOk()->assertSee('Your application is waiting for a decision.');

        $membership = Membership::query()->sole();
        $this->actingAs($this->makeUser('super-admin'))->postJson("/community/applications/{$membership->uid}/decision", ['decision' => 'approve'])->assertOk();
        $this->assertSame(Membership::STATUS_APPROVED, $membership->fresh()->status);
    }
}
