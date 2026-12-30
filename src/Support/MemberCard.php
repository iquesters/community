<?php

namespace Iquesters\Community\Support;

use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Iquesters\Community\Models\CommunityField;
use Iquesters\Community\Models\MemberRecord;

/**
 * What the lists of members show ready to read, for their record components: Member records
 * ("member.summary", "member.details": for admins) and the Directory ("directory.summary",
 * "directory.details": for members, the picture, the name, the school years and the public fields only).
 */
final class MemberCard
{
    /** How many public fields a row of the directory shows; opened, all of them. */
    private const IN_ROW = 3;

    /** A row of Member records. */
    public static function row(MemberRecord $record): array
    {
        return [
            'login_label' => $record->user_id ? 'On the app' : 'Not on the app',
            // Its badge: a variant of user-interface's badge component.
            'login_tone' => $record->user_id ? 'active' : 'inactive',
            'picture' => self::picture($record),
            'source_label' => $record->source ? Str::ucfirst(str_replace('_', ' ', $record->source)) : null,
        ];
    }

    /** Opened in Member records: the directory's fields that are filled in; its organisation's own questions show as Answers. */
    public static function details(MemberRecord $record): array
    {
        $asked = CommunityCategories::of($record->organisation) ? CommunityField::query()->where('organisation_id', $record->organisation_id)->pluck('key')->all() : [];
        $fields = array_filter(DirectoryFields::all(), fn (array $field) => $field['meta'] && ! in_array($field['id'], $asked, true));

        return ['fields_list' => self::fields($fields, $record->metaValues())];
    }

    /**
     * For the directory page, in its row and opened. The API (shoz.in, the app) has MemberDirectory::row() only.
     *
     * @param  array  $fields  MemberDirectory::publicFields(), read once for all rows
     * @param  array  $row  MemberDirectory::row()
     */
    public static function directory(MemberRecord $member, array $fields, array $row): array
    {
        $list = self::fields($fields, $row);

        return [
            'picture' => self::picture($member),
            // Opened: never a page with only a name, where the community asks about the school.
            'school_label' => ($row['school'] ?? null) ?: (CommunityCategories::hasSchoolRecords($member->organisation) ? 'No school details yet' : null),
            'fields_list' => $list,
            'about_label' => collect($list)->take(self::IN_ROW)->map(fn (array $field) => "{$field['label']}: {$field['value']}")->implode(' · ') ?: null,
        ];
    }

    /** The picture of the member's account, if they are on the app and have one. */
    private static function picture(MemberRecord $record): ?string
    {
        $user = $record->user_id ? $record->user : null;

        return $user && method_exists($user, 'pictureUrl') ? $user->pictureUrl() : null;
    }

    /** @return list<array{label: string, value: string}> the fields that have a value, a choice as people read it (male: Male) */
    private static function fields(array $fields, array|Collection $values): array
    {
        $list = [];
        foreach ($fields as $field) {
            $value = $values[$field['id']] ?? null;
            $labels = null;
            $read = collect((array) $value)->filter(fn ($v) => is_scalar($v) && (string) $v !== '')->map(function ($v) use ($field, &$labels) {
                $labels ??= DirectoryFields::choiceLabels($field);

                return is_bool($v) ? ($v ? 'Yes' : 'No') : ($labels[(string) $v] ?? (string) $v);
            })->implode(', ');
            if ($read !== '') {
                $list[] = ['label' => $field['label'], 'value' => $read];
            }
        }

        return $list;
    }
}
