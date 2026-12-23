<?php

namespace Iquesters\Community\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Iquesters\Community\Models\MemberRecord;
use Iquesters\Community\Models\MemberSchoolRecord;
use Iquesters\Community\Support\CommunityAccess;
use Iquesters\Community\Support\CommunityCategories;
use Iquesters\Community\Support\OrganisationMenuItems;
use Iquesters\Community\Support\SchoolForms;
use Iquesters\Community\Support\SchoolLevels;
use Iquesters\Foundation\Activity\ActivityLog;
use Iquesters\Foundation\System\Traits\Loggable;
use Iquesters\Organisation\Http\Controllers\Concerns\FollowsHeaderOrganisation;
use Iquesters\Organisation\Models\Organisation;

/**
 * School records and levels, for the admins of the member's organisation:
 * - a member's records (Members → record section, and its edit page);
 * - an organisation's levels (Community → School levels).
 */
class SchoolRecordController extends Controller
{
    use FollowsHeaderOrganisation, Loggable;

    private const NOT_A_SCHOOL = 'School levels are for a school alumni association (set under Membership form).';

    /** Record section of the Members table: what they completed at the school, and a link to edit it. */
    public function section(Request $request, string $uid): View
    {
        $record = $this->record($request, $uid);

        return view('community::members.school-section', [
            'record' => $record,
            'summary' => SchoolLevels::describe($record->organisation, $record->schoolRecords),
        ]);
    }

    public function edit(Request $request, string $uid): View
    {
        $record = $this->record($request, $uid);
        // Not asked in this kind of community: no form to change them.
        abort_unless(CommunityCategories::hasSchoolRecords($record->organisation), 404);

        return view('community::members.school-edit', [
            'record' => $record,
            'formId' => SchoolForms::recordsSlug($record->organisation),
            'formData' => ['uid' => $record->uid, 'school_records' => SchoolLevels::rows($record->schoolRecords)],
        ]);
    }

    /** Replace the member's school records with the form's rows. */
    public function update(Request $request, string $uid): JsonResponse
    {
        $record = $this->record($request, $uid);
        // Its kind of community doesn't keep school records (they read as none here): refused,
        // so the ones saved before the kind changed stay as they are.
        if (! CommunityCategories::hasSchoolRecords($record->organisation)) {
            return response()->json(['success' => false, 'message' => "This community doesn't keep school records, so they can't be changed here."], 422);
        }
        [$rows, $errors] = SchoolLevels::validate($record->organisation, (array) $request->input('school_records', []), false);
        if ($errors !== []) {
            return response()->json(['success' => false, 'message' => 'Please check the highlighted rows.', 'errors' => array_map(fn ($m) => [$m], $errors)], 422);
        }

        DB::transaction(function () use ($record, $rows, $request) {
            MemberSchoolRecord::query()->where('member_record_id', $record->id)
                ->whereNotIn('level', array_column($rows, 'level') ?: ['-'])->delete();
            SchoolLevels::attach($record, $rows, $request->user()->id);
        });
        static::logInfo('School records saved', ['record' => $record->uid, 'by' => $request->user()->id]);
        ActivityLog::record('community.school_records_changed', $record);

        return response()->json(['success' => true, 'message' => 'School records saved.']);
    }

    /** Sidebar "School levels": those of the organisation chosen in the header. */
    public function levelsIndex(Request $request): View
    {
        $ids = CommunityAccess::manageableOrganisationIds($request->user());
        if (OrganisationMenuItems::on()) {
            // Organisations of many kinds: school levels are a school alumni association's.
            $ids = Organisation::query()->whereIn('id', $ids)->get()
                ->filter(fn (Organisation $o) => CommunityCategories::isSchool($o))->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
            abort_if($ids === [], 404, self::NOT_A_SCHOOL);
        }

        return $this->forHeaderOrganisation($request, $ids, 'School levels', fn (Organisation $o) => $this->levelsPage($o));
    }

    /** The older address, with the organisation in it. */
    public function levelsEdit(Request $request, string $uid): View|RedirectResponse
    {
        return $this->openInHeader($request, $this->organisation($request, $uid), 'community.school-levels.index', fn (Organisation $o) => $this->levelsPage($o));
    }

    private function levelsPage(Organisation $organisation): View
    {
        return view('community::members.school-levels', [
            'organisation' => $organisation,
            'formId' => SchoolForms::LEVELS,
            'formData' => ['uid' => $organisation->uid, 'levels' => SchoolLevels::for($organisation), 'first_year' => SchoolLevels::firstYear($organisation)],
            'ownLevels' => $organisation->getMetaValue(SchoolLevels::META) !== null,
        ]);
    }

    public function levelsUpdate(Request $request, string $uid): JsonResponse
    {
        $organisation = $this->organisation($request, $uid);
        $request->validate([
            'levels' => ['required', 'array', 'min:1', 'max:10'],
            'levels.*.key' => ['required', 'string', 'max:32', 'regex:/^[A-Za-z0-9_ -]+$/', 'not_in:left,Left,LEFT'],
            'levels.*.label' => ['required', 'string', 'max:64'],
            'levels.*.class' => ['required', 'integer', 'between:1,12'],
            'levels.*.from_year' => ['nullable', 'integer', 'between:1800,2100'],
            // The earliest year people passed out or left (not the association's founding).
            'first_year' => ['nullable', 'integer', 'between:1800,'.now()->year],
        ], [], ['first_year' => 'earliest year of passing', 'levels.*.key' => 'short code', 'levels.*.label' => 'name', 'levels.*.class' => 'class', 'levels.*.from_year' => 'first year']);

        $levels = collect($request->input('levels'))->map(fn ($l) => [
            'key' => SchoolLevels::key((string) $l['key']),
            'label' => trim((string) $l['label']),
            'class' => (int) $l['class'],
            'from_year' => isset($l['from_year']) && $l['from_year'] !== '' ? (int) $l['from_year'] : null,
        ]);
        if ($levels->pluck('key')->duplicates()->isNotEmpty()) {
            return response()->json(['success' => false, 'message' => 'Each short code can be used once.', 'errors' => ['levels' => ['Each short code can be used once.']]], 422);
        }

        // A level people already have records of can't disappear (their records would lose their name).
        $used = MemberSchoolRecord::query()
            ->whereIn('member_record_id', MemberRecord::query()->where('organisation_id', $organisation->id)->select('id'))
            ->where('level', '!=', SchoolLevels::LEFT)->distinct()->pluck('level');
        $missing = $used->diff($levels->pluck('key'));
        if ($missing->isNotEmpty()) {
            $message = 'These levels have members\' records, so keep them: '.$missing->implode(', ').'.';

            return response()->json(['success' => false, 'message' => $message, 'errors' => ['levels' => [$message]]], 422);
        }

        $organisation->setMetaValue(SchoolLevels::META, json_encode($levels->sortBy('class')->values()->all(), JSON_UNESCAPED_UNICODE));
        $first = $request->input('first_year');
        $organisation->setMetaValue(SchoolLevels::META_FIRST_YEAR, $first !== null && $first !== '' ? (string) (int) $first : null);
        static::logInfo('School levels saved', ['organisation' => $organisation->uid, 'by' => $request->user()->id]);
        ActivityLog::record('community.school_levels_changed', $organisation, [], (int) $organisation->id);

        return response()->json(['success' => true, 'message' => 'Levels saved. The application form now uses them.']);
    }

    private function record(Request $request, string $uid): MemberRecord
    {
        $record = MemberRecord::query()->with(['organisation', 'schoolRecords'])->where('uid', $uid)->firstOrFail();
        abort_unless(CommunityAccess::canManageOrganisation($request->user(), $record->organisation_id ? (int) $record->organisation_id : null), 404);

        return $record;
    }

    private function organisation(Request $request, string $uid): Organisation
    {
        $organisation = Organisation::query()->where('uid', $uid)->firstOrFail();
        abort_unless(CommunityAccess::canManageOrganisation($request->user(), (int) $organisation->id), 404);
        // With the Organisation menu (organisations of many kinds): a school alumni association's only.
        abort_if(OrganisationMenuItems::on() && ! CommunityCategories::isSchool($organisation), 404, self::NOT_A_SCHOOL);

        return $organisation;
    }
}
