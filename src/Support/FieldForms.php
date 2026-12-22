<?php

namespace Iquesters\Community\Support;

use Iquesters\Foundation\Support\Author;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Iquesters\Community\Models\CommunityField;
use Iquesters\Foundation\Support\Uid;
use Iquesters\Foundation\System\Traits\Loggable;

/**
 * Membership form (org-admins): the forms and the table for an organisation's
 * own questions.
 * - community-category: its kind of community (PUT /community/membership-form/{uid}/category);
 * - community-field-add: a new question (POST /community/membership-form/{uid}/fields);
 * - community-field: change, hide or remove one (PUT / DELETE /community/fields/{uid});
 * - table community-fields: the questions (rows from /community/membership-form/{uid}/fields).
 */
class FieldForms
{
    use Loggable;

    public const CATEGORY = 'community-category';

    public const ADD = 'community-field-add';

    public const EDIT = 'community-field';

    public const TABLE = 'community-fields';

    public static function syncAll(): void
    {
        self::upsert(self::CATEGORY, 'Kind of community', self::category());
        self::upsert(self::ADD, 'Add a membership question', self::field(false));
        self::upsert(self::EDIT, 'Membership question', self::field(true));
        self::ensureTable();
    }

    public static function category(): array
    {
        return [
            'endpoint' => '/community/membership-form/{uid}/category',
            'method' => 'PUT',
            'submitButtonLabel' => 'Use this kind',
            'defaultFieldSize' => 12,
            'modes' => ['edit' => ['allowDelete' => false, 'allowCancel' => false]],
            'fields' => [
                [
                    'id' => 'category',
                    'label' => 'What kind of community is it?',
                    'type' => 'select',
                    'required' => true,
                    'options' => [['value' => '', 'label' => 'Choose…'], ...array_map(fn ($o) => ['value' => $o['value'], 'label' => $o['label']], CommunityCategories::options())],
                    'helperText' => 'Its usual questions are added to the form; you can change, hide or remove them, and add your own. Changing it later keeps the answers people gave.',
                ],
            ],
        ];
    }

    /** A question: the add form, or (edit) the same with its status and order. */
    public static function field(bool $edit): array
    {
        $types = array_map(fn ($value, $label) => ['value' => $value, 'label' => $label], array_keys(CommunityField::TYPES), CommunityField::TYPES);
        $fields = [
            ['id' => 'label', 'label' => 'Question', 'type' => 'text', 'required' => true, 'maxLength' => 120, 'placeholder' => 'e.g. T-shirt size'],
            ['id' => 'type', 'label' => 'Answer', 'type' => 'select', 'required' => true, 'options' => $types],
            [
                'id' => 'options', 'label' => 'Choices (one per line)', 'type' => 'textarea', 'maxLength' => 2000,
                'showWhen' => ['field' => 'type', 'equals' => CommunityField::WITH_OPTIONS],
                'requiredWhen' => ['field' => 'type', 'equals' => CommunityField::WITH_OPTIONS],
                'helperText' => 'At least two. Commas are not allowed inside a choice.',
            ],
            ['id' => 'help_text', 'label' => 'A line under it (optional)', 'type' => 'text', 'maxLength' => 255, 'placeholder' => 'e.g. As on your membership card'],
            ['id' => 'required', 'label' => 'People must answer it', 'type' => 'checkbox'],
        ];
        if ($edit) {
            $fields[] = ['id' => 'status', 'label' => 'On the form', 'type' => 'radio', 'required' => true, 'options' => [
                ['value' => CommunityField::STATUS_ACTIVE, 'label' => 'Asked'],
                ['value' => CommunityField::STATUS_HIDDEN, 'label' => 'Hidden (answers kept)'],
            ]];
            $fields[] = ['id' => 'sort', 'label' => 'Order (lower comes first)', 'type' => 'number', 'min' => 0, 'max' => 9999];
        }

        return [
            'endpoint' => $edit ? '/community/fields/{uid}' : '/community/membership-form/{uid}/fields',
            'method' => $edit ? 'PUT' : 'POST',
            'submitButtonLabel' => $edit ? 'Save' : 'Add the question',
            'defaultFieldSize' => 12,
            // Remove: only a question nobody answered (else hide it).
            'modes' => $edit ? ['edit' => ['allowDelete' => true]] : ['edit' => ['allowDelete' => false]],
            'fields' => $fields,
        ];
    }

    public static function table(): array
    {
        return [
            'entity' => 'community_fields',
            'history' => true,
            'data_url' => '/community/membership-form/fields',
            'dt-options' => [
                'columns' => [
                    ['data' => 'label', 'title' => 'Question', 'visible' => true, 'link' => true, 'form-schema-uid' => self::EDIT, 'orderable' => false],
                    ['data' => 'type_label', 'title' => 'Answer', 'visible' => true, 'orderable' => false],
                    ['data' => 'required_label', 'title' => 'Must answer', 'visible' => true, 'orderable' => false],
                    ['data' => 'status_label', 'title' => 'On the form', 'visible' => true, 'orderable' => false],
                    ['data' => 'source_label', 'title' => 'From', 'visible' => true, 'orderable' => false],
                    ['data' => 'answers_label', 'title' => 'Answers', 'visible' => true, 'orderable' => false],
                ],
                'options' => ['pageLength' => 50, 'order' => [], 'responsive' => true],
            ],
            'default_view_mode' => 'table',
        ];
    }

    /** A question as the table and its form show it. */
    public static function row(CommunityField $field, int $answers): array
    {
        // Never a blank question or an answer type the form doesn't list: saving the form would
        // then change it (QA-018). An unknown type is shown as a short answer, and logged.
        $type = array_key_exists((string) $field->type, CommunityField::TYPES) ? $field->type : 'text';
        if ($type !== $field->type) {
            static::logWarning('community.field_unknown_type', ['field' => $field->uid, 'type' => $field->type]);
        }

        return [
            'uid' => $field->uid,
            'label' => trim((string) $field->label) !== '' ? $field->label : Str::headline((string) $field->key),
            'key' => $field->key,
            'type' => $type,
            'type_label' => $field->typeLabel(),
            // The choices as people see them, one per line.
            'options' => implode("\n", $field->choiceLabels()),
            'help_text' => $field->help_text,
            'required' => $field->required,
            'required_label' => $field->required ? 'Yes' : 'No',
            'status' => $field->status,
            'status_label' => $field->status === CommunityField::STATUS_ACTIVE ? 'Asked' : 'Hidden',
            'source_label' => $field->source === CommunityField::SOURCE_CATEGORY ? 'Kind of community' : 'Added by you',
            'answers_label' => (string) $answers,
            'sort' => $field->sort,
        ];
    }

    /** @return \Iquesters\UserInterface\Models\TableSchema|null */
    public static function ensureTable()
    {
        $model = 'Iquesters\UserInterface\Models\TableSchema';
        if (! class_exists($model) || ! Schema::hasTable('table_schemas')) {
            return null;
        }
        $table = self::table();
        $schema = json_encode($table, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $row = DB::table('table_schemas')->where('slug', self::TABLE)->first();
        if (! $row) {
            DB::table('table_schemas')->insert([
                ...Author::system(),
                'uid' => Uid::make(), 'slug' => self::TABLE, 'name' => 'Membership questions',
                'description' => "An organisation's own membership questions", 'schema' => $schema,
                'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
            ]);
        } elseif (json_decode((string) $row->schema, true) != $table) {
            DB::table('table_schemas')->where('id', $row->id)->update(['schema' => $schema, 'updated_at' => now()]);
        }

        return $model::query()->where('slug', self::TABLE)->first();
    }

    private static function upsert(string $slug, string $name, array $schema): void
    {
        if (! Schema::hasTable('form_schemas')) {
            return;
        }
        $existing = DB::table('form_schemas')->where('slug', $slug)->first(['uid', 'created_at']);
        DB::table('form_schemas')->updateOrInsert(['slug' => $slug], [
            ...Author::system(),
            'uid' => $existing->uid ?? Uid::make(),
            'name' => $name,
            'description' => "Community module form ({$slug}); community:seed rebuilds it",
            'schema' => json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'status' => 'active',
            'created_at' => $existing->created_at ?? now(),
            'updated_at' => now(),
        ]);
    }
}
