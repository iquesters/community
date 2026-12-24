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
use Iquesters\Community\Support\Joining;
use Iquesters\Community\Support\MembershipApplication;
use Iquesters\Community\Support\MembershipPurchase;
use Iquesters\Community\Support\MembershipStanding;
use Iquesters\Community\Support\MembershipValidity;
use Iquesters\Community\Support\OrganisationResolver;
use Iquesters\Community\Support\ProofFields;
use Iquesters\Foundation\System\Http\ApiResponse;
use Iquesters\Organisation\Models\Organisation;
use Iquesters\Organisation\Support\PublicOrganisations;
use Iquesters\UserInterface\Support\FormSchemaOptions;

/**
 * Joining an organisation from an app (Bearer token): the website's Membership page, its
 * form (a form schema), rules and code (Support\MembershipApplication).
 *
 *   GET  /api/community/v1/me/memberships                     My communities: every organisation
 *                                                              they belong to or are joining, with
 *                                                              how long a membership is good for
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
        $base = [
            'organisation' => ['uid' => $organisation->uid, 'name' => $organisation->name],
            'member_label' => DirectoryFields::conf()->member_label,
        ];

        if (CommunityAccess::isPlatformAdmin($user)) {
            return ApiResponse::success($base + $this->state('none', false, 'Platform administrators manage every organisation; they have no membership.'), 'Membership.');
        }

        $membership = $this->memberships->current($user, $organisation);
        ['status' => $status, 'reason' => $reason, 'paid' => $paid, 'order' => $order, 'in_order' => $inOrder]
            = MembershipStanding::of($user, $organisation, $membership);

        $self = Joining::allows($organisation, $membership) || ($status === 'to_pay' && (bool) DirectoryFields::conf()->self_registration);
        // The form: to apply (none, rejected: afresh), to answer the admins (on hold), or to change
        // a paid one before going on to pay.
        $changing = $status === 'to_pay' && $order->isChangeable();
        $mayApply = $self && ($status === 'none' || $status === 'rejected' || $changing
            || ($status === 'under_review' && $membership->status === Membership::STATUS_ON_HOLD));
        if (! $self && in_array($status, ['none', 'rejected'], true)) {
            $reason = 'Joining is by invitation: please contact the organisers.';
        }
        // The options of master data lists filled in (countries, gender), as the website's form gets them.
        $schema = $mayApply ? FormSchemaOptions::expand(ApplicationForm::schema($organisation)) : null;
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

    /**
     * My communities: every organisation they belong to or are joining (rejected ones left
     * out), what needs doing first (a payment), then members, then the ones being checked,
     * then ended memberships. A member's validity: MembershipValidity.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        AdminMemberships::ensureFor($user);
        $label = DirectoryFields::conf()->member_label;
        if (CommunityAccess::isPlatformAdmin($user)) {
            return ApiResponse::success(['member_label' => $label, 'memberships' => []], 'Your communities.');
        }

        // An approved membership first for each organisation (as MembershipService::current), else the latest.
        $memberships = Membership::query()
            ->where('user_id', $user->getAuthIdentifier())
            ->with('organisation.metas')
            ->orderByRaw('case when status = ? then 0 else 1 end', [Membership::STATUS_APPROVED])
            ->latest('id')
            ->get()
            ->unique('organisation_id')
            ->keyBy('organisation_id');
        $organisations = $memberships->map(fn (Membership $m) => $m->organisation)->filter();
        // Joining with something else that isn't paid yet (e.g. an event registration).
        foreach (MembershipPurchase::openOrders($user) as $organisationId => $open) {
            $organisations[$organisationId] ??= $open['order']->organisation;
        }

        $items = $organisations
            ->filter(fn ($o) => $o instanceof Organisation && $o->status === 'active')
            ->map(function (Organisation $organisation) use ($user, $memberships) {
                $membership = $memberships->get($organisation->id);
                $standing = MembershipStanding::of($user, $organisation, $membership);
                if (in_array($standing['status'], ['none', 'rejected'], true)) {
                    return null;
                }
                $member = $standing['status'] === 'member';
                ['validity' => $validity, 'next' => $next] = $member
                    ? MembershipValidity::of($membership) : ['validity' => null, 'next' => null];

                return [
                    'organisation' => $this->card($organisation),
                    'status' => $standing['status'],
                    'reason' => $standing['reason'],
                    'order_uid' => $standing['order']?->uid ?? $standing['in_order']['order']->uid ?? null,
                    // When they became a member (a moment: each viewer sees their own day).
                    'since' => $member ? ($membership->decided_at ?? $membership->created_at)?->toIso8601String() : null,
                    'validity' => $validity,
                    'next' => $next,
                ];
            })
            ->filter()
            ->sortBy(fn (array $item) => [match (true) {
                $item['status'] === 'to_pay' => 0,
                $item['status'] === 'member' && $item['validity']['state'] !== 'expired' => 1,
                $item['status'] !== 'member' => 2,
                default => 3,
            }, mb_strtolower($item['organisation']['name'])])
            ->values();

        return ApiResponse::success(['member_label' => $label, 'memberships' => $items->all()], 'Your communities.');
    }

    public function apply(Request $request, string $uid): JsonResponse
    {
        AdminMemberships::ensureFor($request->user());
        $organisation = $this->organisation($uid);
        if (! $organisation) {
            return ApiResponse::notFound('Organisation not found.');
        }
        if (CommunityAccess::isPlatformAdmin($request->user()) || ! Joining::allows($organisation, $this->memberships->current($request->user(), $organisation))) {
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

    /** The organisation as the community cards show it (logo, colours, its page); else its name. */
    private function card(Organisation $organisation): array
    {
        $cards = PublicOrganisations::class;
        $card = class_exists($cards) ? $cards::card($organisation) : ['uid' => $organisation->uid, 'name' => $organisation->name];
        unset($card['member']);

        return $card;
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
