<?php

namespace Iquesters\Community\Tests\Feature;

use Iquesters\Commerce\Models\Order;
use Iquesters\Commerce\Models\OrderLine;
use Iquesters\Commerce\Models\Product;
use Iquesters\Commerce\Services\OrderService;
use Iquesters\Community\Dashboard\MembershipCard;
use Iquesters\Community\Database\Seeders\CommunitySeeder;
use Iquesters\Community\Enums\Module;
use Iquesters\Community\Models\MemberRecord;
use Iquesters\Community\Models\Membership;
use Iquesters\Community\Models\MembershipPeriod;
use Iquesters\Community\Support\AutoMembership;
use Iquesters\Community\Support\MembershipPurchase;
use Iquesters\Community\Support\OrganisationResolver;
use Iquesters\Community\Tests\TestCase;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Notifications\Support\Alerts;
use Iquesters\Organisation\Models\Organisation;

/** Paid membership lines (commerce OrderPaid) → membership periods and memberships. */
class OrderMembershipsTest extends TestCase
{
    private function membershipProduct(Organisation $organisation): Product
    {
        return Product::create([
            'organisation_id' => $organisation->id,
            'name' => 'TTVians membership 2027',
            'type' => 'membership',
            'price' => 300,
            'currency' => 'INR',
            'validity' => Product::VALIDITY_FIXED,
            'valid_from' => '2027-01-01',
            'valid_until' => '2027-12-31',
        ]);
    }

    /** One membership line per person (meta as the event module writes it), paid. */
    private function paidOrder(Organisation $organisation, array $people, ?int $buyerId = null)
    {
        $product = $this->membershipProduct($organisation);
        $orders = app(OrderService::class);
        $order = $orders->create($organisation, ['user_id' => $buyerId, 'name' => $people[0]['person'] ?? null], array_map(fn ($meta) => ['product' => $product, 'meta' => $meta], $people));

        return $orders->markPaid($order, 'Verified', $this->makeUser()->id);
    }

    public function test_paying_with_together_approves_the_registrant_and_records_the_period(): void
    {
        $organisation = $this->makeOrganisation();
        $user = $this->makeUser();

        $this->paidOrder($organisation, [['person' => 'Rahul Sen', 'email' => 'rahul@example.test', 'gender' => 'Male', 'user_id' => $user->id, 'role' => 'registrant', 'approval' => 'together']], $user->id);

        $membership = Membership::query()->where('user_id', $user->id)->sole();
        $this->assertSame(Membership::STATUS_APPROVED, $membership->status);
        $this->assertSame('male', $membership->memberRecord->getMetaValue('gender'));
        $period = MembershipPeriod::query()->sole();
        $this->assertSame([$membership->id, '2027-01-01', '2027-12-31', '300.00'], [$period->membership_id, $period->valid_from->toDateString(), $period->valid_until->toDateString(), $period->amount]);
        $this->assertTrue($user->fresh()->hasRole('member'));
    }

    public function test_school_details_given_when_registering_reach_the_member_record(): void
    {
        $organisation = $this->makeOrganisation();
        $user = $this->makeUser();
        // As the event module sends them: what the member completed at the school.
        $details = ['school_records' => [['level' => 'icse', 'year' => 2003, 'class_left' => null, 'stream' => null]]];

        $this->paidOrder($organisation, [['person' => 'Rahul Sen', 'email' => 'rahul@example.test', 'user_id' => $user->id, 'role' => 'registrant', 'approval' => 'together', 'member_details' => $details]], $user->id);

        $record = Membership::query()->where('user_id', $user->id)->sole()->memberRecord;
        $this->assertSame([['icse', 2003]], $record->schoolRecords->map(fn ($r) => [$r->level, $r->year])->all());
    }

    public function test_a_donation_with_the_membership_when_the_organisation_offers_one(): void
    {
        $organisation = $this->makeOrganisation();
        $user = $this->makeUser();
        $this->membershipProduct($organisation);
        $donation = Product::create(['organisation_id' => $organisation->id, 'name' => 'Donation', 'type' => 'donation', 'kind' => 'virtual', 'price' => 1, 'currency' => 'INR', 'custom_amount' => true, 'min_amount' => 1]);

        // Not offered with every order: refused.
        $this->actingAs($user)->postJson('/community/membership/'.$organisation->uid.'/pay', ['donation' => 100])
            ->assertStatus(422)->assertJsonPath('message', 'Donations are not taken with the membership.');

        $donation->setMetaValue(Product::META_OFFER_WITH_EVERY_ORDER, '1');
        // Within the donation's limits: no negative, and not under its minimum (₹50 here).
        $donation->update(['min_amount' => 50]);
        $this->actingAs($user)->postJson('/community/membership/'.$organisation->uid.'/pay', ['donation' => -5])->assertStatus(422)->assertJsonValidationErrors('donation');
        $this->actingAs($user)->postJson('/community/membership/'.$organisation->uid.'/pay', ['donation' => 20])
            ->assertStatus(422)->assertJsonPath('errors.donation.0', 'A donation is ₹50 or more (or leave it empty).');
        $this->actingAs($user)->postJson('/community/membership/'.$organisation->uid.'/pay', ['donation' => 100])->assertOk();
        $order = Order::query()->sole();
        $this->assertSame(['400.00', ['membership', 'donation']], [$order->total, $order->lines->pluck('product_type')->all()]);
    }

    public function test_a_membership_being_paid_shows_instead_of_apply(): void
    {
        $this->seed(CommunitySeeder::class);
        // Single mode: the default organisation (the seeder's).
        $organisation = OrganisationResolver::default();
        $user = $this->makeUser();
        $product = $this->membershipProduct($organisation);
        $card = app(MembershipCard::class);
        $this->assertStringContainsString('Apply for membership', (string) $card->render($user));

        // Registered for an event with the membership; not paid yet.
        $orders = app(OrderService::class);
        $order = $orders->create($organisation, ['user_id' => $user->id, 'name' => 'Rahul'], [['product' => $product, 'meta' => ['person' => 'Rahul', 'user_id' => $user->id, 'role' => 'registrant', 'approval' => 'together']]]);
        $html = (string) $card->render($user);
        $this->assertStringContainsString('is in your order', $html);
        $this->assertStringContainsString('waiting for your payment', $html);
        $this->assertStringNotContainsString('Apply for membership', $html);
        // The membership page: no application form meanwhile.
        $this->actingAs($user)->get('/community/membership?organisation='.$organisation->uid)->assertOk()
            ->assertSee('No need to apply')->assertSee($order->reference);

        // Multiple organisations: no "Apply" next to the membership being paid either.
        ConfProvider::from(Module::COMMUNITY)->update(['organisation_mode' => 'multiple']);
        ConfProvider::forget();
        $html = (string) $card->render($user);
        $this->assertStringContainsString('is in your order', $html);
        $this->assertStringNotContainsString('Apply for membership', $html);
        ConfProvider::from(Module::COMMUNITY)->update(['organisation_mode' => 'single']);
        ConfProvider::forget();

        // A guest's membership (their email on the line) counts too.
        $guest = $this->makeUser();
        $orders->create($organisation, ['user_id' => $user->id, 'name' => 'Rahul'], [['product' => $product, 'meta' => ['person' => 'Priya', 'email' => mb_strtoupper($guest->email), 'role' => 'guest']]]);
        $this->assertStringContainsString('is in your order', (string) $card->render($guest));

        // Paid: the membership itself.
        $orders->markPaid($order, 'Verified', $this->makeUser()->id);
        $html = (string) $card->render($user->fresh());
        $this->assertStringNotContainsString('is in your order', $html);
        $this->assertSame(Membership::STATUS_APPROVED, Membership::query()->where('user_id', $user->id)->sole()->status);
        // How long it lasts: the product's name and the period.
        $this->assertStringContainsString('TTVians membership 2027:', $html);
        $this->assertStringContainsString('1 Jan 2027 – 31 Dec 2027', $html);

        // Multiple organisations: "Join another organisation" only while there is one they haven't joined.
        ConfProvider::from(Module::COMMUNITY)->update(['organisation_mode' => 'multiple']);
        ConfProvider::forget();
        Organisation::query()->where('id', '!=', $organisation->id)->update(['status' => 'inactive']);
        $this->assertStringNotContainsString('Apply for membership', (string) $card->render($user->fresh()));
        $this->makeOrganisation();
        $this->assertStringContainsString('Apply for membership', (string) $card->render($user->fresh()));
        ConfProvider::from(Module::COMMUNITY)->update(['organisation_mode' => 'single']);
        ConfProvider::forget();
    }

    public function test_separate_leaves_the_application_for_an_admin(): void
    {
        $organisation = $this->makeOrganisation();
        $user = $this->makeUser();

        $this->paidOrder($organisation, [['person' => 'Rahul Sen', 'user_id' => $user->id, 'role' => 'registrant', 'approval' => 'separate']], $user->id);

        $membership = Membership::query()->where('user_id', $user->id)->sole();
        $this->assertSame(Membership::STATUS_APPLIED, $membership->status);
        $this->assertSame($membership->id, MembershipPeriod::query()->sole()->membership_id);
    }

    public function test_an_existing_member_keeps_their_membership(): void
    {
        $organisation = $this->makeOrganisation();
        $user = $this->makeUser();
        $this->paidOrder($organisation, [['person' => 'Rahul', 'user_id' => $user->id, 'role' => 'registrant', 'approval' => 'together']], $user->id);
        $membership = Membership::query()->sole();

        // Paying the next period.
        $this->paidOrder($organisation, [['person' => 'Rahul', 'user_id' => $user->id, 'role' => 'registrant', 'approval' => 'together']], $user->id);

        $this->assertSame(1, Membership::query()->count());
        $this->assertSame([$membership->id, $membership->id], MembershipPeriod::query()->pluck('membership_id')->all());
    }

    public function test_only_their_own_unpaid_lines_are_loaded(): void
    {
        $organisation = $this->makeOrganisation();
        $user = $this->makeUser();
        $user->forceFill(['email' => 'Rahul@Example.test'])->save();
        $product = $this->membershipProduct($organisation);
        $order = fn (array $meta) => app(OrderService::class)->create($organisation, ['name' => 'A'], [['product' => $product, 'meta' => $meta]]);
        // Other people's, theirs by account, and theirs on a guest's line (by email, any letters).
        foreach (range(1, 4) as $i) {
            $order(['user_id' => $user->id + $i, 'email' => "other{$i}@example.test"]);
        }
        $order(['email' => null]);
        $mine = $order(['user_id' => $user->id]);
        $guest = $order(['email' => 'RAHUL@example.test']);

        $loaded = [];
        OrderLine::retrieved(function (OrderLine $line) use (&$loaded) {
            $loaded[] = $line->order_id;
        });
        $open = MembershipPurchase::openOrders($user);
        $this->assertSame([$guest->id, $mine->id], $loaded);
        $this->assertSame([$organisation->id => $guest->id], $open->map(fn ($o) => $o['order']->id)->all());

        // Without an email, by account only.
        $user->forceFill(['email' => null]);
        $this->assertSame($mine->id, MembershipPurchase::inOpenOrder($user, $organisation)['order']->id);
    }

    public function test_an_alumnus_guest_without_an_account_is_linked_when_they_sign_in(): void
    {
        $organisation = $this->makeOrganisation();
        $buyer = $this->makeUser();

        $this->paidOrder($organisation, [
            ['person' => 'Rahul', 'user_id' => $buyer->id, 'role' => 'registrant', 'approval' => 'together'],
            ['person' => 'Priya Sen', 'email' => 'Priya@Example.test', 'phone' => '98000 00002', 'gender' => 'Female', 'role' => 'guest', 'approval' => 'together'],
        ], $buyer->id);

        $record = MemberRecord::query()->where('source', MemberRecord::SOURCE_EVENT)->sole();
        $this->assertSame(['Priya Sen', 'priya@example.test', null, 'female'], [$record->name, $record->email, $record->user_id, $record->getMetaValue('gender')]);
        $guestPeriod = MembershipPeriod::query()->where('member_record_id', $record->id)->sole();
        $this->assertNull($guestPeriod->membership_id);

        // Priya signs up and verifies her email: she is a member, and the period is hers.
        $priya = $this->makeUser();
        $priya->forceFill(['email' => 'priya@example.test', 'email_verified_at' => now()])->save();
        AutoMembership::check($priya);

        $membership = Membership::query()->where('user_id', $priya->id)->sole();
        $this->assertSame(Membership::STATUS_APPROVED, $membership->status);
        $this->assertSame([$membership->id, $priya->id], [$guestPeriod->fresh()->membership_id, (int) $guestPeriod->fresh()->user_id]);
    }

    public function test_a_guest_with_a_verified_account_gets_their_own_membership(): void
    {
        $organisation = $this->makeOrganisation();
        $buyer = $this->makeUser();
        $priya = $this->makeUser();
        $priya->forceFill(['email' => 'priya@example.test', 'email_verified_at' => now()])->save();

        $this->paidOrder($organisation, [
            ['person' => 'Rahul', 'user_id' => $buyer->id, 'role' => 'registrant', 'approval' => 'together'],
            ['person' => 'Priya Sen', 'email' => 'priya@example.test', 'role' => 'guest', 'approval' => 'together'],
        ], $buyer->id);

        $this->assertSame(Membership::STATUS_APPROVED, Membership::query()->where('user_id', $priya->id)->sole()->status);
        $this->assertSame(2, Membership::query()->where('status', Membership::STATUS_APPROVED)->count());
    }

    public function test_a_member_pays_the_membership_on_its_own(): void
    {
        $organisation = $this->makeOrganisation();
        $user = $this->makeUser();
        $product = $this->membershipProduct($organisation);

        $first = $this->actingAs($user)->postJson('/community/membership/'.$organisation->uid.'/pay')->assertOk()->assertJsonPath('success', true);
        $order = Order::query()->sole();
        $this->assertSame(['MEM-0001', '300.00', $product->id], [$order->reference, $order->total, $order->lines->first()->product_id]);
        $this->assertSame('separate', $order->lines->first()->meta['approval']);

        // Again: the same unpaid order, not a second one.
        $this->actingAs($user)->postJson('/community/membership/'.$organisation->uid.'/pay')->assertOk();
        $this->assertSame(1, Order::query()->count());

        app(OrderService::class)->markPaid($order, 'Verified', $this->makeUser()->id);
        $this->assertSame($user->id, (int) MembershipPeriod::query()->sole()->user_id);
        $this->actingAs($user)->postJson('/community/membership/'.$organisation->uid.'/pay')->assertStatus(422)->assertJsonPath('message', 'You have already paid this membership.');
    }

    public function test_a_closed_organisation_sells_its_membership_to_its_members_only(): void
    {
        $organisation = $this->makeOrganisation();
        $this->membershipProduct($organisation);
        $service = app(\Iquesters\Community\Services\Membership\MembershipService::class);
        $service->approve($service->apply($member = $this->makeUser(), $organisation, ['name' => 'Rahul Sen', 'school_records' => [['level' => 'icse', 'year' => 2003]]]), null);
        $organisation->setMetaValue(\Iquesters\Community\Support\Joining::META, 'no');

        $this->actingAs($this->makeUser())->postJson('/community/membership/'.$organisation->uid.'/pay')->assertNotFound();
        $this->assertSame(0, Order::query()->count());
        $this->actingAs($member)->postJson('/community/membership/'.$organisation->uid.'/pay')->assertOk();
    }

    public function test_paid_online_with_no_admin_the_membership_is_approved_by_the_system(): void
    {
        $organisation = $this->makeOrganisation();
        $user = $this->makeUser();
        $orders = app(OrderService::class);
        $order = $orders->create($organisation, ['user_id' => $user->id, 'name' => 'Rahul Sen'], [['product' => $this->membershipProduct($organisation), 'meta' => ['person' => 'Rahul Sen', 'email' => 'rahul@example.test', 'gender' => 'Male', 'user_id' => $user->id, 'role' => 'registrant', 'approval' => 'together']]]);

        $this->actingAs($user);
        $orders->markPaid($order, 'Paid online', null);

        $membership = Membership::query()->where('user_id', $user->id)->sole();
        $this->assertSame(Membership::STATUS_APPROVED, $membership->status);
        // Nobody confirmed it: the system (0), even when someone is signed in.
        $this->assertNull($membership->decided_by);
        $this->assertSame('0', (string) $membership->updated_by);
        $this->assertSame('0', (string) $membership->memberRecord->created_by);
    }

    public function test_paid_online_the_system_links_a_record_that_is_there_already(): void
    {
        $organisation = $this->makeOrganisation();
        $user = $this->makeUser();
        $record = MemberRecord::create(['organisation_id' => $organisation->id, 'name' => 'Rahul Sen', 'email' => 'rahul@example.test', 'source' => MemberRecord::SOURCE_REGISTRATION, 'status' => 'active', 'created_by' => 0, 'updated_by' => $user->id]);
        $orders = app(OrderService::class);
        $order = $orders->create($organisation, ['user_id' => $user->id, 'name' => 'Rahul Sen'], [['product' => $this->membershipProduct($organisation), 'meta' => ['person' => 'Rahul Sen', 'email' => 'rahul@example.test', 'user_id' => $user->id, 'role' => 'registrant', 'approval' => 'together']]]);

        $this->actingAs($user);
        $orders->markPaid($order, 'Paid online', null);

        $this->assertSame($user->id, (int) $record->fresh()->user_id);
        $this->assertSame('0', (string) $record->fresh()->updated_by);
    }

    public function test_paid_online_for_someone_without_an_account_makes_their_record(): void
    {
        $orders = app(OrderService::class);
        $organisation = $this->makeOrganisation();
        $order = $orders->create($organisation, ['name' => 'Mita Sen'], [['product' => $this->membershipProduct($organisation), 'meta' => ['person' => 'Mita Sen', 'email' => 'mita@example.test', 'role' => 'guest']]]);

        $orders->markPaid($order, 'Paid online', null);

        $this->assertSame('0', (string) MemberRecord::query()->where('email', 'mita@example.test')->sole()->created_by);
    }

    public function test_a_paid_membership_that_fails_raises_an_alert_and_keeps_the_payment(): void
    {
        require_once __DIR__.'/../Fixtures/Alerts.php';
        Alerts::$raised = [];
        $orders = app(OrderService::class);
        $organisation = $this->makeOrganisation();
        $user = $this->makeUser();
        $order = $orders->create($organisation, ['user_id' => $user->id, 'name' => 'Rahul Sen'], [['product' => $this->membershipProduct($organisation), 'meta' => ['person' => 'Rahul Sen', 'user_id' => $user->id, 'role' => 'registrant', 'approval' => 'together']]]);
        MembershipPeriod::creating(fn () => throw new \RuntimeException('The database refused it'));

        try {
            $orders->markPaid($order, 'Paid online', null);
        } finally {
            MembershipPeriod::flushEventListeners();
            MembershipPeriod::clearBootedModels();
        }

        $this->assertTrue($order->fresh()->isPaid());
        [$alert] = Alerts::$raised;
        $this->assertSame('A paid membership was not created', $alert['title']);
        $this->assertSame($order->reference, $alert['details']['Order']);
        $this->assertStringNotContainsString('Rahul', json_encode($alert));
    }
}
