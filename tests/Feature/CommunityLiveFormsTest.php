<?php

namespace Iquesters\Community\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Iquesters\Community\Database\Seeders\CommunitySeeder;
use Iquesters\Community\Models\CommunityField;
use Iquesters\Community\Support\ApplicationForm;
use Iquesters\Community\Support\CommunityCategories;
use Iquesters\Community\Support\CommunityForms;
use Iquesters\Community\Support\DirectoryFields;
use Iquesters\Community\Support\AnswerLists;
use Iquesters\Community\Support\GenderList;
use Iquesters\Community\Support\SchoolForms;
use Iquesters\Community\Support\SchoolLevels;
use Iquesters\Community\Tests\TestCase;
use Iquesters\Foundation\Models\MasterData;
use Iquesters\Foundation\Support\MasterList;
use Iquesters\Foundation\Support\PersonGender;
use Iquesters\Organisation\Models\Organisation;
use Iquesters\Organisation\Support\OrganisationRoles;
use Laravel\Sanctum\Sanctum;

/** The forms of one organisation: built when they are opened, never saved as copies, their lists from master data. */
class CommunityLiveFormsTest extends TestCase
{
    private const MIGRATION = __DIR__.'/../../database/migrations/2026_12_22_000010_remove_organisation_form_copies.php';

    private const USUAL = [['value' => 'male', 'label' => 'Male'], ['value' => 'female', 'label' => 'Female'], ['value' => 'other', 'label' => 'Other']];

    /** As the page's script asks for it. */
    private function asked(string $slug): array
    {
        return $this->getJson('/api/noauth/form/'.$slug)->assertOk()->json('response_schema.data') ?? [];
    }

    private function copies(Organisation $organisation): int
    {
        return DB::table('form_schemas')->where('slug', 'like', '%'.strtolower($organisation->uid))->count();
    }

    /** A platform admin renames "Other" and adds a choice. */
    private function changeGenders(): void
    {
        MasterList::seed(PersonGender::LIST);
        $list = MasterData::query()->where('key', PersonGender::LIST)->where('parent_id', 0)->sole();
        MasterData::query()->where('parent_id', $list->id)->where('key', 'other')->sole()->update(['value' => 'Another']);
        MasterData::query()->create(['key' => 'non_binary', 'value' => 'Non-binary', 'parent_id' => $list->id, 'sort' => 900, 'status' => 'active']);
    }

    private function genders(Organisation $organisation): array
    {
        $field = collect($this->asked(ApplicationForm::slugFor($organisation))['fields'])->firstWhere('id', 'gender');

        return array_values(array_filter(array_column($field['options'], 'label', 'value'), fn ($label) => $label !== 'Choose…'));
    }

    public function test_an_organisations_forms_are_served_by_their_slugs_and_not_saved(): void
    {
        $this->seed(CommunitySeeder::class);
        $organisation = $this->makeOrganisation('TTV Alumni');

        foreach ([
            ApplicationForm::slugFor($organisation) => '/community/membership',
            ApplicationForm::detailsSlugFor($organisation) => '/community/membership/details/{uid}',
            SchoolForms::recordsSlug($organisation) => '/community/members/{uid}/school-records',
        ] as $slug => $endpoint) {
            $form = $this->asked($slug);
            $this->assertSame([$endpoint, $slug], [$form['endpoint'] ?? null, $form['schemaSlug'] ?? null], $slug);
        }
        // It offers no donation: no such form.
        $this->assertNull($this->openedForm(CommunityForms::payDonationSlug($organisation)));

        // New levels show the next time, with nothing rebuilt.
        $organisation->setMetaValue(SchoolLevels::META, json_encode([['key' => 'cbse10', 'label' => 'CBSE 10', 'class' => 10]]));
        $levels = array_column($this->asked(SchoolForms::recordsSlug($organisation))['fields'][0]['fields'][0]['options'], 'value');
        $this->assertSame(['', 'cbse10', SchoolLevels::LEFT], $levels);
        $this->assertSame(0, $this->copies($organisation));
    }

    public function test_the_gender_question_follows_master_data_everywhere(): void
    {
        $this->seed(CommunitySeeder::class);
        [$school, $club] = [$this->makeOrganisation('School'), $this->makeOrganisation('Runners')];
        CommunityCategories::apply($club, 'sports');
        $this->assertSame(['Male', 'Female', 'Other'], $this->genders($school));

        $this->changeGenders();
        foreach ([$school, $club] as $organisation) {
            $this->assertSame(['Male', 'Female', 'Another', 'Non-binary'], $this->genders($organisation));
            // What the server accepts is the same list.
            $this->assertSame(['male', 'female', 'other', 'non_binary'], DirectoryFields::find('gender', $organisation)['options']);
            $this->assertContains('non_binary', ApplicationForm::genders($organisation));
        }
        $this->assertSame(['non_binary', 'other', null, null], [GenderList::key('Non-Binary'), GenderList::key('Other'), GenderList::key(''), GenderList::key('x')]);
    }

    public function test_the_apps_form_has_its_lists_filled_in(): void
    {
        $this->changeGenders();
        $organisation = $this->makeOrganisation('School');
        \Iquesters\Foundation\Support\ConfProvider::from(\Iquesters\Community\Enums\Module::COMMUNITY)->update(['organisation_mode' => 'multiple']);
        \Iquesters\Foundation\Support\ConfProvider::forget();
        Sanctum::actingAs($this->makeUser('user'));

        $fields = collect($this->getJson('/api/community/v1/me/membership/'.$organisation->uid)->assertOk()->json('response_schema.data.form.fields'));
        $this->assertGreaterThan(200, count($fields->firstWhere('id', 'phone_code')['options']));
        $this->assertContains('Non-binary', array_column($fields->firstWhere('id', 'gender')['options'], 'label'));
    }

    public function test_the_ready_made_lists_are_master_data_unless_the_organisation_changed_them(): void
    {
        foreach (['sports', 'residents', 'ngo', 'hobby', 'students', 'parents'] as $kind) {
            $organisation = $this->makeOrganisation($kind);
            CommunityCategories::apply($organisation, $kind);
            $listed[$kind] = $organisation;
        }
        $question = fn (string $kind, string $key) => CommunityField::query()->where('organisation_id', $listed[$kind]->id)->where('key', $key)->sole();
        $first = fn () => $question('sports', 'tshirt_size')->choiceLabels();
        $this->assertSame(['XS', 'S', 'M', 'L', 'XL', 'XXL'], array_values($first())); // also before the seeder

        AnswerLists::seed();
        AnswerLists::seed(); // again: nothing twice
        $lists = ['sports' => ['blood_group' => 'blood_group', 'tshirt_size' => 'tshirt_size'], 'residents' => ['residence' => 'residence'], 'ngo' => ['availability' => 'availability'],
            'hobby' => ['experience' => 'experience'], 'students' => ['year_of_study' => 'year_of_study'], 'parents' => ['relation' => 'parent_relation']];
        foreach ($lists as $kind => $keys) {
            foreach ($keys as $key => $list) {
                $parent = MasterData::query()->where('key', $list)->where('parent_id', 0)->sole();
                $this->assertSame(AnswerLists::first($key), MasterData::query()->where('parent_id', $parent->id)->orderBy('sort')->pluck('value')->all());
                MasterData::query()->create(['key' => 'new', 'value' => 'New choice', 'parent_id' => $parent->id, 'sort' => 999, 'status' => 'active']);
                $this->assertSame('New choice', $question($kind, $key)->choiceLabels()['new'], $key);
            }
        }

        // Renamed and hidden by an admin; an answer saved before is still a choice.
        $sizes = MasterData::query()->where('key', 'tshirt_size')->where('parent_id', 0)->value('id');
        MasterData::query()->where('parent_id', $sizes)->where('key', 'M')->sole()->update(['value' => 'Medium']);
        MasterData::query()->where('parent_id', $sizes)->where('key', 'XS')->sole()->update(['status' => 'inactive']);
        $this->assertSame('Medium', $first()['M']);
        $this->assertArrayNotHasKey('XS', $first());
        $rule = collect(DirectoryFields::find('tshirt_size', $listed['sports'])['options']);
        $this->assertTrue($rule->contains('M') && ! $rule->contains('XS'));

        // The organisation's own choices, and a question it made itself, don't follow.
        $size = $question('sports', 'tshirt_size');
        $size->update(['options' => ['S', 'L']]);
        $this->assertSame(['S' => 'S', 'L' => 'L'], $size->fresh()->choiceLabels());
        $own = $question('sports', 'blood_group');
        $own->update(['source' => CommunityField::SOURCE_CUSTOM]);
        $this->assertArrayNotHasKey('new', $own->fresh()->choiceLabels());
    }

    public function test_choices_an_organisation_changed_stay_its_own(): void
    {
        $club = $this->makeOrganisation('Runners');
        CommunityCategories::apply($club, 'sports');
        $admin = $this->makeUser('admin');
        OrganisationRoles::join($admin, $club, 'org-admin');
        $this->actingAs($admin);
        $this->changeGenders();
        $field = CommunityField::query()->where('organisation_id', $club->id)->where('key', 'gender')->sole();
        $save = fn (string $options) => $this->putJson('/community/fields/'.$field->uid, ['label' => 'Gender', 'type' => 'select', 'options' => $options, 'status' => 'active'])->assertOk();

        // Saved with the choices as they were: still master data's.
        $save("Male\nFemale\nAnother\nNon-binary");
        $this->assertTrue(GenderList::isUsual($field->fresh()->options));

        $save("Male\nFemale");
        $this->assertSame(['Male', 'Female'], $this->genders($club));
    }

    public function test_the_seeder_moves_the_directory_forms_usual_choices_to_master_data(): void
    {
        $this->seed(CommunitySeeder::class);
        $row = DB::table('form_schemas')->where('slug', DirectoryFields::formSlug());
        $gender = fn () => collect(json_decode((string) $row->value('schema'), true)['fields'])->firstWhere('id', 'gender');
        $put = function (array $options) use ($row) {
            $schema = json_decode((string) $row->value('schema'), true);
            $schema['fields'] = array_map(fn ($f) => $f['id'] === 'gender' ? array_diff_key($f, ['optionsFrom' => 1]) + ['options' => $options] : $f, $schema['fields']);
            $row->update(['schema' => json_encode($schema)]);
        };

        $put(self::USUAL); // as saved before
        $this->seed(CommunitySeeder::class);
        $this->assertSame(PersonGender::LIST, $gender()['optionsFrom']['master_data']);
        $this->assertArrayNotHasKey('options', $gender());

        $put([['value' => 'f', 'label' => 'Woman'], ['value' => 'm', 'label' => 'Man']]); // an admin's own
        $this->seed(CommunitySeeder::class);
        $this->assertSame(['f', 'm'], array_column($gender()['options'], 'value'));
    }

    public function test_the_saved_copies_go_and_can_be_brought_back(): void
    {
        $this->seed(CommunitySeeder::class);
        $organisation = $this->makeOrganisation('TTV Alumni');
        $shared = DB::table('form_schemas')->orderBy('slug')->pluck('slug')->all();
        $migration = require self::MIGRATION;

        $migration->down();
        $this->assertSame(3, $this->copies($organisation));
        $slug = ApplicationForm::slugFor($organisation);
        $this->assertEquals($this->openedForm($slug), json_decode((string) DB::table('form_schemas')->where('slug', $slug)->value('schema'), true));

        $migration->up();
        $this->assertSame($shared, DB::table('form_schemas')->orderBy('slug')->pluck('slug')->all());
    }
}
