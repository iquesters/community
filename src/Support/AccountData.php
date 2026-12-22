<?php

namespace Iquesters\Community\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Iquesters\Community\Models\ApplicationProof;
use Iquesters\Community\Models\MemberRecord;
use Iquesters\Community\Models\MemberRecordMeta;
use Iquesters\Community\Models\MemberSchoolRecord;
use Iquesters\Community\Models\Membership;
use Iquesters\Community\Models\MembershipMeta;
use Iquesters\Community\Models\MembershipSchoolRecord;
use Iquesters\Community\Models\MembershipPeriod;
use Iquesters\Community\Services\Membership\MembershipService;
use Iquesters\Foundation\Support\AccountLifecycle;
use Iquesters\Foundation\System\Traits\Loggable;
use Iquesters\Organisation\Models\Organisation;

/**
 * This module's part when someone deletes their account or merges two (foundation
 * AccountLifecycle, run by user-management):
 *   - eraser: their member records and membership periods stay as "Deleted user" (no email,
 *     mobile or directory details); their application answers and proof files are removed.
 *     Statuses, dates and amounts stay, so the organisation's numbers still add up.
 *   - mover:  member records, memberships and periods move to the kept account; where both
 *     accounts are in the same organisation, both are kept and the admin is told.
 * Nothing blocks a deletion here (a membership being paid for is commerce's order).
 */
final class AccountData
{
    use Loggable;

    public const DELETED_NAME = 'Deleted user';

    public static function register(): void
    {
        if (! class_exists(AccountLifecycle::class)) {
            return;
        }
        AccountLifecycle::eraser('community', fn (int $userId) => self::erase($userId));
        AccountLifecycle::mover('community', fn (int $from, int $to) => self::move($from, $to));
    }

    public static function erase(int $userId): void
    {
        $recordIds = MemberRecord::query()->where('user_id', $userId)->pluck('id');
        MemberRecord::query()->whereIn('id', $recordIds)->update(['name' => self::DELETED_NAME, 'email' => null, 'phone' => null]);
        MemberRecordMeta::query()->whereIn('ref_parent', $recordIds)->delete();
        // Their school history too: the directory would still list it (levels, years, stream).
        MemberSchoolRecord::query()->whereIn('member_record_id', $recordIds)->delete();

        $membershipIds = Membership::query()->where('user_id', $userId)->pluck('id');
        // Everything they entered (as the application's JSON was emptied before): name, email, mobile, terms, answers, school history.
        Membership::query()->whereIn('id', $membershipIds)->update(['applicant_name' => null, 'applicant_email' => null, 'applicant_phone' => null, 'terms_version' => null, 'terms_accepted_at' => null]);
        MembershipMeta::query()->whereIn('ref_parent', $membershipIds)->delete();
        MembershipSchoolRecord::query()->whereIn('membership_id', $membershipIds)->delete();
        $files = [];
        foreach (ApplicationProof::query()->whereIn('membership_id', $membershipIds)->get() as $proof) {
            if ($proof->file_path) {
                $files[$proof->id] = $proof->file_path;
            }
            $proof->delete();
        }
        // The files only once the whole erase is saved: undone, the rows would point to nothing.
        if ($files !== []) {
            DB::afterCommit(fn () => self::removeProofFiles($files));
        }

        MembershipPeriod::query()->where('user_id', $userId)->update(['name' => self::DELETED_NAME, 'email' => null]);
    }

    /** @param  array<int, string>  $files  proof id => path; one that stays is logged, to remove by hand */
    private static function removeProofFiles(array $files): void
    {
        foreach ($files as $proofId => $path) {
            try {
                $removed = Storage::disk(MembershipService::PROOF_DISK)->delete($path);
            } catch (\Throwable $e) {
                $removed = false;
            }
            if (! $removed && Storage::disk(MembershipService::PROOF_DISK)->exists($path)) {
                static::logWarning('A deleted account\'s proof file was not removed: remove it by hand', ['proof' => $proofId, 'path' => $path]);
            }
        }
    }

    /** @return array<int, string> */
    public static function move(int $from, int $to): array
    {
        $notes = [];
        $both = MemberRecord::query()->where('user_id', $to)->pluck('organisation_id')
            ->intersect(MemberRecord::query()->where('user_id', $from)->pluck('organisation_id'))
            ->merge(Membership::query()->where('user_id', $to)->pluck('organisation_id')
                ->intersect(Membership::query()->where('user_id', $from)->pluck('organisation_id')))
            ->unique()->filter();
        foreach (Organisation::query()->whereIn('id', $both)->get() as $organisation) {
            $notes[] = "Both accounts were members of {$organisation->name}: both entries are kept, for its admin to tidy up.";
            static::logInfo('Merged accounts were both members of an organisation', ['organisation_id' => $organisation->id, 'from' => $from, 'to' => $to]);
        }

        MemberRecord::query()->where('user_id', $from)->update(['user_id' => $to]);
        Membership::query()->where('user_id', $from)->update(['user_id' => $to]);
        MembershipPeriod::query()->where('user_id', $from)->update(['user_id' => $to]);

        return $notes;
    }
}
