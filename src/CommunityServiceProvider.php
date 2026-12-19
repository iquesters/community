<?php

namespace Iquesters\Community;

use Iquesters\Foundation\Support\PublicSite;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Verified;
use Illuminate\Support\Facades\Event;
use Iquesters\Community\Dashboard\MembershipCard;
use Iquesters\Community\Support\AutoMembership;
use Iquesters\Community\Support\OrderMemberships;
use Iquesters\Foundation\System\Providers\BaseServiceProvider;

class CommunityServiceProvider extends BaseServiceProvider
{
    // Routes (web + api.v1), views, migrations, the seeder command and the conf
    // are auto-detected by BaseServiceProvider.

    public function register(): void
    {
        parent::register();

        // The "Apply for membership" card on the user's dashboard (user-management
        // shows every service tagged "dashboard-cards").
        $this->app->singleton(MembershipCard::class);
        $this->app->tag([MembershipCard::class], 'dashboard-cards');

        // With the event module: what a member is called and what they're asked when registering (school records).
        if (interface_exists('Iquesters\Event\Contracts\MembershipDetails')) {
            $this->app->bind('Iquesters\Event\Contracts\MembershipDetails', \Iquesters\Community\Support\EventMembershipDetails::class);
        }
    }

    public function boot(): void
    {
        parent::boot();

        // Uids are UUIDv7 now (foundation Support\Uid): old links with their ULIDs still work.
        \Iquesters\Foundation\Support\Uid::acceptLegacyFor('Iquesters\\Community\\Http\\Controllers', '2026_12_09_000002_community_uids_to_uuid7');

        // Deleting or merging accounts (foundation AccountLifecycle): entries kept as "Deleted user", or moved.
        \Iquesters\Community\Support\AccountData::register();

        // Its messages (membership approved), when notifications is installed.
        \Iquesters\Community\Support\CommunityNotifications::register();

        // The pay page's "Change membership" (payment's OrderChangeLinks): the form again, filled in.
        if (class_exists(\Iquesters\Payment\Support\OrderChangeLinks::class)) {
            \Iquesters\Payment\Support\OrderChangeLinks::register(\Iquesters\Community\Support\MembershipPurchase::REF_TYPE, fn ($order) => $order->organisation
                ? PublicSite::route('community.membership', ['organisation' => $order->organisation->uid, 'change' => 1])
                : null, 'Change membership');
        }

        // The organisation's own forms (Start hosting, profile) ask what kind of community it is.
        \Iquesters\Community\Support\CommunityCategories::registerQuestion();

        // Setting organisation_menu: Members, Applications and Membership form in the Organisation menu.
        \Iquesters\Community\Support\OrganisationMenuItems::register();

        // The organisation's public page (/o/{uid}): Join as member, or where they stand.
        if (class_exists(\Iquesters\Organisation\Support\PublicPage::class)) {
            app(\Iquesters\Organisation\Support\PublicPage::class)->action('membership',
                fn ($organisation, $user) => \Iquesters\Community\Support\JoinButton::for($organisation, $user), 10);
        }

        // People uploaded from a school's records become members when they sign in
        // with a matching verified email or phone, or verify it (AutoMembership).
        Event::listen(Login::class, fn (Login $event) => AutoMembership::check($event->user));
        Event::listen(Verified::class, fn (Verified $event) => AutoMembership::check($event->user));

        // A paid order's membership lines (commerce): the membership periods, and the memberships of those who paid.
        $orderPaid = 'Iquesters\\Commerce\\Events\\OrderPaid';
        if (class_exists($orderPaid)) {
            Event::listen($orderPaid, fn ($event) => OrderMemberships::handle($event->order));
        }
    }
}
