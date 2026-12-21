<?php

namespace Iquesters\Community\Tests\Feature;

use Iquesters\Community\Models\Membership;
use Iquesters\Community\Services\Membership\MembershipService;
use Iquesters\Community\Support\ApplicationForm;
use Iquesters\Community\Support\MemberPhone;
use Iquesters\Community\Tests\TestCase;

/** The mobile on the membership forms: a country code beside it, checked for that country (as on event registration). */
class MemberPhoneTest extends TestCase
{
    private function apply(array $data = [])
    {
        return $this->postJson('/community/membership', $data + [
            'name' => 'Ann Roy', 'email' => 'ann@example.test', 'school_records' => [['level' => 'icse', 'year' => 2003]], 'accept_terms' => '1',
        ]);
    }

    public function test_the_application_checks_the_mobile_for_its_country(): void
    {
        $organisation = $this->makeOrganisation();
        $this->actingAs($this->makeUser('user'));

        // The form: the country code just before the mobile.
        $ids = array_column(ApplicationForm::schema($organisation)['fields'], 'id');
        $this->assertSame(array_search('phone', $ids, true) - 1, array_search(MemberPhone::CODE_FIELD, $ids, true));

        // Email and mobile must be given on this form.
        $this->postJson('/community/membership', ['name' => 'Ann Roy', 'school_records' => [['level' => 'icse', 'year' => 2003]], 'accept_terms' => '1'])
            ->assertStatus(422)->assertJsonValidationErrors(['email', 'phone']);
        $fields = collect(ApplicationForm::schema($organisation)['fields'])->keyBy('id');
        $this->assertTrue($fields['email']['required'] && $fields['phone']['required']);
        // The Terms / Privacy links sit under the "I agree" checkbox.
        $this->assertNotEmpty($fields['accept_terms']['links']);

        // Not an Indian mobile; not a UAE mobile with +971.
        $this->apply(['phone_code' => '+91', 'phone' => '12345'])->assertStatus(422)->assertJsonValidationErrors('phone');
        $this->apply(['phone_code' => '+971', 'phone' => '9800000001'])->assertStatus(422)->assertJsonValidationErrors('phone');
        $this->apply(['phone_code' => '+999', 'phone' => '9800000001'])->assertStatus(422)->assertJsonValidationErrors('phone_code');

        // A good one: kept with its code; the form shows it back split.
        $this->apply(['phone_code' => '+91', 'phone' => '98000 00001'])->assertOk();
        $this->assertSame('+919800000001', Membership::firstOrFail()->application_data['phone']);
        $this->assertSame(['+91', '98000 00001'], MemberPhone::split('+919800000001'));
        $this->assertSame(['+971', '50 123 4567'], MemberPhone::split('+971 50 123 4567'));
        $this->assertSame(['+91', '98000 00001'], MemberPhone::split('9800000001'));
    }

    public function test_a_member_corrects_the_mobile_with_its_country_code(): void
    {
        $organisation = $this->makeOrganisation();
        $user = $this->makeUser('user');
        $service = app(MembershipService::class);
        $membership = $service->approve(
            $service->apply($user, $organisation, ['name' => 'Ann Roy', 'phone_code' => '+91', 'phone' => '9800000001', 'school_records' => [['level' => 'icse', 'year' => 2003]]]),
            $this->makeUser('super-admin')->id
        );
        $this->actingAs($user);

        // The details page: the code apart from the number.
        $this->get("/community/membership/details/{$membership->uid}")->assertOk()
            ->assertViewHas('formData', fn ($d) => $d['phone_code'] === '+91' && $d['phone'] === '98000 00001');

        $base = ['name' => 'Ann Roy', 'email' => 'ann@example.test', 'school_records' => [['level' => 'icse', 'year' => 2003]]];
        $this->putJson("/community/membership/details/{$membership->uid}", $base + ['phone_code' => '+971', 'phone' => '9800000001'])
            ->assertStatus(422)->assertJsonValidationErrors('phone');
        $this->putJson("/community/membership/details/{$membership->uid}", $base + ['phone_code' => '+971', 'phone' => '50 123 4567'])->assertOk();
        $this->assertSame('+971501234567', $membership->fresh()->memberRecord->phone);
    }
}
