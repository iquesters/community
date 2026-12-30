<?php

namespace Iquesters\Community\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Iquesters\Community\Models\ApplicationProof;
use Iquesters\Community\Models\MemberRecord;
use Iquesters\Community\Models\Membership;
use Iquesters\Community\Services\Membership\MembershipService;
use Iquesters\Community\Support\AdminMemberships;
use Iquesters\Community\Support\ApplicationForm;
use Iquesters\Community\Support\CommunityAccess;
use Iquesters\Community\Support\DirectoryFields;
use Iquesters\Community\Support\Joining;
use Iquesters\Community\Support\DirectoryTable;
use Iquesters\Community\Support\MemberCard;
use Iquesters\Community\Support\MemberDirectory;
use Iquesters\Community\Support\MembershipApplication;
use Iquesters\Community\Support\MembershipPurchase;
use Iquesters\Community\Support\OrganisationResolver;
use Iquesters\Community\Support\ProofFields;
use Iquesters\Community\Support\SchoolLevels;
use Iquesters\Foundation\Support\UserModel;
use Iquesters\Foundation\System\Http\ApiResponse;
use Iquesters\Organisation\Models\Organisation;
use Iquesters\Community\Support\MemberPhone;
use Iquesters\Community\Support\CommunityForms;
use Iquesters\Organisation\Support\OrganisationContext;
use Iquesters\Organisation\Support\OrganisationPolicies;

/**
 * The applicant's side: apply for membership, see the application's status,
 * and send it again when an admin put it on hold.
 */
class ApplicationController extends Controller
{
    public function __construct(private MembershipService $memberships, private MembershipApplication $application) {}

    public function show(Request $request): View|RedirectResponse
    {
        // Super-admins manage every organisation's members; they have no membership.
        if (CommunityAccess::isPlatformAdmin($request->user())) {
            return redirect()->to(url('/dashboard/community'));
        }
        AdminMemberships::ensureFor($request->user());

        $asked = $this->organisation($request->query('organisation'));
        $organisation = $asked
            // Came through an organisation's public page or event (e.g. signed up from an event link): that one.
            ?? $this->organisation(OrganisationResolver::cameFrom()?->uid)
            // Multiple mode without a choice: the organisation they work in (header switcher),
            // else the one they are a member of, if any.
            ?? $this->organisation(OrganisationResolver::context()?->uid)
            ?? CommunityAccess::approvedMembership($request->user())?->organisation;
        $membership = $organisation ? $this->memberships->current($request->user(), $organisation) : null;

        // A member: their membership (the directory is its own page).
        if ($membership?->status === Membership::STATUS_APPROVED) {
            return view('community::membership.home', [
                'membership' => $membership->load(['memberRecord.metas', 'memberRecord.schoolRecords']),
                'organisation' => $organisation,
                // What they completed at the school: ICSE 2003 · ISC 2005 (Science).
                'school' => SchoolLevels::describe($organisation, $membership->memberRecord?->schoolRecords ?? []),
                'memberLabel' => DirectoryFields::conf()->member_label,
                'fields' => collect(DirectoryFields::all($organisation))->reject(fn ($f) => $f['id'] === 'name')->values()->all(),
            ]);
        }

        $rejected = $membership?->status === Membership::STATUS_REJECTED;
        // Already being paid (e.g. with an event registration): no application meanwhile.
        $inOrder = $organisation && (! $membership || $rejected) ? MembershipPurchase::inOpenOrder($request->user(), $organisation) : null;
        $mayApply = Joining::allows($organisation, $membership);
        // One they didn't ask for, which takes no new members and has nothing of theirs: choose another.
        if (! $asked && ! $mayApply && ! $membership && ! $inOrder && OrganisationResolver::isMultiple()) {
            $organisation = null;
            $mayApply = Joining::allows(null, null);
        }
        // Closed for new members: what they have there still shows, without the form.
        abort_unless($mayApply || $membership || $inOrder, 404);

        // A paid membership: the order of this application (waiting for payment, or being checked).
        $paid = MembershipPurchase::paid($organisation);
        $product = $paid ? MembershipPurchase::product($organisation) : null;
        $membershipOrder = $paid && $membership?->status === Membership::STATUS_APPLIED
            ? MembershipPurchase::pendingOrder($request->user(), $product)?->load('lines')
            : null;
        // "Change membership" (pay page): the form again, filled in, until they go on to pay.
        $changing = $membershipOrder && $request->boolean('change') && $membershipOrder->isChangeable();
        $donationProduct = $paid ? MembershipPurchase::donation($organisation) : null;

        return view('community::applications.apply', [
            'paid' => $paid,
            'membershipOrder' => $membershipOrder,
            'changing' => $changing,
            'membershipPrice' => $product ? (float) $product->price : 0.0,
            'donationLimits' => $donationProduct ? $donationProduct->amountLimits() : null,
            'organisation' => $organisation,
            'inOrder' => $inOrder,
            'mayApply' => $mayApply,
            'organisations' => OrganisationResolver::isMultiple() ? Joining::among(OrganisationResolver::choices()) : collect(),
            'membership' => $membership?->load('proofs', 'histories'),
            'formId' => ApplicationForm::ensureFor($organisation),
            'memberLabel' => DirectoryFields::conf()->member_label,
            // Prefill: the application on hold, else what the user's account knows (a rejected one starts afresh).
            'formData' => MembershipApplication::prefill($request->user(), $organisation, $membership, (bool) $changing),
        ]);
    }

    /**
     * The application form (form schema "community-membership-application") posts
     * here: the directory fields (meta fields under "meta"), proof__{id} fields,
     * and organisation_uid. The form engine gets JSON; a plain post is redirected.
     */
    public function store(Request $request): RedirectResponse|JsonResponse
    {
        abort_unless((bool) DirectoryFields::conf()->self_registration, 404);

        $organisation = $this->organisation($request->input('organisation_uid'));
        if (! $organisation) {
            return $this->failed($request, 'Choose an organisation.');
        }
        abort_unless(Joining::allows($organisation, $this->memberships->current($request->user(), $organisation)), 404);

        $proofs = [];
        foreach (ProofFields::all($organisation) as $proof) {
            $key = ApplicationForm::PROOF_PREFIX.$proof['id'];
            $proofs[$proof['id']] = $request->file($key) ?? $request->input($key);
        }

        try {
            ['order' => $order, 'message' => $message] = $this->application->submit($request->user(), $organisation, $request->all(), $proofs);
        } catch (\DomainException $e) {
            return $this->failed($request, $e->getMessage());
        } catch (ValidationException $e) {
            return $request->expectsJson()
                ? response()->json(['success' => false, 'message' => 'Please check the highlighted fields.', 'errors' => $e->errors()], 422)
                : back()->withInput()->withErrors($e->errors());
        }

        $url = route('community.membership', OrganisationResolver::isMultiple() ? ['organisation' => $organisation->uid] : []);
        // Paid: on to the pay page (it comes back here afterwards).
        if (! empty($order) && \Illuminate\Support\Facades\Route::has('payment.pay')) {
            $url = route('payment.pay', ['uid' => $order->uid, 'return' => '/community/membership?organisation='.$organisation->uid]);
        }

        if ($request->expectsJson()) {
            // The form engine follows redirect_url; the page then shows the message
            // (not the pay page: it says what to pay already).
            if (empty($order)) {
                session()->flash('success', $message);
            }

            return response()->json(['success' => true, 'message' => $message, 'redirect_url' => $url]);
        }

        return redirect($url)->with('success', $message);
    }

    /** Old address: /community/apply is the Membership page now. */
    public function legacy(Request $request): RedirectResponse
    {
        return redirect()->route('community.membership', $request->query());
    }

    private function failed(Request $request, string $message): RedirectResponse|JsonResponse
    {
        return $request->expectsJson()
            ? response()->json(['success' => false, 'message' => $message], 422)
            : back()->withInput()->with('error', $message);
    }

    /**
     * The member directory: approved members of the member's organisation
     * (name and the public fields only). Members only; others go to Membership.
     */
    public function directoryPage(Request $request): RedirectResponse
    {
        AdminMemberships::ensureFor($request->user());
        $organisation = $this->memberOrganisation($request);
        $table = DirectoryTable::uid();
        // The table follows the organisation chosen at the top: choose the one asked for.
        if ($organisation && $request->filled('organisation')) {
            app(OrganisationContext::class)->set($request->user(), (string) $organisation->uid);
        }

        // Members: the directory table; others (or before community:seed) Membership.
        return $organisation && $table ? redirect()->to(url("/list/{$table}")) : redirect()->route('community.membership');
    }

    /** The directory table's rows (data_url): approved members of the viewer's organisation. */
    public function directoryData(Request $request): JsonResponse
    {
        $ids = $this->directoryOrganisationIds($request);
        // Not a member (yet): an empty directory saying why, not an error.
        if ($ids === []) {
            return ApiResponse::success([], 'The directory shows the members of your organisation once your membership is approved.', 200, ['pagination' => ['total' => 0, 'offset' => 0, 'length' => 25]]);
        }

        $offset = max(0, (int) $request->query('offset', 0));
        $length = min(100, max(1, (int) $request->query('length', 25)));
        $request->merge(['q' => $request->query('search')]);
        $page = MemberDirectory::page($ids, $request, $offset, $length);
        $fields = MemberDirectory::publicFields();
        // For the pictures: one query for the page, not one a person.
        $page['rows']->loadMissing(method_exists(UserModel::name(), 'metas') ? 'user.metas' : 'user');
        $rows = $page['rows']->map(fn (MemberRecord $member) => $this->directoryRow($member, $fields))->all();

        return ApiResponse::success($rows, 'OK', 200, ['pagination' => ['total' => $page['total'], 'offset' => $offset, 'length' => $length]]);
    }

    /** One member, opened in the directory: the same people and the same fields as the list. */
    public function directoryRecord(Request $request, string $uid): JsonResponse
    {
        // The list may be another organisation's (?organisation=): this member's, for who may see it.
        $organisation = MemberRecord::query()->with('organisation')->where('uid', $uid)->first()?->organisation;
        $request->query->set('organisation', $organisation?->uid);
        $member = MemberDirectory::find($this->directoryOrganisationIds($request), $uid);
        abort_unless($member !== null, 404);

        return ApiResponse::success($this->directoryRow($member, MemberDirectory::publicFields()));
    }

    /** @return int[] the organisations whose members the directory lists for this person */
    private function directoryOrganisationIds(Request $request): array
    {
        AdminMemberships::ensureFor($request->user());
        // All organisations chosen at the top, by someone running several: the members of each of them.
        $managed = OrganisationResolver::isMultiple() && ! $request->filled('organisation') && ! OrganisationResolver::context()
            ? CommunityAccess::manageableOrganisationIds($request->user()) : [];

        return count($managed) > 1 ? $managed : array_filter([(int) $this->memberOrganisation($request)?->id]);
    }

    private function directoryRow(MemberRecord $member, array $fields): array
    {
        $row = MemberDirectory::row($member, $fields);

        return $row + MemberCard::directory($member, $fields, $row);
    }

    /** Options of the organisation choice (multiple-organisation mode). */
    public function organisationOptions(): JsonResponse
    {
        return response()->json(['success' => true, 'data' => [
            ['value' => '', 'label' => 'Choose…'],
            ...Joining::among(OrganisationResolver::choices())->map(fn ($o) => ['value' => $o->uid, 'label' => $o->name])->values()->all(),
        ]]);
    }

    /** The organisation choice form posts here: Membership for that organisation. */
    public function chooseOrganisation(Request $request): JsonResponse
    {
        $request->validate(['organisation_uid' => ['required', 'string', 'max:36']]);
        $organisation = $this->organisation($request->input('organisation_uid'));
        if (! $organisation) {
            return response()->json(['success' => false, 'message' => 'Choose an organisation.', 'errors' => ['organisation_uid' => ['Choose an organisation.']]], 422);
        }

        return response()->json(['success' => true, 'redirect_url' => route('community.membership', ['organisation' => $organisation->uid])]);
    }

    /** The organisation the user is an approved member of (the one asked for, worked in, or any). */
    private function memberOrganisation(Request $request): ?Organisation
    {
        // Super-admins see any organisation's directory (read-only): the one chosen,
        // the one in the header switcher (an inactive one too), else the first active one.
        if (CommunityAccess::isPlatformAdmin($request->user())) {
            $uid = $request->query('organisation') ?: OrganisationResolver::context()?->uid;

            return $uid
                ? Organisation::query()->where('status', '!=', 'deleted')->where('uid', $uid)->first()
                : Organisation::query()->where('status', 'active')->orderBy('name')->first();
        }

        $organisation = $this->organisation($request->query('organisation'))
            ?? $this->organisation(OrganisationResolver::context()?->uid)
            ?? CommunityAccess::approvedMembership($request->user())?->organisation;

        return $organisation && CommunityAccess::approvedMembership($request->user(), (int) $organisation->id) ? $organisation : null;
    }

    private function organisation(?string $uid): ?Organisation
    {
        if (OrganisationResolver::isMultiple()) {
            return $uid ? OrganisationResolver::choices()->firstWhere('uid', $uid) : null;
        }

        return OrganisationResolver::default();
    }
}
