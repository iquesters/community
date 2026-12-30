{{--
    Record component "member.summary": one row of Member records. The member's picture (or initials),
    whether they are on the app, their school years, email and mobile. Filled in the browser from the
    row (Support\MemberCard; see user-interface docs/record-components.md).
--}}
@use('Iquesters\UserInterface\Support\RecordParts')
@php
    $line = fn (string $icon, string $path, string|false|null $skeleton = null) => ['type' => 'template', 'fields' => ['value' => ['paths' => [$path]]], 'condition' => 'value', 'fallback_template' => '',
        'template' => '<div class="text-truncate"><i class="fas fa-fw fa-'.$icon.' me-1 opacity-75" aria-hidden="true"></i>__VALUE__</div>'] + ($skeleton ? ['skeleton' => $skeleton] : []);

    $bindings = [
        '__NAME__' => ['type' => 'text', 'paths' => ['name'], 'fallback' => '—', 'skeleton' => '8rem'],
        '__PICTURE__' => RecordParts::picture(['picture'], ['name']),
        '__STATUS__' => RecordParts::status(['login_label'], ['login_tone']),
        '__SCHOOL__' => $line('graduation-cap', 'school'),
        '__EMAIL__' => $line('envelope', 'email', '10rem'),
        '__PHONE__' => $line('phone', 'phone', '7rem'),
    ];
@endphp
<x-userinterface::record-summary title="__NAME__" picture="__PICTURE__">
    __SCHOOL__
    <div>__EMAIL__</div>
    <div>__PHONE__</div>
</x-userinterface::record-summary>
<script type="application/json" data-component-bindings>@json($bindings)</script>
