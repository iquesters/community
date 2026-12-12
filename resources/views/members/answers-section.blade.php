{{-- Record section (Applications, Member records): the answers to the organisation's own questions (Membership form). --}}
@if ($rows === [])
    <div class="small text-muted">This organisation asks the standard questions (shown above).</div>
@else
    <dl class="row small mb-0">
        @foreach ($rows as $row)
            <dt class="col-sm-5 text-muted fw-normal">{{ $row['label'] }}@if ($row['hidden']) <span class="badge text-bg-light border ms-1">Hidden</span>@endif</dt>
            <dd class="col-sm-7 mb-2">{{ $row['value'] !== null && $row['value'] !== '' ? $row['value'] : '—' }}</dd>
        @endforeach
    </dl>
@endif
