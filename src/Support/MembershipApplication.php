<?php

namespace Iquesters\Community\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Iquesters\Community\Models\ApplicationProof;
use Iquesters\Community\Models\Membership;
use Iquesters\Community\Services\Membership\MembershipService;
use Iquesters\Foundation\Support\PersonGender;
use Iquesters\Organisation\Models\Organisation;
use Iquesters\Organisation\Support\OrganisationPolicies;

/**
 * Applying for membership, for the website's Membership page and the apps' API alike:
 * the form's prefill, and sending it (an application; a paid membership also its order,
 * approved together with the payment; changed before going on to pay).
 */
class MembershipApplication
{
    public function __construct(private MembershipService $memberships) {}

    /**
     * The form filled in: the application on hold, else what the account knows (a rejected one starts afresh).
     *
     * @param  bool  $changing  changing a paid one before paying: the donation as given too
     */
    public static function prefill(Authenticatable $user, ?Organisation $organisation, ?Membership $membership, bool $changing = false): array
    {
        $rejected = $membership?->status === Membership::STATUS_REJECTED;
        // Their mobile only when it is theirs (verified, or saved by them in Settings), never one an admin typed.
        $own = \Iquesters\Foundation\Support\PersonPhone::real($user);
        $accountPhone = $own ? $own[0].preg_replace('/\D+/', '', $own[1]) : null;
        $donationProduct = $changing ? MembershipPurchase::donation($organisation) : null;
        $order = $changing && $donationProduct ? MembershipPurchase::pendingOrder($user, MembershipPurchase::product($organisation)) : null;

        // Saved as text (tick boxes "5K, 10K", yes/no "Yes"): back to what the form ticks.
        $saved = $membership && ! $rejected ? (array) $membership->application_data : [];
        $saved = \Iquesters\Community\Http\Controllers\MemberDetailsController::formValues($organisation, $saved) + $saved;

        return array_merge(
            ($membership && ! $rejected ? $saved : [
                // Only a real name (not the one guessed from their email at sign-up).
                'name' => \Iquesters\Foundation\Support\PersonName::real($user),
                'email' => $user->email ?? null,
                'phone' => $accountPhone,
                // The gender they saved in their profile, or the box to save it.
                ...(($genders = ApplicationForm::genders($organisation)) ? PersonGender::values($user, $genders) : []),
            ]),
            // The mobile as the form has it: the country code apart from the number.
            array_combine([MemberPhone::CODE_FIELD, 'phone'], MemberPhone::split(
                $membership && ! $rejected ? ($membership->application_data['phone'] ?? null) : $accountPhone
            )),
            ['organisation_uid' => $organisation?->uid]
        ) + ($membership && ! $rejected ? self::proofValues($membership) : [])
            // Changing: the donation as given.
            + ($order ? CommunityForms::donationChoiceOf($donationProduct, MembershipPurchase::donationOn($order)) : []);
    }

    /**
     * Send the application form: the directory fields (meta fields as "meta.{id}" or "{id}"),
     * school_records, the mobile's country code, proof__{id} (files or text), accept_terms,
     * and a paid membership's donation_choice / donation.
     *
     * @param  array<string, mixed>  $proofs  proof id => uploaded file or text
     * @return array{membership: Membership, order: mixed, message: string}
     *
     * @throws ValidationException errors under the form's fields (proof__{id}, guests…)
     * @throws \DomainException with a message for the person
     */
    public function submit(Authenticatable $user, Organisation $organisation, array $input, array $proofs): array
    {
        $data = [];
        foreach (DirectoryFields::all($organisation) as $field) {
            $data[$field['id']] = data_get($input, "meta.{$field['id']}", $input[$field['id']] ?? null);
        }
        $data['school_records'] = (array) ($input['school_records'] ?? []);
        // The mobile's country code (checked with the number).
        $data[MemberPhone::CODE_FIELD] = $input[MemberPhone::CODE_FIELD] ?? null;

        // On this form: email and mobile must be given (to reach the member), and the terms agreed to.
        // The service checks the rest (formats, school records, proof).
        $errors = collect(MemberPhone::REQUIRED_FIELDS)
            ->filter(fn ($id) => DirectoryFields::find($id, $organisation) && trim((string) ($data[$id] ?? '')) === '')
            ->mapWithKeys(fn ($id) => [$id => [($id === 'email' ? 'Email' : 'Mobile').' is required.']])
            ->all();
        if (! filter_var($input['accept_terms'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $errors['accept_terms'] = ["Please agree to the organisation's Terms and Privacy policy."];
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        // A paid membership: the donation chosen with it (within its limits).
        $paid = MembershipPurchase::paid($organisation);
        $donation = 0.0;
        if ($paid && ($donationProduct = MembershipPurchase::donation($organisation))) {
            $limits = $donationProduct->amountLimits();
            $choices = CommunityForms::donationChoices($donationProduct);
            $checked = Validator::make(array_intersect_key($input, array_flip(['donation_choice', 'donation'])), [
                'donation_choice' => ['nullable', Rule::in($choices ?: ['none'])],
                'donation' => [...($choices ? ['exclude_unless:donation_choice,other', 'required'] : ['nullable']), 'numeric', 'min:'.$limits['min'], 'max:'.($limits['max'] ?? 10000000)],
            ], [
                'donation.required' => 'Enter the amount you would like to give.',
                'donation.min' => 'A donation is '.$donationProduct->amountLimitsText().' (or none).',
                'donation.max' => 'A donation is '.$donationProduct->amountLimitsText().'.',
            ]);
            $donation = CommunityForms::donationFrom($donationProduct, $checked->validate());
        }

        try {
            $current = $this->memberships->current($user, $organisation);
            $order = $paid && $current?->status === Membership::STATUS_APPLIED
                ? MembershipPurchase::pendingOrder($user, MembershipPurchase::product($organisation))
                : null;
            if ($order) {
                // Changing before paying: the same application and the same order.
                if (! $order->isChangeable()) {
                    throw new \DomainException('You have gone on to pay, so this can no longer be changed. Please contact the organisers.');
                }
                $membership = $this->memberships->updateApplication($current, $data, $proofs);
                $order = MembershipPurchase::change($order, $user, $organisation, $donation, ['name' => $membership->application_data['name'] ?? null, 'phone' => $membership->application_data['phone'] ?? null]);
            } else {
                $membership = $this->memberships->apply($user, $organisation, $data, $proofs);
                // Which version of the organisation's terms they agreed to, and when.
                $membership->update(['application_data' => array_merge((array) $membership->application_data, [
                    '_terms' => ['version' => OrganisationPolicies::version($organisation), 'accepted_at' => now()->toIso8601String()],
                ])]);
                // Paid: its order, approved together with the payment.
                $order = $paid ? MembershipPurchase::buy($user, $organisation, $donation, 'together', [
                    'name' => $membership->application_data['name'] ?? null,
                    'phone' => $membership->application_data['phone'] ?? null,
                ]) : null;
            }
        } catch (ValidationException $e) {
            // Errors under the form's fields: proof.{id} is proof__{id} there.
            throw ValidationException::withMessages(collect($e->errors())->mapWithKeys(fn ($messages, $key) => [
                str_starts_with($key, 'proof.') ? ApplicationForm::PROOF_PREFIX.substr($key, 6) : $key => $messages,
            ])->all());
        }

        PersonGender::saveFrom($user, ['gender' => $data['gender'] ?? null, PersonGender::SAVE => $input[PersonGender::SAVE] ?? null]);

        $message = $order
            ? 'Saved. Now pay '.number_format((float) $order->total, 2).' to become a member.'
            : 'Application sent. An administrator will review it.';

        return ['membership' => $membership, 'order' => $order, 'message' => $message];
    }

    /** Identifier proofs already sent, for prefilling the form (files can't be prefilled). */
    public static function proofValues(Membership $membership): array
    {
        return $membership->proofs
            ->where('kind', ApplicationProof::KIND_IDENTIFIER)
            ->mapWithKeys(fn ($proof) => [ApplicationForm::PROOF_PREFIX.$proof->field => $proof->value])
            ->all();
    }
}
