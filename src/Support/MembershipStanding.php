<?php

namespace Iquesters\Community\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Iquesters\Community\Models\Membership;
use Iquesters\Organisation\Models\Organisation;

/**
 * Where a person stands with one organisation, in the words the apps and the website use:
 * member | under_review (the admins are checking it) | to_pay (a paid one, waiting for
 * payment) | payment_checking | in_order (being paid with something else, e.g. an event
 * registration) | rejected | none. The Membership API's one organisation, and My communities.
 */
final class MembershipStanding
{
    /**
     * @return array{status: string, reason: ?string, paid: bool, order: ?object, in_order: ?array{order: object, line: object}}
     */
    public static function of(Authenticatable $user, Organisation $organisation, ?Membership $membership): array
    {
        $paid = MembershipPurchase::paid($organisation);
        $order = $paid && $membership?->status === Membership::STATUS_APPLIED
            ? MembershipPurchase::pendingOrder($user, MembershipPurchase::product($organisation))
            : null;

        [$status, $reason] = match (true) {
            $membership?->status === Membership::STATUS_APPROVED => ['member', null],
            $order !== null && in_array($order->status, ['awaiting_payment', 'rejected'], true) => ['to_pay', 'Waiting for your payment (order '.$order->reference.').'],
            $order !== null => ['payment_checking', 'Your payment is being checked.'],
            $membership !== null && $membership->isOpen() => ['under_review', $membership->status === Membership::STATUS_ON_HOLD
                ? 'The organisers asked for more details: check your application and send it again.' : 'The organisers are checking your application.'],
            default => [$membership?->status === Membership::STATUS_REJECTED ? 'rejected' : 'none', null],
        };
        // Being paid with something else (e.g. an event registration with membership).
        $inOrder = in_array($status, ['none', 'rejected'], true) ? MembershipPurchase::inOpenOrder($user, $organisation) : null;
        if ($inOrder) {
            $status = 'in_order';
            $reason = 'Your membership is in order '.$inOrder['order']->reference.': it is done once that is paid.';
        }

        return ['status' => $status, 'reason' => $reason, 'paid' => $paid, 'order' => $order, 'in_order' => $inOrder];
    }
}
