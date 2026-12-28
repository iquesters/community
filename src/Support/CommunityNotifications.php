<?php

namespace Iquesters\Community\Support;

use Illuminate\Support\Facades\Route;
use Iquesters\Community\Models\Membership;
use Iquesters\Community\Models\MembershipPeriod;
use Iquesters\Foundation\Support\LocalTime;
use Iquesters\Foundation\Support\Messages;
use Iquesters\Foundation\Support\PublicSite;

/**
 * The messages of the community module (foundation Support\Messages): the
 * membership's journey (bought: please pay; application received; more details
 * needed; not approved; approved). Each is sent on its hook, by
 * iquesters/notifications; without it nothing is sent. Paying itself is emailed
 * by the payment module (details received, confirmed, not accepted). The wording
 * is the notifications module's template (editable per organisation).
 */
class CommunityNotifications
{
    public static function register(): void
    {
        $applicant = fn (Membership $membership) => self::applicant($membership);

        Messages::declare('membership.approved', [
            'on' => 'community.membership.approved',
            'to' => $applicant,
            'values' => fn (Membership $membership, array $data) => self::values($membership) + [
                'member_label' => (string) DirectoryFields::conf()->member_label,
                'validity' => $data['validity'],
            ],
            'label' => 'Membership approved',
            'description' => 'An application was approved, a payment approved it, or the person matched the school\'s records.',
            'module' => 'community',
            'variables' => [
                'name' => 'Member name',
                'organisation' => 'Organisation',
                'member_label' => 'What a member is called (e.g. Alumnus)',
                'validity' => 'How long it lasts (when paid)',
                'membership_url' => 'Membership page link',
            ],
            'sample' => [
                'name' => 'Rahul Sen', 'organisation' => 'TTV Alumni Association', 'member_label' => 'Alumnus',
                'validity' => '1 Jan 2027 – 31 Dec 2027', 'membership_url' => url('/community/membership'),
            ],
            'email' => [
                'subject' => 'Welcome to {{organisation}}',
                'body' => "Dear {{name}},\n\nYour membership of **{{organisation}}** is approved. Welcome!\n\n{{validity}}\n\n[Open your membership]({{membership_url}})\n\n{{organisation}}",
            ],
            'short' => ['text' => 'Your membership of {{organisation}} is approved. Welcome! {{validity}}', 'link' => '{{membership_url}}'],
            'recommended' => ['email', 'whatsapp'],
        ]);
        self::registerJourney($applicant);
    }

    /** The application's messages and the membership's order: received, more details needed, not approved, please pay. */
    private static function registerJourney(callable $applicant): void
    {
        $variables = [
            'name' => 'Member name',
            'organisation' => 'Organisation',
            'note' => 'The organisers\' note (what to add, or why)',
            'membership_url' => 'Membership page link',
        ];
        $sample = ['name' => 'Rahul Sen', 'organisation' => 'TTV Alumni Association', 'note' => 'Please add your passing-out year.', 'membership_url' => url('/community/membership')];

        $aboutApplication = [
            'to' => $applicant,
            'values' => fn (Membership $membership, array $data) => self::values($membership) + ['note' => $data['note'] ?? ''],
        ];

        Messages::declare('membership.applied', [
            'on' => 'community.membership.applied',
            ...$aboutApplication,
            'label' => 'Membership application received',
            'description' => 'Someone applied (or sent their application again after being asked for more); the organisers will decide.',
            'module' => 'community',
            'variables' => $variables,
            'sample' => $sample,
            'email' => [
                'subject' => 'We received your application to {{organisation}}',
                'body' => "Dear {{name}},\n\nThank you for applying for membership of **{{organisation}}**. The organisers will check your application and let you know by email.\n\n[See your application]({{membership_url}})\n\n{{organisation}}",
            ],
            'short' => ['text' => 'We received your application to {{organisation}}. The organisers will look at it soon.', 'link' => '{{membership_url}}'],
        ]);
        Messages::declare('membership.on_hold', [
            'on' => 'community.membership.held',
            ...$aboutApplication,
            'label' => 'Membership: more details needed',
            'description' => 'The organisers asked the applicant for more; they can change the application and send it again.',
            'module' => 'community',
            'variables' => $variables,
            'sample' => $sample,
            'email' => [
                'subject' => 'Your application to {{organisation}}: a little more needed',
                'body' => "Dear {{name}},\n\nThe organisers of **{{organisation}}** looked at your application and need a little more:\n\n> {{note}}\n\nPlease update your application and send it again.\n\n[Update your application]({{membership_url}})\n\n{{organisation}}",
            ],
            'short' => ['text' => 'Your application to {{organisation}} needs a little more: {{note}}', 'link' => '{{membership_url}}'],
            'recommended' => ['email'],
        ]);
        Messages::declare('membership.rejected', [
            'on' => 'community.membership.rejected',
            ...$aboutApplication,
            'label' => 'Membership not approved',
            'description' => 'The organisers did not approve the application.',
            'module' => 'community',
            'variables' => $variables,
            'sample' => ['note' => 'We could not find you in the school\'s records.'] + $sample,
            'email' => [
                'subject' => 'Your application to {{organisation}}',
                'body' => "Dear {{name}},\n\nThank you for applying to **{{organisation}}**. We're sorry: your application was not approved.\n\n> {{note}}\n\nIf you think this is a mistake, simply reply to this email.\n\n{{organisation}}",
            ],
            'short' => ['text' => 'Your application to {{organisation}} was not approved. {{note}}', 'link' => '{{membership_url}}'],
            'recommended' => ['email'],
        ]);
        Messages::declare('membership.order_placed', [
            'on' => 'community.membership.ordered',
            'to' => fn ($order, array $data) => [
                'email' => $data['user']->email ?? null,
                'name' => $data['user']->name ?? null,
                'phone' => $data['user']->phone ?? null,
                'user_id' => $data['user']->getAuthIdentifier(),
            ],
            'values' => fn ($order, array $data) => [
                'name' => (string) ($data['user']->name ?? ''),
                'organisation' => $order->organisation?->name ?? '',
                'membership' => (string) ($data['product']->name ?? 'Membership'),
                'reference' => (string) $order->reference,
                'amount' => (! $order->currency || $order->currency === 'INR' ? '₹' : $order->currency.' ').number_format((float) $order->total, 2),
                'pay_url' => Route::has('payment.pay') ? PublicSite::route('payment.pay', $order->uid) : '',
            ],
            'label' => 'Membership: please pay',
            'description' => 'Someone chose to pay the membership; their order waits for payment.',
            'module' => 'community',
            'variables' => [
                'name' => 'Member name',
                'organisation' => 'Organisation',
                'membership' => 'The membership (e.g. Membership 2027)',
                'reference' => 'Order number',
                'amount' => 'Amount to pay',
                'pay_url' => 'Pay page link',
            ],
            'sample' => ['name' => 'Rahul Sen', 'organisation' => 'TTV Alumni Association', 'membership' => 'Membership 2027', 'reference' => 'MEM-0042', 'amount' => '₹600.00', 'pay_url' => url('/payment/pay')],
            'email' => [
                'subject' => 'Your {{organisation}} membership: please pay {{reference}}',
                'body' => "Dear {{name}},\n\nThank you for choosing **{{membership}}** of **{{organisation}}**.\n\nPlease pay **{{amount}}** for order **{{reference}}** by UPI:\n\n[Pay now]({{pay_url}})\n\nAfter paying, send the UTR and a screenshot on the same page; we'll confirm by email.\n\n{{organisation}}",
            ],
            'short' => ['text' => 'Thank you for choosing {{membership}} of {{organisation}}. Please pay {{amount}} for order {{reference}}.', 'link' => '{{pay_url}}'],
            'recommended' => ['email'],
        ]);
    }

    /**
     * How long it lasts (when paid), as known when it is approved. Not read later, when the
     * message is made: a payment that approves a membership adds its period only after that.
     */
    public static function validity(Membership $membership): string
    {
        $period = MembershipPeriod::query()->where('membership_id', $membership->id)->where('status', MembershipPeriod::STATUS_ACTIVE)->orderByDesc('valid_until')->first();

        return $period?->valid_until
            ? 'Valid '.($period->valid_from ? LocalTime::date($period->valid_from).' – ' : 'until ').LocalTime::date($period->valid_until).'.'
            : '';
    }

    private static function applicant(Membership $membership): array
    {
        $data = (array) $membership->application_data;

        return [
            'email' => $membership->user?->email ?? ($data['email'] ?? null),
            'name' => $membership->user?->name ?? ($data['name'] ?? ''),
            // For WhatsApp, where the organisation sends this message by WhatsApp too.
            'phone' => $membership->user?->phone ?: ($data['phone'] ?? null),
            'user_id' => $membership->user_id,
        ];
    }

    private static function values(Membership $membership): array
    {
        return [
            'name' => (string) self::applicant($membership)['name'],
            'organisation' => $membership->organisation?->name ?? '',
            'membership_url' => Route::has('community.membership') ? PublicSite::route('community.membership', ['organisation' => $membership->organisation?->uid]) : '',
        ];
    }
}
