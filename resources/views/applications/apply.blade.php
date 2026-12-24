@extends('userinterface::layouts.app')

@section('page-title', \Iquesters\Foundation\Helpers\MetaHelper::make(['Membership']))
@section('meta-description', \Iquesters\Foundation\Helpers\MetaHelper::description('Apply for membership'))

@use('Iquesters\Community\Models\Membership')

@php
    $status = $membership?->status;
    // The form shows for a first application, one on hold (send it again), or after a rejection (apply again).
    // Not while their membership is in an order being paid (e.g. with an event registration).
    $showForm = $organisation && $mayApply && empty($inOrder) && (! $membership || in_array($status, [Membership::STATUS_ON_HOLD, Membership::STATUS_REJECTED], true) || ($changing ?? false));
    $alert = [
        Membership::STATUS_APPLIED => ['info', 'fa-hourglass-half', 'Your application is waiting for a decision.', 'Application sent'],
        Membership::STATUS_ON_HOLD => ['warning', 'fa-circle-question', 'An administrator needs more from you. Update your application below and send it again.', 'More details needed'],
        Membership::STATUS_REJECTED => ['danger', 'fa-circle-xmark', 'Your application was not accepted.'.($mayApply ? ' You can apply again with more details.' : ''), 'Not accepted'],
    ][$status] ?? null;
    // A paid membership: where its payment is, instead of "waiting for a decision" (paying approves it).
    $order = $membershipOrder ?? null;
    $money = fn ($v) => '₹'.number_format((float) $v, 2);
    if ($order && $status === Membership::STATUS_APPLIED) {
        $alert = $order->status === 'under_review'
            ? ['info', 'fa-hourglass-half', 'We received your payment details for '.$order->reference.' ('.$money($order->total).'). Once the organisers confirm the payment, you are a member.', 'Payment being checked']
            : ['warning', 'fa-indian-rupee-sign', 'Pay '.$money($order->total).' for '.$order->reference.' to become a member. Your membership is approved when the payment is confirmed.', 'Waiting for your payment'];
    }
    $sentFiles = $status === Membership::STATUS_ON_HOLD ? $membership->proofs->where('kind', 'file') : collect();
@endphp

@section('content')
{{-- Full width, like every other page in the app layout. --}}
<div class="d-grid gap-3">
        {{-- Free membership (or no payment module): waiting for an admin, they may pay a membership on sale meanwhile.
             A paid membership has its order with the application (below). --}}
        @if ($organisation && $membership && $membership->isOpen() && ! ($paid ?? false))
            @include('community::membership.pay-card', ['organisation' => $organisation])
        @endif

        @if (! $organisation && $organisations->isNotEmpty())
            {{-- Multiple organisations: pick one first. --}}
            <div class="card border-0 shadow-sm">
                <div class="card-body">
                    {{-- Form schema community-organisation-choice. --}}
                    {{-- Its own (empty) data: an @include inherits this page's $formData (the
                         application's values, an array), which crashed the page in multiple mode. --}}
                    @include('userinterface::components.form', [
                        'id' => \Iquesters\Community\Support\CommunityForms::ORGANISATION_CHOICE,
                        'formData' => '',
                        'entity_uid' => null,
                        'form_mode' => null,
                    ])
                </div>
            </div>
        @elseif (! $organisation)
            <div class="alert alert-warning small mb-0">Applications aren't open yet. Please check back later.</div>
        @endif

        @if (! empty($inOrder))
            <div class="card border-0 shadow-sm">
                <div class="card-body">
                    <h6 class="fs-6 mb-1">No need to apply</h6>
                    @include('community::membership.in-order', ['inOrder' => $inOrder, 'bordered' => false, 'return' => '/community/membership?organisation='.$organisation->uid])
                </div>
            </div>
        @endif

        {{-- Where the application is (not a flash message: it stays until the status changes). --}}
        @if ($alert)
            <div class="card border-0 shadow-sm">
                <div class="card-body d-flex gap-3 align-items-start">
                    <span class="d-inline-flex align-items-center justify-content-center rounded-circle bg-{{ $alert[0] }}-subtle text-{{ $alert[0] }}-emphasis flex-shrink-0" style="width: 2.25rem; height: 2.25rem;">
                        <i class="fas {{ $alert[1] }}" aria-hidden="true"></i>
                    </span>
                    <div class="small">
                        <div class="fw-semibold">{{ $alert[3] }}</div>
                        <div class="text-muted">{{ $alert[2] }}</div>
                        @if ($membership->decision_note && in_array($status, [Membership::STATUS_ON_HOLD, Membership::STATUS_REJECTED], true))
                            <div class="mt-2"><span class="fw-semibold">Note from the administrator:</span> {{ $membership->decision_note }}</div>
                        @endif
                        <div class="text-muted mt-1">Applied {{ \Iquesters\Foundation\Support\LocalTime::show($membership->created_at, 'date') }}</div>
                        @if ($order && $status === Membership::STATUS_APPLIED && \Illuminate\Support\Facades\Route::has('payment.pay'))
                            <div class="d-flex flex-wrap gap-2 mt-2">
                                <a href="{{ route('payment.pay', ['uid' => $order->uid, 'return' => '/community/membership?organisation='.$organisation->uid]) }}" class="btn btn-sm btn-primary">
                                    {{ $order->status === 'under_review' ? 'See the payment' : 'Pay now' }}
                                </a>
                                @if ($order->isChangeable() && ! ($changing ?? false))
                                    <a href="{{ route('community.membership', ['organisation' => $organisation->uid, 'change' => 1]) }}" class="btn btn-sm btn-outline-secondary"><i class="fas fa-pen me-1"></i>Change membership</a>
                                @endif
                            </div>
                        @endif
                    </div>
                </div>
            </div>
        @endif

        @if ($showForm)
            <div class="card border-0 shadow-sm">
                <div class="card-body">
                    <h5 class="fs-6 mb-1">{{ ($changing ?? false) ? 'Change your membership' : 'Apply to '.$organisation->name }}</h5>
                    <p class="text-muted small mb-3">Fill in your details as the school would have them, so we can find your record. Proof helps when the school's records don't have you.</p>

                    {{-- Form schema "community-membership-application" (built by community:seed from the directory and proof settings). --}}
                    @include('userinterface::components.form', [
                        'id' => $formId,
                        'formData' => json_encode($formData, JSON_UNESCAPED_UNICODE),
                    ])

                    @if ($sentFiles->isNotEmpty())
                        <p class="small text-muted mt-3 mb-0">
                            Already sent:
                            @foreach ($sentFiles as $file)
                                <a href="{{ route('community.proofs.download', $file->uid) }}">{{ $file->original_name }}</a>@if (! $loop->last), @endif
                            @endforeach
                            . Add another file only if you have more.
                        </p>
                    @endif
                </div>
            </div>
        @endif
</div>
{{-- A paid membership: the total under "Total" (membership + the donation chosen), as the form changes. --}}
@if ($showForm && ($paid ?? false))
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const price = @json($membershipPrice ?? 0);
            const money = (v) => '₹' + Number(v).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
            const start = () => {
                const body = document.querySelector('[data-section-id="summary"] .lab-form-section-body');
                const form = body && body.closest('form');
                if (!body || !form) return false;
                const box = document.createElement('div');
                box.className = 'col-12';
                box.innerHTML = '<div class="lab-order-summary p-3"><div class="d-grid gap-1 small" data-lines></div>'
                    + '<div class="d-flex justify-content-between align-items-baseline border-top mt-2 pt-2"><span class="fw-semibold">Total</span><span class="lab-order-total" data-total></span></div></div>';
                body.appendChild(box);
                const row = (a, b) => '<div class="d-flex justify-content-between gap-2"><span>' + a + '</span><span class="text-nowrap">' + b + '</span></div>';
                const refresh = () => {
                    const picked = form.querySelector('[name="donation_choice"]:checked');
                    const typed = form.querySelector('[name="donation"]');
                    let gift = 0;
                    if (picked && picked.value !== 'other' && picked.value !== 'none') gift = Number(picked.value) || 0;
                    else if ((!picked && !form.querySelector('[name="donation_choice"]')) || (picked && picked.value === 'other')) gift = Math.max(0, Number(typed && typed.value) || 0);
                    box.querySelector('[data-lines]').innerHTML = row('Membership', money(price))
                        + (gift > 0 ? row('Your donation', money(gift)) + '<div class="text-success"><i class="fas fa-heart me-1"></i>Thank you for your support!</div>' : '');
                    box.querySelector('[data-total]').textContent = money(price + gift);
                };
                form.addEventListener('input', refresh);
                form.addEventListener('change', refresh);
                // A tap on an amount (a label over a radio): phones don't always send "change" for it.
                form.addEventListener('click', (e) => { if (e.target.closest('label, input[type="radio"], button')) setTimeout(refresh, 0); });
                // Back on the page (a phone's back button keeps the page and its picks): work it out again.
                window.addEventListener('pageshow', (e) => { if (e.persisted) refresh(); });
                refresh();
                return true;
            };
            if (!start()) {
                const watch = new MutationObserver(() => { if (start()) watch.disconnect(); });
                watch.observe(document.body, { childList: true, subtree: true });
            }
        });
    </script>
@endif
@endsection
