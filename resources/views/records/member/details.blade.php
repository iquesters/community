{{--
    Record component "member.details": a member opened in Member records (the view mode of the directory
    form; Edit shows the form). Contact details, the directory's fields, and the parts the module draws
    itself: the school records and the answers to the organisation's own questions, for the kinds of
    community that have them. Filled in the browser from /community/members/data/{uid}
    (Support\MemberCard; see user-interface docs/record-components.md).
--}}
@use('Iquesters\UserInterface\Support\RecordParts')
@php
    $link = fn (string $path, string $href, string $icon, string $skeleton) => ['type' => 'template', 'fields' => ['value' => ['paths' => [$path]]], 'condition' => 'value', 'fallback_template' => '', 'skeleton' => $skeleton,
        'template' => '<a class="text-decoration-none text-break" href="'.$href.':__VALUE__"><i class="fas fa-fw fa-'.$icon.' me-1" aria-hidden="true"></i>__VALUE__</a>'];

    $bindings = [
        '__NAME__' => ['type' => 'text', 'paths' => ['name'], 'fallback' => '—', 'skeleton' => '11rem'],
        '__PICTURE__' => RecordParts::picture(['picture'], ['name'], [], 72),
        '__STATUS__' => RecordParts::status(['login_label'], ['login_tone']),
        '__PHONE__' => $link('phone', 'tel', 'phone', '8rem'),
        '__EMAIL__' => $link('email', 'mailto', 'envelope', '11rem'),
        '__SCHOOL__' => ['type' => 'html', 'url' => '/community/members/{uid}/school', 'when' => ['school_records' => '1'],
            'template' => RecordParts::section('graduation-cap', 'At school', '__HTML__', ['tone' => 'primary'])],
        '__ANSWERS__' => ['type' => 'html', 'url' => '/community/members/{uid}/answers', 'when' => ['own_questions' => '1'],
            'template' => RecordParts::section('clipboard-list', 'Answers', '__HTML__')],
        '__FIELDS__' => ['type' => 'list', 'paths' => ['fields_list'], 'template' => '__ITEMS__', 'fallback_template' => '',
            'item' => [
                'html' => '<div class="d-flex flex-column flex-sm-row column-gap-3 px-3 py-2 border-top"><div class="text-muted" style="min-width: 12rem;"><i class="fas fa-fw fa-tag me-1 opacity-75" aria-hidden="true"></i>__LABEL__</div><div class="text-break">__VALUE__</div></div>',
                'bindings' => ['__LABEL__' => ['type' => 'text', 'paths' => ['label'], 'skeleton' => '5rem'], '__VALUE__' => ['type' => 'text', 'paths' => ['value'], 'skeleton' => '8rem']],
            ]],
        '__INFO__' => RecordParts::rows([
            ['building', 'Organisation', ['organisation']],
            ['file-import', 'Added by', ['source_label']],
            ['calendar', 'Added on', ['created_at']],
        ]),
    ];
@endphp
<div class="d-grid gap-3 small">
    <x-userinterface::record-header title="__NAME__" picture="__PICTURE__">
        <div class="d-flex flex-wrap column-gap-3">__PHONE__ __EMAIL__</div>
    </x-userinterface::record-header>

    __SCHOOL__

    __ANSWERS__

    <x-userinterface::record-section icon="circle-info" title="Details" flush>__FIELDS__ __INFO__</x-userinterface::record-section>
</div>
<script type="application/json" data-component-bindings>@json($bindings)</script>
