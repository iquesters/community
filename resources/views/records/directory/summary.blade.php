{{--
    Record component "directory.summary": one row of the Directory. The name, the school years and the
    first public fields; never an email or mobile. The directory has no pictures. Filled in the browser
    from the row (Support\MemberCard; see user-interface docs/record-components.md).
--}}
@use('Iquesters\UserInterface\Support\RecordParts')
@php
    $bindings = [
        '__NAME__' => ['type' => 'text', 'paths' => ['name'], 'fallback' => '—', 'skeleton' => '9rem'],
        '__SCHOOL__' => RecordParts::text('graduation-cap', ['school'], '8rem'),
        '__ABOUT__' => RecordParts::text('tag', ['about_label'], '10rem'),
    ];
@endphp
<x-userinterface::record-summary title="__NAME__" badge="">
    <div class="text-truncate">__SCHOOL__</div>
    <div class="text-truncate">__ABOUT__</div>
</x-userinterface::record-summary>
<script type="application/json" data-component-bindings>@json($bindings)</script>
