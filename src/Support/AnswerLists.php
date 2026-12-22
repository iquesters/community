<?php

namespace Iquesters\Community\Support;

use Iquesters\Community\Models\CommunityField;
use Iquesters\Foundation\Support\MasterList;

/**
 * The lists of the ready-made questions (CommunityCategories) that only say something about a
 * person: blood group, T-shirt size… They are master data: an admin renames, reorders, adds or
 * hides a choice, and every form that asks it follows. What is saved is the choice's key, which
 * is the word it started with, so answers given before stay valid. The gender question: GenderList.
 *
 * Choices an organisation changed in its Membership form stay its own.
 */
final class AnswerLists
{
    /** The question's key => its master data list, the list's name, and the first choices. */
    private const LISTS = [
        'blood_group' => ['blood_group', 'Blood group', ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-', "Don't know"]],
        'tshirt_size' => ['tshirt_size', 'T-shirt size', ['XS', 'S', 'M', 'L', 'XL', 'XXL']],
        'year_of_study' => ['year_of_study', 'Year of study', ['1st', '2nd', '3rd', '4th', '5th', 'Other']],
        'residence' => ['residence', 'Owner or tenant', ['Owner', 'Tenant', 'Family of the owner']],
        'availability' => ['availability', 'When someone is free', ['Weekdays', 'Weekends', 'Both', 'Now and then']],
        'experience' => ['experience', 'Experience', ['Beginner', 'Some experience', 'Experienced']],
        // "relation" is a guest's relation (iquesters/event).
        'relation' => ['parent_relation', 'Parent or guardian', ['Mother', 'Father', 'Guardian']],
    ];

    /** The service provider: tell foundation the lists. */
    public static function define(): void
    {
        foreach (self::LISTS as [$list, $name, $choices]) {
            MasterList::define($list, $name, array_combine($choices, $choices));
        }
    }

    /** The seeder: write what is missing; what an admin changed or hid stays. */
    public static function seed(): void
    {
        MasterList::seed(...array_column(self::LISTS, 0));
    }

    /** @return list<string> the first choices of a ready-made question */
    public static function first(string $key): array
    {
        return self::LISTS[$key][2];
    }

    /** @return array<string, string>|null key => label offered now; null when the question has choices of its own */
    public static function choicesOf(CommunityField $field): ?array
    {
        $list = self::LISTS[$field->key] ?? null;
        if (! $list || $field->source !== CommunityField::SOURCE_CATEGORY || $field->options !== $list[2]) {
            return null;
        }

        return MasterList::choices($list[0]);
    }
}
