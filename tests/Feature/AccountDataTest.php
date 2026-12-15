<?php

namespace Iquesters\Community\Tests\Feature;

use Illuminate\Support\Facades\Storage;
use Iquesters\Community\Models\ApplicationProof;
use Iquesters\Community\Models\MemberRecord;
use Iquesters\Community\Models\MemberRecordMeta;
use Iquesters\Community\Models\Membership;
use Iquesters\Community\Services\Membership\MembershipService;
use Iquesters\Community\Support\SchoolLevels;
use Iquesters\Community\Tests\TestCase;
use Iquesters\Foundation\Support\AccountLifecycle;

/** Members' part in deleting an account and merging two (foundation AccountLifecycle). */
class AccountDataTest extends TestCase
{
    private function record(int $organisationId, int $userId, string $name = 'Asha Roy'): MemberRecord
    {
        return MemberRecord::create(['organisation_id' => $organisationId, 'user_id' => $userId, 'name' => $name, 'email' => 'asha@example.test', 'phone' => '+919800000001', 'source' => 'registration']);
    }

    public function test_deleting_keeps_the_member_record_as_deleted_user_without_details(): void
    {
        $club = $this->makeOrganisation('Club');
        $asha = $this->makeUser();
        $record = $this->record($club->id, $asha->id);
        MemberRecordMeta::create(['ref_parent' => $record->id, 'meta_key' => 'batch', 'meta_value' => '2004']);

        AccountLifecycle::erase($asha->id);

        $record = $record->fresh();
        $this->assertNotNull($record, 'the record stays (the numbers still add up)');
        $this->assertSame('Deleted user', $record->name);
        $this->assertNull($record->email);
        $this->assertNull($record->phone);
        $this->assertSame(0, MemberRecordMeta::query()->where('ref_parent', $record->id)->count());
    }

    public function test_deleting_also_removes_the_school_history_and_the_proof_file(): void
    {
        Storage::fake(MembershipService::PROOF_DISK);
        $club = $this->makeOrganisation('Club');
        $asha = $this->makeUser();
        $record = $this->record($club->id, $asha->id);
        SchoolLevels::attach($record, [['level' => 'icse', 'year' => 2003]]);
        $membership = Membership::create(['organisation_id' => $club->id, 'user_id' => $asha->id, 'status' => Membership::STATUS_APPROVED, 'application_data' => ['name' => 'Asha Roy']]);
        Storage::disk(MembershipService::PROOF_DISK)->put('proofs/asha.png', 'id card');
        ApplicationProof::create(['membership_id' => $membership->id, 'field' => 'id_card', 'kind' => 'file', 'label' => 'ID card', 'file_path' => 'proofs/asha.png']);

        AccountLifecycle::erase($asha->id);

        // Not listed in the directory with their levels and years; the identity file is gone.
        $this->assertSame(0, $record->fresh()->schoolRecords()->count());
        $this->assertSame(0, ApplicationProof::query()->count());
        Storage::disk(MembershipService::PROOF_DISK)->assertMissing('proofs/asha.png');
    }

    public function test_after_merging_an_approved_membership_is_not_hidden_by_the_others_newer_one(): void
    {
        $club = $this->makeOrganisation('Club');
        $old = $this->makeUser();
        $keep = $this->makeUser();
        $approved = Membership::create(['organisation_id' => $club->id, 'user_id' => $keep->id, 'status' => Membership::STATUS_APPROVED]);
        Membership::create(['organisation_id' => $club->id, 'user_id' => $old->id, 'status' => Membership::STATUS_REJECTED]);

        AccountLifecycle::move($old->id, $keep->id);

        $this->assertSame($approved->id, app(MembershipService::class)->current($keep, $club)->id);
    }

    public function test_merging_moves_the_records_and_says_when_both_were_members(): void
    {
        $club = $this->makeOrganisation('Club');
        $other = $this->makeOrganisation('Other Club');
        $old = $this->makeUser();
        $keep = $this->makeUser();
        $this->record($club->id, $old->id, 'Asha R');
        $this->record($other->id, $old->id, 'Asha R');
        $this->record($club->id, $keep->id);

        $notes = AccountLifecycle::move($old->id, $keep->id);

        $this->assertSame(['Both accounts were members of Club: both entries are kept, for its admin to tidy up.'], $notes);
        $this->assertSame(3, MemberRecord::query()->where('user_id', $keep->id)->count());
        $this->assertSame(0, MemberRecord::query()->where('user_id', $old->id)->count());
    }
}
