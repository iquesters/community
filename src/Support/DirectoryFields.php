<?php

namespace Iquesters\Community\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Iquesters\Community\Config\CommunityConf;
use Iquesters\Community\Enums\Module;
use Iquesters\Community\Models\CommunityField;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Organisation\Models\Organisation;
use Iquesters\UserInterface\Support\FormSchemaOptions;

/**
 * The directory's fields, read from the directory form schema (conf
 * `directory_form`). One definition drives the record form, the bulk upload
 * columns, validation and matching.
 *
 * An organisation that chose its kind of community (CommunityCategories) asks
 * its own questions instead: name, email and mobile, then its community_fields
 * (all(organisation)). Without one, the app's directory form, as before.
 */
class DirectoryFields
{
    /** member_records columns a directory field may write. */
    public const CORE = ['name', 'email', 'phone'];

    /** Columns the form may show that aren't directory fields (the upload sets them itself). */
    public const NOT_DIRECTORY = ['organisation_id', 'user_id'];

    /** Field types that carry no value. */
    private const SKIPPED_TYPES = ['hidden', 'spacer', 'section', 'heading', 'divider', 'html', 'file', 'image'];

    public static function conf(): CommunityConf
    {
        /** @var CommunityConf */
        return ConfProvider::from(Module::COMMUNITY);
    }

    public static function formSlug(): string
    {
        return (string) self::conf()->directory_form ?: 'community-member-record';
    }

    /**
     * @return array<int, array{id: string, label: string, type: string, required: bool, meta: bool, options: array, field: array}>
     */
    public static function all(?Organisation $organisation = null): array
    {
        if ($organisation && CommunityCategories::of($organisation)) {
            return self::ownFields($organisation);
        }

        $fields = self::formFields() ?? DirectoryPresets::fields((string) self::conf()->directory_preset);

        $result = [];
        foreach ($fields as $field) {
            $id = is_array($field) ? (string) ($field['id'] ?? '') : '';
            $type = strtolower((string) ($field['type'] ?? 'text'));

            if ($id === '' || in_array($id, self::NOT_DIRECTORY, true) || in_array($type, self::SKIPPED_TYPES, true)) {
                continue;
            }

            $field = GenderList::field($field);
            $isCore = in_array($id, self::CORE, true);
            // A non-core field is always a meta, whatever the form says: only core columns exist.
            $result[] = [
                'id' => $id,
                'label' => (string) ($field['label'] ?? Str::headline($id)),
                'type' => $type,
                'required' => (bool) ($field['required'] ?? false),
                'meta' => ! $isCore,
                'options' => self::options($field),
                'field' => $field,
            ];
        }

        // The name column is required even if an admin removed it from the form.
        if (! collect($result)->contains('id', 'name')) {
            array_unshift($result, [
                'id' => 'name', 'label' => 'Full name', 'type' => 'text', 'required' => true,
                'meta' => false, 'options' => [], 'field' => DirectoryPresets::coreFields()[0],
            ]);
        }

        return $result;
    }

    public static function find(string $id, ?Organisation $organisation = null): ?array
    {
        return collect(self::all($organisation))->firstWhere('id', $id);
    }

    /**
     * An organisation's own questions: the core fields (as the directory form has them),
     * then its active community_fields in order.
     */
    private static function ownFields(Organisation $organisation): array
    {
        $core = collect(self::all())->whereIn('id', self::CORE)->keyBy('id');
        $result = [];
        foreach (self::CORE as $id) {
            $result[] = $core->get($id) ?? [
                'id' => $id, 'label' => ['name' => 'Full name', 'email' => 'Email', 'phone' => 'Mobile'][$id], 'type' => ['name' => 'text', 'email' => 'email', 'phone' => 'tel'][$id],
                'required' => $id === 'name', 'meta' => false, 'options' => [],
                'field' => collect(DirectoryPresets::coreFields())->firstWhere('id', $id),
            ];
        }

        $fields = CommunityField::query()->where('organisation_id', $organisation->id)->active()->orderBy('sort')->orderBy('id')->get();
        foreach ($fields as $field) {
            $result[] = [
                'id' => $field->key,
                'label' => $field->label,
                'type' => $field->type,
                'required' => $field->required,
                'meta' => true,
                'options' => $field->hasOptions() ? $field->choices() : [],
                'field' => self::definition($field),
            ];
        }

        return $result;
    }

    /** A question as the form engine draws it. */
    public static function definition(CommunityField $field): array
    {
        $choices = array_map(fn ($value, $label) => ['value' => (string) $value, 'label' => $label], array_keys($field->choiceLabels()), $field->choiceLabels());
        $definition = match ($field->type) {
            'textarea' => ['type' => 'textarea', 'maxLength' => 2000],
            'number' => ['type' => 'number'],
            'date' => ['type' => 'date'],
            'email', 'tel', 'url' => ['type' => $field->type, 'maxLength' => 255],
            'select' => ['type' => 'select', 'options' => [['value' => '', 'label' => 'Choose…'], ...$choices]],
            'radio' => ['type' => 'radio', 'options' => $choices],
            // Several ticks: a checkbox with options (its value is the list ticked).
            'checkboxes' => ['type' => 'checkbox', 'options' => $choices],
            'yesno' => ['type' => 'checkbox'],
            default => ['type' => 'text', 'maxLength' => 255],
        };

        return ['id' => $field->key, 'label' => $field->label] + $definition + array_filter([
            'required' => $field->required ?: null,
            'helperText' => $field->help_text,
        ]);
    }

    /**
     * A submitted answer as it is saved (a string, or null): several ticks joined
     * ("Weekdays, Weekends"), a ticked yes/no as "Yes"; other values as before.
     */
    public static function value(array $field, mixed $value): ?string
    {
        if (($field['type'] ?? null) === 'checkboxes') {
            $ticked = array_values(array_filter(array_map(fn ($v) => is_scalar($v) ? trim((string) $v) : '', (array) $value), fn ($v) => $v !== ''));

            return $ticked === [] ? null : implode(', ', $ticked);
        }
        if (($field['type'] ?? null) === 'yesno') {
            return filter_var($value, FILTER_VALIDATE_BOOLEAN) || $value === 'Yes' ? 'Yes' : null;
        }

        return is_scalar($value) ? MemberValue::forField($field['id'], (string) $value) : null;
    }

    /** Validation rules for one directory field (bulk upload rows and applications). */
    public static function rulesFor(array $field): array
    {
        $definition = $field['field'];
        $rules = [$field['required'] ? 'required' : 'nullable'];

        switch ($field['type']) {
            case 'email':
                $rules[] = 'email';
                break;
            case 'number':
                $rules[] = 'numeric';
                break;
            case 'date':
                $rules[] = 'date';
                break;
            case 'url':
                $rules[] = 'url';
                break;
            case 'select':
            case 'radio':
                if ($field['options'] !== []) {
                    $rules[] = Rule::in($field['options']);
                }
                break;
            case 'checkboxes':
                // Saved joined ("Weekdays, Weekends"): each one ticked must be one of the choices.
                $choices = $field['options'];
                $rules[] = function (string $attribute, mixed $value, \Closure $fail) use ($choices) {
                    foreach (array_map('trim', explode(',', (string) $value)) as $one) {
                        if ($one !== '' && ! in_array($one, $choices, true)) {
                            $fail("Choose from the list for :attribute.");

                            return;
                        }
                    }
                };
                break;
        }

        if ($field['type'] === 'number') {
            if (isset($definition['min'])) {
                $rules[] = 'min:'.$definition['min'];
            }
            if (isset($definition['max'])) {
                $rules[] = 'max:'.$definition['max'];
            }
        } elseif (isset($definition['maxLength'])) {
            $rules[] = 'max:'.(int) $definition['maxLength'];
        }

        return $rules;
    }

    /** Entity meta_fields for member_records, so the entity API saves the directory's meta fields. */
    public static function entityMetaFields(): array
    {
        return collect(self::all())
            ->where('meta', true)
            ->map(fn (array $f) => array_filter([
                'meta_key' => $f['id'],
                'label' => $f['label'],
                'type' => match ($f['type']) {
                    'number' => 'integer',
                    'email' => 'email',
                    'date' => 'date',
                    default => 'string',
                },
                'required' => $f['required'],
                'maxlength' => $f['field']['maxLength'] ?? null,
            ], fn ($v) => $v !== null))
            ->values()
            ->all();
    }

    /** Write entityMetaFields() onto the member_records entity (seeder, after the form changes). */
    public static function syncEntity(): void
    {
        if (! Schema::hasTable('entities')) {
            return;
        }

        DB::table('entities')->where('entity_name', 'member_records')->update([
            'meta_fields' => json_encode(self::entityMetaFields(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'updated_at' => now(),
        ]);
    }

    private static function formFields(): ?array
    {
        if (! Schema::hasTable('form_schemas')) {
            return null;
        }

        $raw = DB::table('form_schemas')->where('slug', self::formSlug())->where('status', 'active')->value('schema');
        $schema = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($schema['fields'] ?? null) && $schema['fields'] !== [] ? $schema['fields'] : null;
    }

    /** Allowed values of a select / radio field: its own options, or the master data list it names. */
    private static function options(array $field): array
    {
        return array_map('strval', array_keys(self::choices($field)));
    }

    /** @param array $field one of all(): its choices as people read them, value => label */
    public static function choiceLabels(array $field): array
    {
        return self::choices((array) $field['field']);
    }

    private static function choices(array $field): array
    {
        $source = (array) ($field['optionsFrom'] ?? []);
        if (empty($field['options']) && ! empty($source['master_data'])) {
            return array_column(FormSchemaOptions::resolve(['empty' => null] + $source), 'label', 'value');
        }
        $choices = [];
        foreach ((array) ($field['options'] ?? []) as $key => $option) {
            if (is_array($option)) {
                $value = (string) ($option['value'] ?? $option['id'] ?? $key);
                $choices[$value] = (string) ($option['label'] ?? $value);
            } else {
                $choices[is_string($key) ? $key : (string) $option] = (string) $option;
            }
        }

        return $choices;
    }
}
