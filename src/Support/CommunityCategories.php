<?php

namespace Iquesters\Community\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Iquesters\Community\Models\CommunityField;
use Iquesters\Community\Models\Membership;
use Iquesters\Foundation\System\Traits\Loggable;
use Iquesters\Organisation\Models\Organisation;

/**
 * Kinds of community an organisation can be, each with the questions its
 * membership form starts with (Membership form). An organisation that chose a
 * kind asks its own questions (community_fields: these plus the ones its admins
 * add); one that didn't keeps the app's directory form and school records, as
 * before. Only a school alumni association asks what people completed at the
 * school.
 *
 * Fields: key (the answer's meta key), label, type (CommunityField::TYPES),
 * required, options (choices), help.
 */
class CommunityCategories
{
    use Loggable;

    /** Organisation meta: the kind chosen. */
    public const META = 'community_category';

    public const SCHOOL_ALUMNI = 'school_alumni';

    /** Ids the form uses itself: no question may take them as its key. */
    public const RESERVED = [
        'name', 'email', 'phone', 'phone_code', 'organisation_id', 'organisation_uid', 'user_id', 'details', 'school', 'school_records',
        'proof', 'consent', 'accept_terms', 'membership_offer', 'giving', 'donation_choice', 'donation', 'summary', 'uid', 'status', 'meta',
    ];

    // Saved as male / female / other, as event registrations and the directory save it.
    private const GENDER = ['key' => 'gender', 'label' => 'Gender', 'type' => 'select', 'options' => [
        ['value' => 'male', 'label' => 'Male'], ['value' => 'female', 'label' => 'Female'], ['value' => 'other', 'label' => 'Other'],
    ]];

    /**
     * @return array<string, array{label: string, about: string, school?: bool, details?: string, proof?: string, fields: list<array<string, mixed>>}>
     */
    public static function all(): array
    {
        $year = ['type' => 'number'];

        return [
            self::SCHOOL_ALUMNI => [
                'label' => 'School alumni association',
                'about' => 'Former students of a school. People also say what they completed there (e.g. ICSE 2003) using your School levels.',
                'school' => true,
                'details' => 'As the school would have them, so we can find your record.',
                'proof' => "Helps when the school's records don't have you. Only administrators see it.",
                'fields' => [
                    self::GENDER,
                    ['key' => 'section', 'label' => 'Section', 'type' => 'text'],
                    ['key' => 'roll_number', 'label' => 'Roll number', 'type' => 'text'],
                    ['key' => 'house', 'label' => 'House', 'type' => 'text'],
                ],
            ],
            'college_alumni' => [
                'label' => 'College or university alumni',
                'about' => 'Former students of a college or university: course, department and year.',
                'details' => 'As the college would have them, so we can find your record.',
                'fields' => [
                    self::GENDER,
                    ['key' => 'course', 'label' => 'Course or degree (e.g. B.Tech)', 'type' => 'text', 'required' => true],
                    ['key' => 'department', 'label' => 'Department or branch', 'type' => 'text'],
                    ['key' => 'graduation_year', 'label' => 'Year of graduation', 'required' => true] + $year,
                    ['key' => 'enrolment_number', 'label' => 'Roll or enrolment number', 'type' => 'text'],
                ],
            ],
            'club' => [
                'label' => 'Club',
                'about' => 'A social or recreation club with a membership number.',
                'fields' => [
                    self::GENDER,
                    ['key' => 'membership_number', 'label' => 'Membership number (if you have one)', 'type' => 'text'],
                    ['key' => 'joined_year', 'label' => 'Year you joined'] + $year,
                ],
            ],
            'sports' => [
                'label' => 'Sports or fitness group',
                'about' => 'Runners, cyclists, trekkers, a team: what organisers need on the day.',
                'fields' => [
                    self::GENDER,
                    ['key' => 'date_of_birth', 'label' => 'Date of birth', 'type' => 'date'],
                    ['key' => 'blood_group', 'label' => 'Blood group', 'type' => 'select', 'options' => ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-', "Don't know"]],
                    ['key' => 'emergency_contact', 'label' => 'Emergency contact name', 'type' => 'text', 'required' => true],
                    ['key' => 'emergency_phone', 'label' => 'Emergency contact phone', 'type' => 'tel', 'required' => true],
                    ['key' => 'tshirt_size', 'label' => 'T-shirt size', 'type' => 'select', 'options' => ['XS', 'S', 'M', 'L', 'XL', 'XXL']],
                ],
            ],
            'residents' => [
                'label' => "Residents' association or housing society",
                'about' => 'People living in a building, society or neighbourhood.',
                'details' => 'So the committee knows where you live.',
                'fields' => [
                    ['key' => 'flat_number', 'label' => 'Flat or house number', 'type' => 'text', 'required' => true],
                    ['key' => 'block', 'label' => 'Block, tower or lane', 'type' => 'text'],
                    ['key' => 'residence', 'label' => 'You are the', 'type' => 'radio', 'options' => ['Owner', 'Tenant', 'Family of the owner'], 'required' => true],
                    ['key' => 'household_size', 'label' => 'People living there', 'type' => 'number'],
                ],
            ],
            'professional' => [
                'label' => 'Professional body or association',
                'about' => 'Doctors, lawyers, engineers, accountants…: registration and work.',
                'fields' => [
                    self::GENDER,
                    ['key' => 'registration_number', 'label' => 'Professional registration number', 'type' => 'text'],
                    ['key' => 'designation', 'label' => 'Designation', 'type' => 'text'],
                    ['key' => 'employer', 'label' => 'Where you work', 'type' => 'text'],
                    ['key' => 'experience_years', 'label' => 'Years of experience', 'type' => 'number'],
                ],
            ],
            'ngo' => [
                'label' => 'NGO or volunteer group',
                'about' => 'Volunteers and supporters: how and when they can help.',
                'fields' => [
                    self::GENDER,
                    ['key' => 'city', 'label' => 'City or area', 'type' => 'text'],
                    ['key' => 'skills', 'label' => 'How you can help', 'type' => 'textarea', 'help' => 'E.g. teaching, design, driving, fundraising'],
                    ['key' => 'availability', 'label' => 'When you are free', 'type' => 'radio', 'options' => ['Weekdays', 'Weekends', 'Both', 'Now and then']],
                ],
            ],
            'faith' => [
                'label' => 'Religious or cultural group',
                'about' => 'A temple, church, mosque or gurdwara committee, a puja or festival committee, a cultural society.',
                'fields' => [
                    self::GENDER,
                    ['key' => 'family_members', 'label' => 'People in your family who join', 'type' => 'number'],
                    ['key' => 'address', 'label' => 'Address', 'type' => 'textarea'],
                ],
            ],
            'hobby' => [
                'label' => 'Hobby or interest group',
                'about' => 'Photography, books, music, gardening…',
                'fields' => [
                    self::GENDER,
                    ['key' => 'interests', 'label' => 'What you are interested in', 'type' => 'text'],
                    ['key' => 'experience', 'label' => 'Your experience', 'type' => 'radio', 'options' => ['Beginner', 'Some experience', 'Experienced']],
                ],
            ],
            'workplace' => [
                'label' => 'Workplace or company community',
                'about' => "A company's employees or a team.",
                'fields' => [
                    ['key' => 'employee_id', 'label' => 'Employee ID', 'type' => 'text', 'required' => true],
                    ['key' => 'department', 'label' => 'Department', 'type' => 'text'],
                    ['key' => 'office', 'label' => 'Office or location', 'type' => 'text'],
                ],
            ],
            'students' => [
                'label' => "Students' club or society",
                'about' => 'Students of a school, college or university.',
                'fields' => [
                    self::GENDER,
                    ['key' => 'institution', 'label' => 'School, college or university', 'type' => 'text', 'required' => true],
                    ['key' => 'course', 'label' => 'Course or class', 'type' => 'text'],
                    ['key' => 'year_of_study', 'label' => 'Year of study', 'type' => 'select', 'options' => ['1st', '2nd', '3rd', '4th', '5th', 'Other']],
                ],
            ],
            'parents' => [
                'label' => "Parents' association",
                'about' => "Parents of a school's children.",
                'fields' => [
                    ['key' => 'child_name', 'label' => "Your child's name", 'type' => 'text', 'required' => true],
                    ['key' => 'child_class', 'label' => 'Class and section', 'type' => 'text', 'required' => true],
                    ['key' => 'relation', 'label' => 'You are the', 'type' => 'radio', 'options' => ['Mother', 'Father', 'Guardian'], 'required' => true],
                ],
            ],
            'other' => [
                'label' => 'Something else',
                'about' => 'Start with name, email and mobile, and add your own questions.',
                'fields' => [self::GENDER],
            ],
        ];
    }

    /** @return array<int, array{value: string, label: string}> the kinds, for a choice */
    public static function options(): array
    {
        return collect(self::all())->map(fn ($c, $key) => ['value' => $key, 'label' => $c['label'], 'hint' => $c['about']])->values()->all();
    }

    /** The kind an organisation chose, or null (it keeps the app's directory form). */
    public static function of(?Organisation $organisation): ?string
    {
        if (! $organisation) {
            return null;
        }
        $key = (string) $organisation->getMetaValue(self::META);

        return isset(self::all()[$key]) ? $key : null;
    }

    public static function label(?string $key): ?string
    {
        return $key ? (self::all()[$key]['label'] ?? null) : null;
    }

    /** Whether it chose a kind that asks about the school (a school alumni association); no kind chosen: no. */
    public static function isSchool(?Organisation $organisation): bool
    {
        $key = self::of($organisation);

        return $key !== null && (bool) (self::all()[$key]['school'] ?? false);
    }

    /** The kinds that ask about the school. @return list<string> */
    public static function schoolKinds(): array
    {
        return array_keys(array_filter(self::all(), fn (array $c) => (bool) ($c['school'] ?? false)));
    }

    /** Whether the form asks what people completed at the school: a school alumni association, or (as before) no kind chosen. */
    public static function hasSchoolRecords(?Organisation $organisation): bool
    {
        $key = self::of($organisation);

        return $key === null || (bool) (self::all()[$key]['school'] ?? false);
    }

    /** The line under "Your details". */
    public static function detailsText(?Organisation $organisation): ?string
    {
        $key = self::of($organisation);
        if ($key === null) {
            return 'As the school would have them, so we can find your record.';
        }

        return self::all()[$key]['details'] ?? null;
    }

    /** The line under "Proof". */
    public static function proofText(?Organisation $organisation): string
    {
        $key = self::of($organisation);

        return $key === null
            ? "Helps when the school's records don't have you. Only administrators see it."
            : (self::all()[$key]['proof'] ?? 'Helps the organisers check who you are. Only administrators see it.');
    }

    /**
     * Choose (or change) the organisation's kind of community: its questions are
     * added (those it has already stay as the admins left them). The previous
     * kind's questions nobody answered go; answered ones are hidden, with their answers.
     * The admins' own questions stay.
     */
    public static function apply(Organisation $organisation, string $key, ?int $by = null): void
    {
        $category = self::all()[$key] ?? null;
        if (! $category) {
            throw new \InvalidArgumentException("Unknown kind of community: {$key}");
        }

        DB::transaction(function () use ($organisation, $key, $category, $by) {
            $keys = array_column($category['fields'], 'key');
            $existing = CommunityField::query()->where('organisation_id', $organisation->id)->get()->keyBy('key');

            $leaving = $existing->filter(fn (CommunityField $f) => $f->source === CommunityField::SOURCE_CATEGORY && ! in_array($f->key, $keys, true));
            $answers = self::answeredCounts($organisation, $leaving->pluck('key')->all());
            foreach ($existing as $field) {
                if ($field->source === CommunityField::SOURCE_CATEGORY && ! in_array($field->key, $keys, true)) {
                    ($answers[$field->key] ?? 0) > 0
                        ? $field->update(['status' => CommunityField::STATUS_HIDDEN, 'updated_by' => $by])
                        : $field->delete();
                }
            }

            $sort = (int) CommunityField::query()->where('organisation_id', $organisation->id)->max('sort');
            foreach ($category['fields'] as $preset) {
                $field = $existing->get($preset['key']);
                if ($field) {
                    // Brought back when it was hidden by an earlier change of kind.
                    if ($field->status === CommunityField::STATUS_HIDDEN && $field->source === CommunityField::SOURCE_CATEGORY) {
                        $field->update(['status' => CommunityField::STATUS_ACTIVE, 'updated_by' => $by]);
                    }

                    continue;
                }
                CommunityField::create([
                    'organisation_id' => $organisation->id,
                    'key' => $preset['key'],
                    'label' => $preset['label'],
                    'type' => $preset['type'] ?? 'text',
                    'required' => (bool) ($preset['required'] ?? false),
                    'options' => $preset['options'] ?? null,
                    'help_text' => $preset['help'] ?? null,
                    'sort' => $sort += 10,
                    'status' => CommunityField::STATUS_ACTIVE,
                    'source' => CommunityField::SOURCE_CATEGORY,
                    'created_by' => $by,
                ]);
            }

            $organisation->setMetaValue(self::META, $key);
        });

        static::logInfo('Kind of community chosen', ['organisation' => $organisation->uid, 'category' => $key]);
        self::rebuildForms($organisation);
    }

    /** How many of the organisation's member records have an answer under a key. */
    public static function answered(Organisation $organisation, string $key): int
    {
        return self::answeredCounts($organisation, [$key])[$key];
    }

    /**
     * The same for several keys at once: one count query, and the waiting applications'
     * answers read once (not once for each question).
     *
     * @param  string[]  $keys
     * @return array<string, int> key => how many answered it
     */
    public static function answeredCounts(Organisation $organisation, array $keys): array
    {
        $keys = array_values(array_unique(array_map('strval', $keys)));
        $counts = array_fill_keys($keys, 0);
        if ($keys === []) {
            return $counts;
        }
        $records = DB::table('member_record_metas')
            ->join('member_records', 'member_records.id', '=', 'member_record_metas.ref_parent')
            ->where('member_records.organisation_id', $organisation->id)
            ->whereIn('member_record_metas.meta_key', $keys)
            ->whereNotNull('member_record_metas.meta_value')
            ->where('member_record_metas.meta_value', '!=', '')
            ->groupBy('member_record_metas.meta_key')
            ->selectRaw('member_record_metas.meta_key as meta_key, count(*) as answers')
            ->pluck('answers', 'meta_key');
        foreach ($records as $key => $answers) {
            $counts[(string) $key] += (int) $answers;
        }

        // Applications waiting for a decision: their answers are only in application_data.
        Membership::query()
            ->where('organisation_id', $organisation->id)
            ->whereIn('status', [Membership::STATUS_APPLIED, Membership::STATUS_ON_HOLD])
            ->whereNotNull('application_data')
            ->select(['id', 'application_data'])
            ->lazyById(500)
            ->each(function (Membership $membership) use ($keys, &$counts) {
                $data = (array) $membership->application_data;
                foreach ($keys as $key) {
                    $value = $data[$key] ?? null;
                    if (is_array($value) ? $value !== [] : $value !== null && trim((string) $value) !== '') {
                        $counts[$key]++;
                    }
                }
            });

        return $counts;
    }

    /** A new question's key from its label: "T-shirt size" → tshirt_size; never a reserved or taken one. */
    public static function keyFor(Organisation $organisation, string $label): string
    {
        $base = Str::limit(Str::snake(preg_replace('/[^A-Za-z0-9 ]+/', ' ', Str::ascii($label)) ?: 'question'), 40, '');
        $base = trim(preg_replace('/_+/', '_', $base), '_') ?: 'question';
        if (ctype_digit($base[0]) || in_array($base, self::RESERVED, true) || str_starts_with($base, ApplicationForm::PROOF_PREFIX)) {
            $base = 'q_'.$base;
        }
        $taken = CommunityField::query()->where('organisation_id', $organisation->id)->pluck('key')->all();
        $key = $base;
        for ($n = 2; in_array($key, $taken, true); $n++) {
            $key = $base.'_'.$n;
        }

        return $key;
    }

    /** The organisation's application and details forms follow its questions. */
    public static function rebuildForms(Organisation $organisation): void
    {
        ApplicationForm::syncOne($organisation);
    }

    /**
     * The organisation's own forms ask it too (organisation module's OrganisationQuestions):
     * Start hosting for a community (it must answer), the profile, the super-admins' form.
     */
    public static function registerQuestion(): void
    {
        $registry = 'Iquesters\\Organisation\\Support\\OrganisationQuestions';
        if (! class_exists($registry)) {
            return;
        }
        app($registry)->add(self::META, [
            'field' => fn () => [
                'label' => 'What kind of community is it?',
                'type' => 'select',
                'options' => [['value' => '', 'label' => 'Choose…'], ...self::options()],
                // Where the page is: the Organisation menu with the setting organisation_menu, else Community.
                'helperText' => 'Its membership form asks what this kind of community needs. Change the questions any time in '
                    .(OrganisationMenuItems::on() ? 'Organisation' : 'Community').' → Membership form.',
            ],
            'rules' => fn () => ['string', Rule::in(array_keys(self::all()))],
            'value' => fn (Organisation $organisation) => self::of($organisation),
            // Only a change: choosing the same kind again would bring back questions the admins hid.
            'save' => function (Organisation $organisation, $value, ?int $by) {
                if (self::of($organisation) !== $value) {
                    self::apply($organisation, (string) $value, $by);
                }
            },
            'required_on_start' => true,
        ], 10);
    }
}
