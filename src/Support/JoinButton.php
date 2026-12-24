<?php

namespace Iquesters\Community\Support;

use Iquesters\Foundation\Support\PublicSite;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Route;
use Iquesters\Community\Models\Membership;
use Iquesters\Community\Services\Membership\MembershipService;
use Iquesters\Organisation\Models\Organisation;

/**
 * The membership button on an organisation's public page (organisation
 * module's PublicPage), for whoever is looking:
 *
 * - not signed in, or never applied (or rejected): "Join as member" → the
 *   membership form with this organisation chosen (signing in first when needed); nothing when
 *   people can't join it (Joining);
 * - an application waiting for the admins, or a membership waiting in an order
 *   (e.g. an event registration with membership, unpaid or its payment being
 *   checked): "Membership under review";
 * - a member: "You're a member" → their membership page.
 */
class JoinButton
{
    /** @return array{label: string, url: string, icon: string, variant: string, note: ?string}|null */
    public static function for(Organisation $organisation, ?Authenticatable $user): ?array
    {
        if (! Route::has('community.membership')) {
            return null;
        }
        $url = PublicSite::route('community.membership', ['organisation' => $organisation->uid]);
        $label = DirectoryFields::conf()->member_label;
        $join = [
            'label' => 'Join as member',
            'url' => $url,
            'icon' => 'fa-user-plus',
            'variant' => 'primary',
            'note' => $user ? null : 'Sign in or sign up, then fill in the form.',
        ];

        if (! $user) {
            return Joining::open($organisation) ? $join : null;
        }
        // Super-admins manage every organisation; they have no membership.
        if (CommunityAccess::isPlatformAdmin($user)) {
            return null;
        }

        $membership = app(MembershipService::class)->current($user, $organisation);
        if ($membership?->status === Membership::STATUS_APPROVED) {
            return ['label' => "You're a member", 'url' => $url, 'icon' => 'fa-circle-check', 'variant' => 'success',
                'note' => $label ? 'Thank you for being '.(preg_match('/^[aeiou]/i', $label) ? 'an' : 'a').' '.$label.'.' : null];
        }
        if ($membership && $membership->isOpen()) {
            return ['label' => 'Membership under review', 'url' => $url, 'icon' => 'fa-hourglass-half', 'variant' => 'muted',
                'note' => 'The organisers are checking your application.'];
        }
        // In an order not yet paid (e.g. registered for an event with membership).
        if ($open = MembershipPurchase::inOpenOrder($user, $organisation)) {
            $order = $open['order'];
            $payable = in_array($order->status, ['awaiting_payment', 'rejected'], true);

            return [
                'label' => 'Membership under review',
                'url' => $payable && Route::has('payment.pay') ? PublicSite::route('payment.pay', $order->uid) : $url,
                'icon' => 'fa-hourglass-half',
                'variant' => 'muted',
                'note' => $payable ? 'Waiting for your payment (order '.$order->reference.').' : 'Your payment is being checked.',
            ];
        }

        return Joining::open($organisation) ? $join : null;
    }
}
