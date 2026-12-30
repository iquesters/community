<?php

namespace Iquesters\Community;

use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Verified;
use Illuminate\Support\Facades\Event;
use Iquesters\Community\Dashboard\MembershipCard;
use Iquesters\Community\Support\AccountData;
use Iquesters\Community\Support\AnswerLists;
use Iquesters\Community\Support\AutoMembership;
use Iquesters\Community\Support\CommunityCategories;
use Iquesters\Community\Support\CommunityForms;
use Iquesters\Community\Support\CommunityNotifications;
use Iquesters\Community\Support\DirectoryButton;
use Iquesters\Community\Support\EventMembershipDetails;
use Iquesters\Community\Support\JoinButton;
use Iquesters\Community\Support\Joining;
use Iquesters\Community\Support\MembershipPurchase;
use Iquesters\Community\Support\OrderMemberships;
use Iquesters\Community\Support\OrganisationMenuItems;
use Iquesters\Foundation\Activity\ActivityLog;
use Iquesters\Foundation\Support\PublicSite;
use Iquesters\Foundation\Support\Uid;
use Iquesters\Foundation\System\Providers\BaseServiceProvider;
use Iquesters\Organisation\Support\PublicPage;
use Iquesters\Payment\Support\OrderChangeLinks;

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
            $this->app->bind('Iquesters\Event\Contracts\MembershipDetails', EventMembershipDetails::class);
        }
    }

    public function boot(): void
    {
        parent::boot();

        // Uids are UUIDv7 now (foundation Support\Uid): old links with their ULIDs still work.
        Uid::acceptLegacyFor('Iquesters\\Community\\Http\\Controllers', '2026_12_09_000002_community_uids_to_uuid7');

        // Deleting or merging accounts (foundation AccountLifecycle): entries kept as "Deleted user", or moved.
        AccountData::register();

        // Its actions in the activity log, in words.
        ActivityLog::actions('community', [
            'membership_applied' => 'Applied for membership',
            'membership_approved' => 'Approved a membership',
            'membership_held' => 'Asked an applicant for more',
            'membership_rejected' => 'Refused a membership',
            'membership_matched' => 'Became a member: matched the records',
            'record_created' => 'Added a member record',
            'record_changed' => 'Changed a member record',
            'members_imported' => 'Uploaded members',
            'question_created' => 'Added a membership question',
            'question_changed' => 'Changed a membership question',
            'question_deleted' => 'Deleted a membership question',
            'school_records_changed' => 'Changed a member\'s school records',
            'school_levels_changed' => 'Changed the school levels',
        ]);

        // Blood group, T-shirt size…: master data an admin edits (community:seed writes the first choices).
        AnswerLists::define();

        // The forms of one organisation (application, details, school records, pay): built when opened.
        CommunityForms::registerLive();

        // Its messages (membership approved), when notifications is installed.
        CommunityNotifications::register();

        // The pay page's "Change membership" (payment's OrderChangeLinks): the form again, filled in.
        if (class_exists(OrderChangeLinks::class)) {
            OrderChangeLinks::register(MembershipPurchase::REF_TYPE, fn ($order) => $order->organisation
                ? PublicSite::route('community.membership', ['organisation' => $order->organisation->uid, 'change' => 1])
                : null, 'Change membership');
        }

        // Record components its lists name (user-interface).
        $registry = 'Iquesters\UserInterface\Support\RecordComponents';
        if (class_exists($registry)) {
            $components = $this->app->make($registry);
            $components->register('member.summary', 'community::records.member.summary', 'summary', 'Member (picture, on the app, school years, email, mobile)');
            $components->register('member.details', 'community::records.member.details', 'details', 'Member with contact details, school records and answers');
            $components->register('directory.summary', 'community::records.directory.summary', 'summary', 'Directory entry (name, school years, public fields)');
            $components->register('directory.details', 'community::records.directory.details', 'details', 'Directory entry with every public field');
        }

        // The organisation's own forms (Start hosting, profile) ask what kind of community it is.
        CommunityCategories::registerQuestion();
        // … and whether people can join as members.
        Joining::registerQuestion();

        // Setting organisation_menu: Members, Applications and Membership form in the Organisation menu.
        OrganisationMenuItems::register();

        // The organisation's public page (/o/{uid}): Join as member, or where they stand.
        if (class_exists(PublicPage::class)) {
            app(PublicPage::class)->action('membership',
                fn ($organisation, $user) => JoinButton::for($organisation, $user), 10);
            // Its approved members: the directory.
            app(PublicPage::class)->action('directory',
                fn ($organisation, $user) => DirectoryButton::for($organisation, $user), 15);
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
