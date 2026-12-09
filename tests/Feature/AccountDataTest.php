<?php

namespace Iquesters\Community\Tests\Feature;

use Iquesters\Community\Models\MemberRecord;
use Iquesters\Community\Models\MemberRecordMeta;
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
