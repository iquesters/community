<?php

namespace Iquesters\Community\Tests\Feature;

use Iquesters\Commerce\Models\Product;
use Iquesters\Commerce\Services\OrderService;
use Iquesters\Community\Services\Membership\MembershipService;
use Iquesters\Community\Support\JoinButton;
use Iquesters\Community\Tests\TestCase;
use Iquesters\Organisation\Support\OrganisationProfile;

/** The membership button on an organisation's public page, for whoever is looking. */
class JoinButtonTest extends TestCase
{
    public function test_the_button_follows_where_the_viewer_stands(): void
    {
        $organisation = $this->makeOrganisation();
        $organisation->setMetaValue(OrganisationProfile::PUBLIC_PAGE, '1');
        $form = '/community/membership?organisation='.$organisation->uid;

        // Not signed in: Join as member → the form with this organisation (signing in first).
        $this->get('/o/'.$organisation->uid)->assertOk()->assertSee('Join as member')->assertSee(e(url($form)), false)
            ->assertSee('Sign in or sign up, then fill in the form.');
        $this->getJson($form)->assertUnauthorized(); // signs in first; then back to the form (the intended page)

        // Signed in, never applied: Join as member.
        $user = $this->makeUser('user');
        $this->assertSame('Join as member', JoinButton::for($organisation, $user)['label']);

        // Registered for an event with membership, not paid yet: under review, to the pay page.
        $product = Product::create(['organisation_id' => $organisation->id, 'name' => 'Membership 2027', 'type' => 'membership', 'price' => 300, 'currency' => 'INR']);
        $orders = app(OrderService::class);
        $order = $orders->create($organisation, ['user_id' => $user->id, 'name' => 'Rahul'], [['product' => $product, 'meta' => ['person' => 'Rahul', 'user_id' => $user->id, 'role' => 'registrant']]]);
        $button = JoinButton::for($organisation, $user);
        $this->assertSame(['Membership under review', 'muted'], [$button['label'], $button['variant']]);
        $this->assertStringContainsString($order->reference, $button['note']);
        $orders->cancel($order->fresh(), 'test', $user->id);

        // Applied, waiting for the admins: under review.
        $service = app(MembershipService::class);
        $membership = $service->apply($user, $organisation, ['name' => 'Rahul Sen', 'school_records' => [['level' => 'icse', 'year' => 2003]]]);
        $this->assertSame('Membership under review', JoinButton::for($organisation, $user)['label']);
        $this->actingAs($user)->get('/o/'.$organisation->uid)->assertOk()->assertSee('Membership under review')->assertDontSee('Join as member');

        // Approved: You're a member.
        $service->approve($membership, $this->makeUser('super-admin')->id);
        $this->assertSame(["You're a member", 'success'], [JoinButton::for($organisation, $user)['label'], JoinButton::for($organisation, $user)['variant']]);

        // Rejected before: they may apply again.
        $other = $this->makeUser('user');
        $service->reject($service->apply($other, $organisation, ['name' => 'Bina Das', 'school_records' => [['level' => 'icse', 'year' => 2004]]]), $this->makeUser('super-admin')->id, 'Not found in the records');
        $this->assertSame('Join as member', JoinButton::for($organisation, $other)['label']);
    }
}
