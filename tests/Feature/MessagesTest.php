<?php

namespace Iquesters\Community\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Iquesters\Commerce\Models\Order;
use Iquesters\Commerce\Models\Product;
use Iquesters\Commerce\Services\OrderService;
use Iquesters\Community\Models\MemberRecord;
use Iquesters\Community\Models\Membership;
use Iquesters\Community\Models\MembershipPeriod;
use Iquesters\Community\Services\Membership\MembershipService;
use Iquesters\Community\Support\AutoMembership;
use Iquesters\Community\Support\MembershipPurchase;
use Iquesters\Community\Tests\TestCase;
use Iquesters\Foundation\Support\Hook;
use Iquesters\Foundation\Support\Messages;
use Iquesters\Organisation\Models\Organisation;

/** The hooks community fires, and the messages it declares on them: who gets which, saying what. */
class MessagesTest extends TestCase
{
    private const APPLICATION = ['name' => 'Ann Roy', 'email' => 'ann@example.test', 'phone' => '9830012345', 'school_records' => [['level' => 'icse', 'year' => '1962']], 'accept_terms' => '1'];

    private Organisation $school;

    /** @var list<array{0: string, 1: mixed, 2: array}> hook, subject, data */
    private array $fired = [];

    /** @var list<array{0: string, 1: array, 2: array}> message, person, values */
    private array $messages = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->school = $this->makeOrganisation();
        // The payment module's pay page (not installed in these tests).
        Route::middleware('web')->get('pay/{uid}', fn () => 'pay')->name('payment.pay');
        app('router')->getRoutes()->refreshNameLookups();
    }

    /** From now on someone hears the hooks, as iquesters/notifications does. */
    private function listen(): void
    {
        Hook::listen('*', function ($subject, array $data, string $hook) {
            $this->fired[] = [$hook, $subject, $data];
            foreach (Messages::on($hook) as $key => $message) {
                if ($message['when'] && ! $message['when']($subject, $data)) {
                    continue;
                }
                $to = $message['to']($subject, $data);
                foreach (array_is_list($to) ? $to : [$to] as $person) {
                    $this->messages[] = [$key, $person, $message['values']($subject, $data, $person)];
                }
            }
        });
    }

    /** @return list<array{0: string, 1: array, 2: array}> the messages since the last time */
    private function messages(): array
    {
        return tap($this->messages, fn () => $this->messages = []);
    }

    private function values($user, array $more): array
    {
        return ['name' => $user->name, 'organisation' => 'TTVians', 'membership_url' => route('community.membership', ['organisation' => $this->school->uid])] + $more;
    }

    public function test_an_applicant_hears_what_happens_to_the_application(): void
    {
        $service = app(MembershipService::class);
        $admin = $this->makeUser('admin')->id;
        // Nobody listens (iquesters/notifications isn't installed): everything works.
        $service->apply($this->makeUser('user'), $this->school, self::APPLICATION, []);

        $this->listen();
        $user = $this->makeUser('user');
        // Their account has no mobile: the one on the application.
        $person = ['email' => $user->email, 'name' => $user->name, 'phone' => '+919830012345', 'user_id' => $user->id];
        $membership = $service->apply($user, $this->school, self::APPLICATION, []);
        $service->hold($membership, $admin, 'Please add your passing-out year.');
        $service->apply($user, $this->school, self::APPLICATION, []);
        $service->reject($membership->fresh(), $admin, 'Not in our records.');

        $this->assertSame(['community.membership.applied', 'community.membership.held', 'community.membership.applied', 'community.membership.rejected'], array_column($this->fired, 0));
        foreach ($this->fired as [, $subject]) {
            $this->assertTrue($membership->is($subject));
        }
        $this->assertEquals([
            ['membership.applied', $person, $this->values($user, ['note' => ''])],
            ['membership.on_hold', $person, $this->values($user, ['note' => 'Please add your passing-out year.'])],
            ['membership.applied', $person, $this->values($user, ['note' => ''])],
            ['membership.rejected', $person, $this->values($user, ['note' => 'Not in our records.'])],
        ], $this->messages());
    }

    public function test_a_new_member_is_welcomed_with_how_long_it_lasts(): void
    {
        $service = app(MembershipService::class);
        $this->listen();

        // Approved by an admin, paid before.
        $user = $this->makeUser('user');
        $membership = $service->apply($user, $this->school, self::APPLICATION, []);
        MembershipPeriod::create(['organisation_id' => $this->school->id, 'membership_id' => $membership->id, 'user_id' => $user->id, 'valid_from' => '2027-01-01', 'valid_until' => '2027-12-31', 'amount' => 300]);
        $this->messages();
        $service->approve($membership, $this->makeUser('admin')->id);
        $this->assertTrue($membership->is(end($this->fired)[1]));

        // Found in the school's records: theirs from the record, never paid.
        $found = $this->makeUser('user');
        $found->forceFill(['email' => 'bea@example.test', 'email_verified_at' => now()])->save();
        MemberRecord::create(['organisation_id' => $this->school->id, 'name' => 'Bea Das', 'email' => 'bea@example.test', 'phone' => '9830012346', 'source' => 'bulk_upload']);
        AutoMembership::check($found);

        $this->assertEquals([
            ['membership.approved', ['email' => $user->email, 'name' => $user->name, 'phone' => '+919830012345', 'user_id' => $user->id],
                $this->values($user, ['member_label' => 'Member', 'validity' => 'Valid 1 Jan 2027 – 31 Dec 2027.'])],
            ['membership.approved', ['email' => 'bea@example.test', 'name' => $found->name, 'phone' => '9830012346', 'user_id' => $found->id],
                $this->values($found, ['member_label' => 'Member', 'validity' => ''])],
        ], $this->messages());
    }

    public function test_buying_the_membership_asks_to_pay_and_paying_welcomes(): void
    {
        Product::create(['organisation_id' => $this->school->id, 'name' => 'Membership 2027', 'type' => 'membership', 'kind' => 'virtual', 'price' => 300, 'currency' => 'INR',
            'validity' => Product::VALIDITY_FIXED, 'valid_from' => '2027-01-01', 'valid_until' => '2027-12-31']);
        $user = $this->makeUser('user');
        $this->listen();

        MembershipPurchase::buy($user, $this->school);
        // Going back to the unpaid order asks nothing again.
        MembershipPurchase::buy($user, $this->school);
        $order = Order::query()->sole();
        $this->assertSame(['community.membership.ordered'], array_column($this->fired, 0));
        $this->assertTrue($order->is($this->fired[0][1]));
        $this->assertEquals([['membership.order_placed', ['email' => $user->email, 'name' => $user->name, 'phone' => null, 'user_id' => $user->id],
            ['name' => $user->name, 'organisation' => 'TTVians', 'membership' => 'Membership 2027', 'reference' => $order->reference, 'amount' => '₹300.00', 'pay_url' => route('payment.pay', $order->uid)]]], $this->messages());

        // The payment module marks it paid in its own transaction: heard after that, once.
        DB::transaction(function () use ($order) {
            app(OrderService::class)->markPaid($order, 'Verified', $this->makeUser()->id);
            $this->assertSame([], $this->messages());
        });
        $this->assertSame(Membership::STATUS_APPROVED, Membership::query()->sole()->status);
        $this->assertEquals([['membership.approved', ['email' => $user->email, 'name' => $user->name, 'phone' => null, 'user_id' => $user->id],
            $this->values($user, ['member_label' => 'Member', 'validity' => ''])]], $this->messages());
    }

    public function test_the_messages_are_on_by_email_and_which_are_recommended(): void
    {
        $messages = array_filter(Messages::all(), fn (array $message) => $message['module'] === 'community');

        $this->assertSame(['membership.approved', 'membership.applied', 'membership.on_hold', 'membership.rejected', 'membership.order_placed'], array_keys($messages));
        $this->assertSame([['email']], array_values(array_unique(array_column($messages, 'default'), SORT_REGULAR)));
        $recommended = fn (string $channel) => array_keys(array_filter($messages, fn (array $message) => in_array($channel, $message['recommended'], true)));
        $this->assertSame(['membership.approved'], $recommended('whatsapp'));
        // By email: all but the one that only says their application arrived.
        $this->assertSame(['membership.applied'], array_values(array_diff(array_keys($messages), $recommended('email'))));
    }
}
