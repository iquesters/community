@extends('userinterface::layouts.app')

@section('page-title', \Iquesters\Foundation\Helpers\MetaHelper::make(['Membership form', $organisation->name]))

{{--
    Membership form (org-admins): the organisation's kind of community (form community-category)
    and its own questions (generic table community-fields; form community-field-add to add one,
    community-field to change, hide or remove one).
--}}
@section('content')
<div class="d-grid gap-3">
    <div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
        <div>
            <h5 class="fs-6 mb-1">Membership form of {{ $organisation->name }}</h5>
            <p class="text-muted small mb-0">What people answer when they join (on the website and in the app), and what members can change later.</p>
        </div>
        @if ($organisations->count() > 1)
            <div class="d-flex flex-wrap gap-1">
                @foreach ($organisations as $other)
                    <a href="{{ route('community.membership-form.edit', $other->uid) }}"
                       class="btn btn-sm {{ $other->uid === $organisation->uid ? 'btn-primary' : 'btn-outline-secondary' }}">{{ $other->name }}</a>
                @endforeach
            </div>
        @endif
    </div>

    {{-- The kind of community --}}
    <div class="card border-0 shadow-sm">
        <div class="card-body d-grid gap-2">
            <div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
                <div>
                    <div class="small text-muted">Kind of community</div>
                    @if ($category)
                        <div class="fw-semibold">{{ $categoryLabel }}</div>
                        <div class="small text-muted">{{ $categories[$category]['about'] }}</div>
                    @else
                        <div class="fw-semibold">Not chosen yet</div>
                        <div class="small text-muted">Until you choose, the form asks the app's standard questions and what people completed at the school. Choose the kind that fits, then change its questions or add your own.</div>
                    @endif
                </div>
                @if ($category)
                    <a href="#choose-kind" class="btn btn-sm btn-outline-secondary" data-bs-toggle="collapse" role="button" aria-expanded="false" aria-controls="choose-kind">Change</a>
                @endif
            </div>
            <div class="{{ $category ? 'collapse' : '' }}" id="choose-kind">
                @include('userinterface::components.form', [
                    'id' => $categoryFormId,
                    'entity_uid' => $organisation->uid,
                    'formData' => json_encode(['uid' => $organisation->uid, 'category' => $category ?? ''], JSON_UNESCAPED_UNICODE),
                ])
                <details class="small mt-2">
                    <summary class="text-muted">What each kind asks</summary>
                    <ul class="mt-2 mb-0">
                        @foreach ($categories as $key => $kind)
                            <li class="mb-1"><span class="fw-semibold">{{ $kind['label'] }}</span>: {{ $kind['about'] }}
                                <span class="text-muted">({{ implode(', ', array_column($kind['fields'], 'label')) }}{{ ! empty($kind['school']) ? ', what they completed at the school' : '' }})</span></li>
                        @endforeach
                    </ul>
                </details>
            </div>
        </div>
    </div>

    {{-- Its questions --}}
    @if ($category)
        <section class="d-grid gap-2" id="questions">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                <div>
                    <h6 class="fs-6 mb-0">Questions</h6>
                    <p class="small text-muted mb-0">Everyone gives their name, email and mobile; then these, in order. Open one to change it, hide it (its answers stay) or remove it (only if nobody answered).</p>
                </div>
                <a href="#add-question" class="btn btn-sm btn-outline-primary" data-bs-toggle="collapse" role="button" aria-expanded="false" aria-controls="add-question"><i class="fas fa-fw fa-plus"></i> Add a question</a>
            </div>
            <div class="collapse" id="add-question">
                <div class="card border-0 shadow-sm"><div class="card-body">
                    @include('userinterface::components.form', ['id' => $addFormId, 'entity_uid' => $organisation->uid, 'formData' => json_encode(['type' => 'text'])])
                </div></div>
            </div>
            @if ($table[0])
                <div class="d-flex flex-column" style="height: 60vh; min-height: 420px;">
                    @include('userinterface::components.table', ['table_schema' => $table[0], 'dataUrl' => $table[1], 'create' => null])
                </div>
            @endif
        </section>
    @endif

    {{-- What an applicant meets --}}
    <div class="card border-0 shadow-sm">
        <div class="card-body">
            <div class="small text-muted mb-1">The form asks, in this order (* must be answered)</div>
            <ol class="small mb-1">
                @foreach ($asks as $ask)
                    <li>{{ $ask }}</li>
                @endforeach
            </ol>
            <div class="small text-muted">Then the proof the app asks for, a paid membership's price, and the agreement to your Terms.</div>
        </div>
    </div>
</div>
@endsection
