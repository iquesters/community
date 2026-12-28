<?php

namespace Iquesters\Community\Services\Membership;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Iquesters\Community\Models\ApplicationProof;
use Iquesters\Community\Models\CommunityField;
use Iquesters\Community\Models\MemberRecord;
use Iquesters\Community\Models\Membership;
use Iquesters\Community\Models\MembershipPeriod;
use Iquesters\Community\Models\MembershipStatusHistory;
use Iquesters\Community\Support\CommunityNotifications;
use Iquesters\Community\Support\DirectoryFields;
use Iquesters\Community\Support\MemberMatcher;
use Iquesters\Community\Support\MemberPhone;
use Iquesters\Community\Support\MemberValue;
use Iquesters\Community\Support\ProofFields;
use Iquesters\Community\Support\SchoolLevels;
use Iquesters\Foundation\Activity\ActivityLog;
use Iquesters\Foundation\Support\Author;
use Iquesters\Foundation\Support\Hook;
use Iquesters\Foundation\Support\UserModel;
use Iquesters\Foundation\System\Traits\Loggable;
use Iquesters\Organisation\Models\Organisation;
use Spatie\Permission\Models\Role;

/**
 * Applications and their approval.
 *
 * A person applies with their directory details and proof. Admins then approve
 * (linking the user to an existing record of the school's data, or creating a
 * new record from the application), put it on hold, or reject it. Every change
 * is kept in membership_status_histories. Payment comes later, after approval.
 */
class MembershipService
{
    use Loggable;

    public const PROOF_DISK = 'local';

    /** The user's latest membership of the organisation, if any. */
    public function current(Authenticatable $user, Organisation $organisation): ?Membership
    {
        // An approved membership first (two accounts combined may both have one there:
        // a newer application from the other account must not hide it), else the latest.
        return Membership::query()
            ->where('organisation_id', $organisation->id)
            ->where('user_id', $user->getAuthIdentifier())
            ->orderByRaw('case when status = ? then 0 else 1 end', [Membership::STATUS_APPROVED])
            ->latest('id')
            ->first();
    }

    /**
     * Apply, or send an application on hold again with changes.
     *
     * @param  array<string, mixed>  $data  directory field id => value
     * @param  array<string, string|UploadedFile|null>  $proofs  proof field id => value or file
     *
     * @throws ValidationException
     * @throws \DomainException when the user already has an open or approved membership
     */
    public function apply(Authenticatable $user, Organisation $organisation, array $data, array $proofs = []): Membership
    {
        $current = $this->current($user, $organisation);
        if ($current && $current->status === Membership::STATUS_APPROVED) {
            throw new \DomainException('You are already a member.');
        }
        if ($current && $current->status === Membership::STATUS_APPLIED) {
            throw new \DomainException('Your application is waiting for a decision.');
        }

        $clean = $this->validated($data, $proofs, $organisation);
        $userId = (int) $user->getAuthIdentifier();

        $membership = DB::transaction(function () use ($current, $organisation, $clean, $proofs, $userId) {
            if ($current && $current->status === Membership::STATUS_ON_HOLD) {
                // The admin asked for more: the same application goes back to the queue.
                $current->update(['application_data' => $clean, 'updated_by' => $userId]);
                $this->storeProofs($current, $proofs);
                $this->move($current, Membership::STATUS_APPLIED, 'Updated by the applicant', $userId);

                return $current;
            }

            $membership = Membership::create([
                'organisation_id' => $organisation->id,
                'user_id' => $userId,
                'status' => Membership::STATUS_APPLIED,
                'application_data' => $clean,
                'created_by' => $userId,
                'updated_by' => $userId,
            ]);
            $this->history($membership, null, Membership::STATUS_APPLIED, null, $userId);
            $this->storeProofs($membership, $proofs);

            return $membership;
        });

        static::logInfo('Membership application sent', ['membership' => $membership->uid, 'user_id' => $userId]);
        ActivityLog::record('community.membership_applied', $membership, [], null, $userId);
        Hook::fire('community.membership.applied', $membership->fresh());

        return $membership->fresh();
    }

    /**
     * Change an application before paying for the membership (its details, proof):
     * still "applied", the same application, noted in its history.
     */
    public function updateApplication(Membership $membership, array $data, array $proofs = []): Membership
    {
        if ($membership->status !== Membership::STATUS_APPLIED) {
            throw new \DomainException('This application can no longer be changed.');
        }
        $clean = $this->validated($data, $proofs, $membership->organisation);
        $userId = (int) $membership->user_id;
        DB::transaction(function () use ($membership, $clean, $proofs, $userId) {
            $membership->update(['application_data' => array_merge($clean, array_intersect_key((array) $membership->application_data, ['_terms' => 1])), 'updated_by' => $userId]);
            $this->storeProofs($membership, $proofs);
            $this->history($membership, Membership::STATUS_APPLIED, Membership::STATUS_APPLIED, 'Changed by the applicant before paying', $userId);
        });

        return $membership->fresh();
    }

    /**
     * Existing records that are probably the applicant, for the admin to link.
     *
     * @return array<int, array{record: MemberRecord, keys: string[], linked_to_other_user: bool}>
     */
    public function matches(Membership $membership): array
    {
        return collect(MemberMatcher::find($membership->organisation_id, (array) $membership->application_data))
            ->map(fn ($match) => $match + [
                'linked_to_other_user' => $match['record']->user_id !== null && (int) $match['record']->user_id !== (int) $membership->user_id,
            ])
            ->values()
            ->all();
    }

    /**
     * Approve: link the applicant to an existing record ($linkRecordUid), or
     * create a record from the application.
     *
     * @throws \DomainException
     */
    public function approve(Membership $membership, ?int $adminId, ?string $linkRecordUid = null, ?string $note = null): Membership
    {
        $this->assertCanMove($membership, Membership::STATUS_APPROVED);

        DB::transaction(function () use ($membership, $adminId, $linkRecordUid, $note) {
            $record = $linkRecordUid
                ? $this->linkRecord($membership, $linkRecordUid, $adminId)
                : $this->createRecord($membership, $adminId);

            $membership->update(['member_record_id' => $record->id]);
            $this->decide($membership, Membership::STATUS_APPROVED, $note, $adminId);
            $this->grantMemberRole($membership);
            $this->joinOrganisation($membership);
            $this->linkPeriods($membership->fresh());
        });

        static::logInfo('Membership approved', ['membership' => $membership->uid, 'admin_id' => $adminId, 'linked' => (bool) $linkRecordUid]);
        // No admin: an online payment approved it.
        ActivityLog::record('community.membership_approved', $membership, ['linked_to_a_record' => (bool) $linkRecordUid], null, $adminId ?? Author::SYSTEM);
        Hook::fire('community.membership.approved', $membership->fresh(), ['validity' => CommunityNotifications::validity($membership)]);

        return $membership->fresh();
    }

    /** Ask the applicant for more; they can change the application and send it again. */
    public function hold(Membership $membership, int $adminId, string $note): Membership
    {
        $this->assertCanMove($membership, Membership::STATUS_ON_HOLD);
        DB::transaction(fn () => $this->decide($membership, Membership::STATUS_ON_HOLD, $note, $adminId));
        ActivityLog::record('community.membership_held', $membership, [], null, $adminId);
        Hook::fire('community.membership.held', $membership->fresh(), ['note' => $note]);

        return $membership->fresh();
    }

    public function reject(Membership $membership, int $adminId, string $note): Membership
    {
        $this->assertCanMove($membership, Membership::STATUS_REJECTED);
        DB::transaction(fn () => $this->decide($membership, Membership::STATUS_REJECTED, $note, $adminId));

        static::logInfo('Membership rejected', ['membership' => $membership->uid, 'admin_id' => $adminId]);
        ActivityLog::record('community.membership_rejected', $membership, [], null, $adminId);
        Hook::fire('community.membership.rejected', $membership->fresh(), ['note' => $note]);

        return $membership->fresh();
    }

    /** @return array<string, ?string> the directory values, normalised */
    private function validated(array $data, array $proofs, ?Organisation $organisation = null): array
    {
        // What they completed at the school (required), reported with the other fields.
        [$schoolRecords, $schoolErrors] = SchoolLevels::validate($organisation, (array) ($data['school_records'] ?? []));

        $fields = DirectoryFields::all($organisation);
        $input = [];
        foreach ($fields as $field) {
            $input[$field['id']] = DirectoryFields::value($field, $data[$field['id']] ?? null);
        }

        $rules = [];
        $attributes = ProofFields::attributes($organisation);
        foreach ($fields as $field) {
            $rules[$field['id']] = DirectoryFields::rulesFor($field);
            $attributes[$field['id']] = $field['label'];
        }

        // The mobile: its country code beside it, the number checked for that country.
        if (isset($rules['phone'])) {
            $input[MemberPhone::CODE_FIELD] = is_scalar($data[MemberPhone::CODE_FIELD] ?? null) ? (string) $data[MemberPhone::CODE_FIELD] : null;
            $rules = array_merge($rules, MemberPhone::rules($rules['phone']));
            $attributes[MemberPhone::CODE_FIELD] = 'Country code';
        }

        $validator = Validator::make($input + ['proof' => $proofs], $rules + ProofFields::rules($organisation), [], $attributes);
        $validator->after(function ($validator) use ($schoolErrors) {
            foreach ($schoolErrors as $key => $message) {
                $validator->errors()->add($key, $message);
            }
        });
        $validator->validate();
        if (array_key_exists(MemberPhone::CODE_FIELD, $input)) {
            $input['phone'] = MemberPhone::combine($input[MemberPhone::CODE_FIELD], $input['phone'] ?? null);
            unset($input[MemberPhone::CODE_FIELD]);
        }

        return $input + ['school_records' => $schoolRecords];
    }

    /**
     * Bug #26: someone uploaded from the school's records signs in with a matching
     * verified email or phone: link the account to that record and approve the
     * membership, without an application. Null when they already have one there.
     */
    public function approveMatched(Authenticatable $user, MemberRecord $record): ?Membership
    {
        $organisation = $record->organisation;
        if (! $organisation || $this->current($user, $organisation)) {
            return null;
        }

        $userId = (int) $user->getAuthIdentifier();
        $membership = DB::transaction(function () use ($record, $organisation, $userId) {
            $fresh = MemberRecord::query()->whereKey($record->id)->lockForUpdate()->first();
            if (! $fresh || $fresh->user_id !== null) {
                return null; // linked meanwhile: never taken over
            }
            $fresh->update(['user_id' => $userId, 'updated_by' => $userId]);

            $membership = Membership::create([
                'organisation_id' => $organisation->id,
                'user_id' => $userId,
                'member_record_id' => $fresh->id,
                'status' => Membership::STATUS_APPROVED,
                'application_data' => ['name' => $fresh->name, 'email' => $fresh->email, 'phone' => $fresh->phone],
                'decided_at' => now(),
                'decision_note' => "Matched the school's records",
                'created_by' => $userId,
                'updated_by' => $userId,
            ]);
            $this->history($membership, null, Membership::STATUS_APPROVED, "Matched the school's records", $userId);
            $this->grantMemberRole($membership);
            $this->joinOrganisation($membership);
            // Periods paid for this record before they had an account (e.g. an alumnus guest at the meet).
            $this->linkPeriods($membership);

            return $membership;
        });
        if ($membership) {
            Hook::fire('community.membership.approved', $membership, ['validity' => CommunityNotifications::validity($membership)]);
        }

        if ($membership) {
            static::logInfo('Membership approved from a matching record', ['membership' => $membership->uid, 'user_id' => $userId]);
            ActivityLog::record('community.membership_matched', $membership, [], null, $userId);
        }

        return $membership;
    }

    /**
     * A paid membership (a commerce order's membership line): the person's open
     * application, else a new one from what they entered; approved when
     * $approve (the event's "together" setting), linking the school's record of
     * them when exactly one unlinked record has their email. Already a member:
     * that membership, unchanged. $adminId: who confirmed the payment; null (System) when
     * it was paid online and nobody did.
     *
     * @param  array{name?: ?string, email?: ?string, phone?: ?string, gender?: ?string}  $person
     */
    public function fromPayment(Authenticatable $user, Organisation $organisation, array $person, bool $approve, ?int $adminId, string $note): Membership
    {
        $current = $this->current($user, $organisation);
        if ($current && $current->status === Membership::STATUS_APPROVED) {
            return $current;
        }
        $userId = (int) $user->getAuthIdentifier();

        return DB::transaction(function () use ($current, $organisation, $person, $approve, $adminId, $note, $userId, $user) {
            $membership = $current && $current->isOpen() ? $current : null;
            if (! $membership) {
                $membership = Membership::create([
                    'organisation_id' => $organisation->id,
                    'user_id' => $userId,
                    'status' => Membership::STATUS_APPLIED,
                    'application_data' => array_filter([
                        'name' => $person['name'] ?? $user->name ?? null,
                        'email' => MemberValue::email($person['email'] ?? $user->email ?? null),
                        'phone' => MemberValue::phone($person['phone'] ?? null),
                        'gender' => $person['gender'] ?? null,
                    ], fn ($v) => $v !== null && $v !== '') + (array) ($person['details'] ?? []),
                    'created_by' => $userId,
                    'updated_by' => $userId,
                ]);
                $this->history($membership, null, Membership::STATUS_APPLIED, $note, $userId);
            }
            if (! $approve) {
                return $membership->fresh();
            }

            $record = $this->recordFor($organisation, $userId, (string) ($membership->application_data['email'] ?? ''));
            $membership = $this->approve($membership, $adminId, $record?->uid, $note);
            $gender = $person['gender'] ?? null;
            if ($gender && $membership->memberRecord && ! $membership->memberRecord->getMetaValue('gender')) {
                $membership->memberRecord->setMetaValue('gender', $gender, $adminId ?? Author::SYSTEM);
            }

            return $membership;
        });
    }

    /** The school's record to link: the user's own, else the one unlinked record with their email. */
    private function recordFor(Organisation $organisation, int $userId, string $email): ?MemberRecord
    {
        $base = fn () => MemberRecord::query()->where('organisation_id', $organisation->id)->where('status', '!=', 'deleted');
        if ($own = $base()->where('user_id', $userId)->first()) {
            return $own;
        }
        $email = MemberValue::email($email);
        if (! $email) {
            return null;
        }
        $matches = $base()->whereNull('user_id')->whereRaw('LOWER(email) = ?', [$email])->limit(2)->get();

        return $matches->count() === 1 ? $matches->first() : null;
    }

    /** Periods paid for the member's record (before the membership existed) now belong to it. */
    private function linkPeriods(Membership $membership): void
    {
        if (! $membership->member_record_id || ! Schema::hasTable('membership_periods')) {
            return;
        }
        MembershipPeriod::query()
            ->where('member_record_id', $membership->member_record_id)
            ->whereNull('membership_id')
            ->update(['membership_id' => $membership->id, 'user_id' => $membership->user_id]);
    }

    /** A member's proof from their details form (identifiers replaced, new files added). */
    public function saveProofs(Membership $membership, array $proofs): void
    {
        $this->storeProofs($membership, $proofs);
    }

    private function storeProofs(Membership $membership, array $proofs): void
    {
        foreach (ProofFields::all($membership->organisation) as $field) {
            $value = $proofs[$field['id']] ?? null;

            if ($field['kind'] === ApplicationProof::KIND_FILE) {
                if (! $value instanceof UploadedFile) {
                    continue;
                }
                $path = $value->store(ApplicationProof::DIRECTORY.'/'.$membership->uid, self::PROOF_DISK);
                $membership->proofs()->create([
                    'field' => $field['id'],
                    'kind' => ApplicationProof::KIND_FILE,
                    'label' => $field['label'],
                    'file_path' => $path,
                    'original_name' => mb_substr($value->getClientOriginalName(), 0, 255),
                    'mime_type' => $value->getMimeType(),
                    'size' => $value->getSize(),
                ]);

                continue;
            }

            $text = is_scalar($value) ? MemberValue::text((string) $value) : null;
            if ($text === null) {
                continue;
            }
            // One value per identifier: a re-sent application replaces it.
            $membership->proofs()->updateOrCreate(
                ['field' => $field['id'], 'kind' => ApplicationProof::KIND_IDENTIFIER],
                ['label' => $field['label'], 'value' => mb_substr($text, 0, 255)]
            );
        }
    }

    private function linkRecord(Membership $membership, string $uid, ?int $adminId): MemberRecord
    {
        // Paid online, nobody approving: the system, also when the buyer is signed in.
        $by = $adminId ?? Author::SYSTEM;
        $record = MemberRecord::query()
            ->where('uid', $uid)
            ->where('status', '!=', 'deleted')
            ->lockForUpdate()
            ->first();

        if (! $record || (int) $record->organisation_id !== (int) $membership->organisation_id) {
            throw new \DomainException('That record is not in this organisation.');
        }
        if ($record->user_id !== null && (int) $record->user_id !== (int) $membership->user_id) {
            throw new \DomainException('That record is already linked to another person.');
        }

        // The school's data stays as it is; only the login is linked, and levels the
        // record doesn't have yet are added from the application (e.g. their ISC year).
        $record->update(['user_id' => $membership->user_id, 'updated_by' => $by]);
        $have = $record->schoolRecords()->pluck('level')->all();
        SchoolLevels::attach($record, collect((array) ($membership->application_data['school_records'] ?? []))
            ->reject(fn ($r) => in_array($r['level'] ?? null, $have, true))->values()->all(), $by);
        // So are answers to the organisation's own questions the record has none for.
        $answered = array_keys(array_filter($record->metaValues(), fn ($value) => trim((string) $value) !== ''));
        $this->copyAnswers($membership, $record, $answered, $by);

        return $record;
    }

    private function createRecord(Membership $membership, ?int $adminId): MemberRecord
    {
        $data = (array) $membership->application_data;
        $record = MemberRecord::create([
            'organisation_id' => $membership->organisation_id,
            'user_id' => $membership->user_id,
            'name' => $data['name'] ?? 'Unknown',
            'email' => MemberValue::email($data['email'] ?? null),
            'phone' => MemberValue::phone($data['phone'] ?? null),
            'source' => MemberRecord::SOURCE_REGISTRATION,
            'status' => 'active',
            'created_by' => $adminId ?? Author::SYSTEM,
            'updated_by' => $adminId ?? Author::SYSTEM,
        ]);

        $copied = [];
        foreach (DirectoryFields::all($membership->organisation) as $field) {
            $copied[] = $field['id'];
            $value = $data[$field['id']] ?? null;
            if ($field['meta'] && $value !== null && $value !== '') {
                $record->setMetaValue($field['id'], (string) $value, $adminId ?? Author::SYSTEM);
            }
        }
        // Answers to the organisation's questions hidden since they applied are kept too.
        $this->copyAnswers($membership, $record, $copied, $adminId);
        SchoolLevels::attach($record, (array) ($data['school_records'] ?? []), $adminId ?? Author::SYSTEM);

        return $record;
    }

    /**
     * The application's answers to the organisation's own questions (hidden ones too) on the
     * member record.
     *
     * @param  string[]  $except  questions left as the record has them
     */
    private function copyAnswers(Membership $membership, MemberRecord $record, array $except, ?int $by): void
    {
        $data = (array) $membership->application_data;
        $keys = CommunityField::query()
            ->where('organisation_id', (int) $membership->organisation_id)
            ->whereNotIn('key', $except)->pluck('key');
        foreach ($keys as $key) {
            $value = $data[$key] ?? null;
            if (is_scalar($value) && trim((string) $value) !== '') {
                $record->setMetaValue($key, (string) $value, $by ?? Author::SYSTEM);
            }
        }
    }

    /** Approved: the user also gets the member role (conf member_role); their other roles stay. */
    private function grantMemberRole(Membership $membership): void
    {
        $role = trim((string) DirectoryFields::conf()->member_role);
        $user = $membership->user_id ? UserModel::query()->find($membership->user_id) : null;

        if ($role === '' || ! $user || ! method_exists($user, 'assignRole')) {
            return;
        }

        Role::findOrCreate($role, 'web');
        $user->assignRole($role);
    }

    /** Approved: the user belongs to the organisation (they can open its profile). */
    private function joinOrganisation(Membership $membership): void
    {
        $user = $membership->user_id ? UserModel::query()->find($membership->user_id) : null;

        if (! $user || ! method_exists($user, 'organisations')) {
            return;
        }

        // As a member: approval never makes anyone an organisation admin (an
        // org-admin elsewhere keeps only that). An existing role here is kept.
        $roles = 'Iquesters\\Organisation\\Support\\OrganisationRoles';
        $organisation = $membership->organisation;
        if ($organisation && class_exists($roles) && $roles::available()) {
            $roles::join($user, $organisation);
        } else {
            $user->organisations()->syncWithoutDetaching([$membership->organisation_id]);
        }
    }

    private function assertCanMove(Membership $membership, string $status): void
    {
        if (! $membership->canMoveTo($status)) {
            throw new \DomainException(sprintf(
                "This application is %s: it can't be %s now.",
                strtolower($membership->statusLabel()),
                strtolower(Membership::LABELS[$status])
            ));
        }
    }

    private function decide(Membership $membership, string $status, ?string $note, ?int $adminId): void
    {
        $membership->update([
            'decision_note' => $note,
            'decided_by' => $adminId,
            'decided_at' => now(),
            'updated_by' => $adminId ?? Author::SYSTEM,
        ]);
        $this->move($membership, $status, $note, $adminId);
    }

    private function move(Membership $membership, string $status, ?string $note, ?int $userId): void
    {
        $from = $membership->status;
        $membership->update(['status' => $status]);
        $this->history($membership, $from, $status, $note, $userId);
    }

    private function history(Membership $membership, ?string $from, string $to, ?string $note, ?int $userId): void
    {
        MembershipStatusHistory::create([
            'membership_id' => $membership->id,
            'from_status' => $from,
            'to_status' => $to,
            'note' => $note,
            'changed_by' => $userId,
        ]);
    }

    /** The private disk proof files are kept on (never public). */
    public function proofDisk(): FilesystemAdapter
    {
        return Storage::disk(self::PROOF_DISK);
    }
}
