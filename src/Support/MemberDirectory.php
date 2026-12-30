<?php

namespace Iquesters\Community\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Iquesters\Community\Models\MemberRecord;
use Iquesters\Community\Models\Membership;

/**
 * An organisation's directory: its approved members, with their name, school details and the
 * public fields only (never an email or mobile). One set of rules for the Directory table
 * (DirectoryTable) and the API (DirectoryApiController). Who may see it is checked by the caller.
 */
final class MemberDirectory
{
    /** Fields members see of each other besides the name (conf directory_public_fields). */
    public static function publicFields(): array
    {
        $ids = array_filter(array_map('trim', explode(',', (string) DirectoryFields::conf()->directory_public_fields)));

        return collect(DirectoryFields::all())
            ->whereIn('id', $ids)
            ->reject(fn ($field) => in_array($field['id'], ['email', 'phone'], true))
            ->values()
            ->all();
    }

    /**
     * Approved members of the organisations (ids), searchable by name (q) and filtered by a public field.
     *
     * @return array{rows: Collection, total: int}
     */
    public static function page(array $organisationIds, Request $request, int $offset = 0, int $length = 25): array
    {
        $search = trim((string) $request->input('q', ''));
        $publicIds = array_column(self::publicFields(), 'id');
        $like = '%'.addcslashes($search, '%_\\').'%';

        $query = self::members($organisationIds)
            // The table's search: the name, a public field's value (e.g. the section), or a school year (e.g. 2005).
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', $like)
                ->orWhereExists(fn ($m) => $m->selectRaw('1')->from('member_record_metas')
                    ->whereColumn('member_record_metas.ref_parent', 'member_records.id')
                    ->whereIn('meta_key', $publicIds ?: ['-'])
                    ->where('meta_value', 'like', $like))
                ->when(ctype_digit($search), fn ($y) => $y->orWhereExists(fn ($s) => $s->selectRaw('1')->from('member_school_records')
                    ->whereColumn('member_school_records.member_record_id', 'member_records.id')
                    ->where('member_school_records.year', (int) $search)))))
            // ?level=isc&year=2010: everyone of that batch.
            ->when($request->filled('level') || $request->filled('year'), fn ($q) => $q->whereExists(fn ($s) => $s
                ->selectRaw('1')->from('member_school_records')
                ->whereColumn('member_school_records.member_record_id', 'member_records.id')
                ->when($request->filled('level'), fn ($l) => $l->where('level', (string) $request->query('level')))
                ->when($request->filled('year'), fn ($y) => $y->where('year', (int) $request->query('year')))))
            ->when(in_array($request->query('field'), $publicIds, true) && $request->filled('value'), fn ($q) => $q->whereExists(fn ($m) => $m
                ->selectRaw('1')->from('member_record_metas')
                ->whereColumn('member_record_metas.ref_parent', 'member_records.id')
                ->where('meta_key', $request->query('field'))
                ->where('meta_value', (string) $request->query('value'))));

        // A column header sorts by it (Name, or a public field); ?sort=city,name sorts by several (Shift-click).
        $sorted = false;
        foreach (array_filter(explode(',', (string) $request->query('sort', ''))) as $sort) {
            $key = ltrim($sort, '-');
            $direction = str_starts_with($sort, '-') ? 'desc' : 'asc';
            if ($key === 'name') {
                $query->orderBy('member_records.name', $direction);
                $sorted = true;
            } elseif (in_array($key, $publicIds, true)) {
                $query->orderBy(DB::table('member_record_metas')->select('meta_value')
                    ->whereColumn('member_record_metas.ref_parent', 'member_records.id')->where('meta_key', $key)->limit(1), $direction);
                $sorted = true;
            }
        }
        if (! $sorted) {
            $query->orderBy('member_records.name');
        }
        $query->orderBy('member_records.id'); // the same name twice: each on one page only

        $total = (clone $query)->count();

        return ['rows' => $query->skip($offset)->take($length)->get(), 'total' => $total];
    }

    /** One approved member of the organisations; null for anyone else. */
    public static function find(array $organisationIds, string $uid): ?MemberRecord
    {
        return self::members($organisationIds)->where('uid', $uid)->first();
    }

    /** The approved members of the organisations. */
    private static function members(array $organisationIds): Builder
    {
        return MemberRecord::query()
            ->with(['metas', 'schoolRecords', 'organisation.metas'])
            ->whereIn('organisation_id', $organisationIds)
            ->where('status', '!=', 'deleted')
            ->whereIn('id', Membership::query()
                ->whereIn('organisation_id', $organisationIds)
                ->where('status', Membership::STATUS_APPROVED)
                ->whereNotNull('member_record_id')
                ->select('member_record_id'));
    }

    /**
     * A member as the others see them: uid, name, school and each public field by its id.
     *
     * @param  array  $fields  publicFields(), read once for all rows
     */
    public static function row(MemberRecord $member, array $fields): array
    {
        $values = $member->metas->pluck('meta_value', 'meta_key');

        return ['uid' => $member->uid, 'name' => $member->name, 'school' => SchoolLevels::describe($member->organisation, $member->schoolRecords)]
            + collect($fields)->mapWithKeys(fn ($field) => [$field['id'] => $values[$field['id']] ?? null])->all();
    }
}
