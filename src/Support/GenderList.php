<?php

namespace Iquesters\Community\Support;

use Iquesters\Foundation\Support\MasterList;
use Iquesters\Foundation\Support\PersonGender;

/**
 * The gender question of the directory and of an organisation's own questions. With the usual
 * choices (the ones it started with) it takes them from master data (foundation's list
 * "gender", without "Prefer not to say", as event registration does); choices an
 * administrator changed on the form stay as they made them.
 */
final class GenderList
{
    public const FIELD = 'gender';

    /** What the question starts with. */
    private const USUAL = ['male' => 'Male', 'female' => 'Female', 'other' => 'Other'];

    private const EXCEPT = [PersonGender::NOT_SAID];

    /** Are these saved options ({value, label} each) the usual ones? */
    public static function isUsual(mixed $options): bool
    {
        $choices = [];
        foreach (is_array($options) ? $options : [] as $option) {
            if (! is_array($option) || ! is_scalar($option['value'] ?? null)) {
                return false;
            }
            $choices[(string) $option['value']] = $option['label'] ?? null;
        }

        return $choices == self::USUAL;
    }

    /** @return array<string, string> value => label, offered now */
    public static function choices(): array
    {
        return MasterList::choices(PersonGender::LIST, self::EXCEPT);
    }

    /** For a form's field: where its options come from. */
    public static function from(): array
    {
        return MasterList::from(PersonGender::LIST, self::EXCEPT);
    }

    /** A form's field; the gender one with the usual choices takes them from master data. */
    public static function field(array $field): array
    {
        if (($field['id'] ?? null) !== self::FIELD || ! self::isUsual($field['options'] ?? null)) {
            return $field;
        }
        unset($field['options']);

        return array_merge($field, self::from());
    }

    /** "Male" / "male" → male; null when it is none of the choices. */
    public static function key(?string $answer): ?string
    {
        $answer = mb_strtolower(trim((string) $answer));
        // The usual ones too: an order made before one was hidden still has it.
        foreach (self::choices() + self::USUAL as $key => $label) {
            if ($answer !== '' && ($answer === mb_strtolower((string) $key) || $answer === mb_strtolower($label))) {
                return (string) $key;
            }
        }

        return null;
    }
}
