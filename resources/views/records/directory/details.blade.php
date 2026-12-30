{{--
    Record component "directory.details": a member opened in the Directory: the name, the school years
    and every public field; never an email or mobile. Filled in the browser from
    /community/directory/data/{uid} (Support\MemberCard; see user-interface docs/record-components.md).
--}}
@use('Iquesters\UserInterface\Support\RecordParts')
@php
    $bindings = [
        '__NAME__' => ['type' => 'text', 'paths' => ['name'], 'fallback' => '—', 'skeleton' => '11rem'],
        '__SCHOOL__' => ['type' => 'template', 'fields' => ['value' => ['paths' => ['school']]], 'condition' => 'value', 'fallback_template' => '', 'skeleton' => '100%',
            'template' => RecordParts::section('graduation-cap', 'At school', '<div class="fw-semibold">__VALUE__</div>', ['tone' => 'primary'])],
        '__FIELDS__' => ['type' => 'list', 'paths' => ['fields_list'], 'fallback_template' => '',
            'template' => RecordParts::section('circle-info', 'Details', '__ITEMS__', ['flush' => true]),
            'item' => [
                'html' => '<div class="d-flex flex-column flex-sm-row column-gap-3 px-3 py-2 border-top"><div class="text-muted" style="min-width: 12rem;"><i class="fas fa-fw fa-tag me-1 opacity-75" aria-hidden="true"></i>__LABEL__</div><div class="text-break">__VALUE__</div></div>',
                'bindings' => ['__LABEL__' => ['type' => 'text', 'paths' => ['label'], 'skeleton' => '5rem'], '__VALUE__' => ['type' => 'text', 'paths' => ['value'], 'skeleton' => '8rem']],
            ]],
    ];
@endphp
<div class="d-grid gap-3 small">
    <h4 class="mb-0 fw-semibold text-break">__NAME__</h4>

    __SCHOOL__

    __FIELDS__
</div>
<script type="application/json" data-component-bindings>@json($bindings)</script>
