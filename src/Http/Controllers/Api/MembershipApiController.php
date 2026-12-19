<?php

namespace Iquesters\Community\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\ValidationException;
use Iquesters\Community\Models\Membership;
use Iquesters\Community\Services\Membership\MembershipService;
use Iquesters\Community\Support\AdminMemberships;
use Iquesters\Community\Support\ApplicationForm;
use Iquesters\Community\Support\CommunityAccess;
use Iquesters\Community\Support\DirectoryFields;
use Iquesters\Community\Support\MembershipApplication;
use Iquesters\Community\Support\MembershipPurchase;
use Iquesters\Community\Support\OrganisationResolver;
use Iquesters\Community\Support\ProofFields;
use Iquesters\Foundation\System\Http\ApiResponse;
use Iquesters\Organisation\Models\Organisation;

/**
 * Joining an organisation from an app (Bearer token): the website's Membership page, its
 * form (a form schema), rules and code (Support\MembershipApplication).
 *
 *   GET  /api/community/v1/me/membership/{organisation uid}   where they stand, and the form
 *   POST /api/community/v1/me/membership/{organisation uid}   apply (a paid membership: and
 *                                                              its order, to pay with the
 *                                                              payment API); change it before paying
 *
 * status: none | member | under_review (being checked by the admins) | to_pay (a paid one,
 * waiting for payment) | payment_checking | in_order (being paid with something else,
 * e.g. an event registration) | rejected.
 */
class MembershipApiController extends Controller
{
    public function __construct(private MembershipService $memberships, private MembershipApplication $application) {}

    public function show(Request $request, string $uid): JsonResponse
    {
        $user = $request->user();
        // As the website: an organisation's admins are its members already.
        AdminMemberships::ensureFor($user);
        $organisation = $this->organisation($uid);
        if (! $organisation) {
            return ApiResponse::notFound('Organisation not found.');
        }
        $self = (bool) DirectoryFields::conf()->self_registration;
        $base = [
            'organisation' => ['uid' => $organisation->uid, 'name' => $organisation->name],
            'member_label' => DirectoryFields::conf()->member_label,
        ];

        if (CommunityAccess::isPlatformAdmin($user)) {
            return ApiResponse::success($base + $this->state('none', false, 'Platform administrators manage every organisation; they have no membership.'), 'Membership.');
        }

        $membership = $this->memberships->current($user, $organisation);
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

        // The form: to apply (none, rejected: afresh), to answer the admins (on hold), or to change
        // a paid one before going on to pay.
        $changing = $status === 'to_pay' && $order->isChangeable();
        $mayApply = $self && ($status === 'none' || $status === 'rejected' || $changing
            || ($status === 'under_review' && $membership->status === Membership::STATUS_ON_HOLD));
        if (! $self && in_array($status, ['none', 'rejected'], true)) {
            $reason = 'Joining is by invitation: please contact the organisers.';
        }
        $schema = $mayApply ? ApplicationForm::schema($organisation) : null;
        $fileFields = $schema ? array_values(array_filter($schema['fields'], fn ($f) => ($f['type'] ?? null) === 'file')) : [];

        return ApiResponse::success($base + $this->state($status, $mayApply, $reason) + [
            'paid' => $paid,
            'price' => $paid ? (float) MembershipPurchase::product($organisation)->price : 0.0,
            'order_uid' => $order?->uid ?? $inOrder['order']->uid ?? null,
            'changing' => $changing,
            'form' => $schema ? ['fields' => $schema['fields'], 'submit_label' => $changing ? 'Save changes' : $schema['submitButtonLabel']] : null,
            // A proof to upload as a file: the app sends the form as multipart.
            'file_fields' => array_column($fileFields, 'id'),
            'values' => $mayApply ? MembershipApplication::prefill($user, $organisation, $membership, $changing) : null,
        ], 'Membership.');
    }

    public function apply(Request $request, string $uid): JsonResponse
    {
        AdminMemberships::ensureFor($request->user());
        $organisation = $this->organisation($uid);
        if (! $organisation) {
            return ApiResponse::notFound('Organisation not found.');
        }
        if (! DirectoryFields::conf()->self_registration || CommunityAccess::isPlatformAdmin($request->user())) {
            return ApiResponse::validationError([], 'Joining is by invitation: please contact the organisers.');
        }
        $proofs = [];
        foreach (ProofFields::all($organisation) as $proof) {
            $key = ApplicationForm::PROOF_PREFIX.$proof['id'];
            $proofs[$proof['id']] = $request->file($key) ?? $request->input($key);
        }

        try {
            ['membership' => $membership, 'order' => $order, 'message' => $message] = $this->application->submit($request->user(), $organisation, $request->all(), $proofs);
        } catch (ValidationException $e) {
            return ApiResponse::validationError($e->errors(), 'Please check the highlighted fields.');
        } catch (\DomainException $e) {
            return ApiResponse::validationError([], $e->getMessage());
        }

        return ApiResponse::success([
            'status' => $order ? 'to_pay' : 'under_review',
            'order_uid' => $order?->uid,
            'to_pay' => $order !== null && ! $order->isPaid(),
            'message' => $message,
        ], $message);
    }

    /** @return array{status: string, may_apply: bool, reason: ?string} */
    private function state(string $status, bool $mayApply, ?string $reason): array
    {
        return ['status' => $status, 'may_apply' => $mayApply, 'reason' => $reason];
    }

    /** An organisation one can join here (multiple mode: one of the choices; else the default). */
    private function organisation(string $uid): ?Organisation
    {
        if (OrganisationResolver::isMultiple()) {
            return OrganisationResolver::choices()->firstWhere('uid', $uid);
        }
        $default = OrganisationResolver::default();

        return $default && $default->uid === $uid ? $default : null;
    }
}
