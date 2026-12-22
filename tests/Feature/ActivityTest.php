<?php

namespace Iquesters\Community\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Iquesters\Community\Models\MemberRecord;
use Iquesters\Community\Models\Membership;
use Iquesters\Community\Services\Membership\MembershipService;
use Iquesters\Community\Tests\TestCase;
use Iquesters\Foundation\Activity\ActivityLog;
use Iquesters\Foundation\Models\Activity;

/** Who approved a member or changed a record (foundation's activity log). */
class ActivityTest extends TestCase
{
    /** @return array<int, array{0: string, 1: array<string, string>}> action, details (without the device) */
    private function entries(): array
    {
        return Activity::query()->orderBy('id')->get()
            ->map(fn (Activity $a) => [$a->action, array_diff_key($a->metaValues(), array_flip(ActivityLog::DEVICE_KEYS))])->all();
    }

    private function assertNowhere(string ...$words): void
    {
        $rows = json_encode([DB::table('activities')->get(), DB::table('activity_metas')->whereNotIn('meta_key', ActivityLog::DEVICE_KEYS)->get()]);
        foreach ($words as $word) {
            $this->assertStringNotContainsStringIgnoringCase($word, $rows);
        }
    }

    private function application(int $organisationId): Membership
    {
        return Membership::create(['organisation_id' => $organisationId, 'user_id' => $this->makeUser()->id, 'status' => Membership::STATUS_APPLIED, 'application_data' => ['name' => 'Ann Roy', 'email' => 'ann@example.test']]);
    }

    public function test_memberships_decided_by_an_admin_and_by_the_system(): void
    {
        $organisation = $this->makeOrganisation();
        $this->actingAs($admin = $this->makeUser('super-admin'));
        Activity::query()->delete();
        $service = app(MembershipService::class);
        $service->hold($held = $this->application($organisation->id), $admin->id, 'Which year did Ann leave?');
        $service->reject($held->fresh(), $admin->id, 'Not Ann');
        $service->approve($this->application($organisation->id), $admin->id);
        // Paid online while someone is signed in: nobody approved it.
        $service->approve($paid = $this->application($organisation->id), null);

        $mine = Activity::query()->where('action', 'like', 'community.%')->orderBy('id')->get();
        $this->assertSame(['community.membership_held', 'community.membership_rejected', 'community.membership_approved', 'community.membership_approved'], $mine->pluck('action')->all());
        $this->assertSame([$admin->id, $admin->id, $admin->id, null], $mine->pluck('user_id')->map(fn ($id) => $id === null ? null : (int) $id)->all());
        $system = $mine->last();
        $this->assertSame([$paid->uid, 'system', '0'], [$system->record_uid, $system->role, (string) $system->created_by]);
        $this->assertArrayNotHasKey('ip', $system->metaValues());
        $this->assertNowhere('Ann');
    }

    public function test_a_record_says_which_details_changed_not_what_they_say(): void
    {
        $organisation = $this->makeOrganisation();
        $this->actingAs($this->makeUser('super-admin'));
        $record = MemberRecord::create(['organisation_id' => $organisation->id, 'name' => 'Ann Roy', 'email' => 'ann@example.test', 'source' => 'manual', 'status' => 'active']);
        Activity::query()->delete();
        $values = ['organisation_id' => $organisation->id, 'name' => 'Ann Roy', 'email' => 'ann@example.test'];
        $this->putJson("/community/members/{$record->uid}", $values)->assertOk(); // nothing changed
        $this->putJson("/community/members/{$record->uid}", ['phone' => '+91 98300-12345'] + $values)->assertOk();

        $this->assertEquals([['community.record_changed', ['changed' => 'phone']]], $this->entries());
        $this->assertNowhere('9830012345', 'Ann');
    }
}
