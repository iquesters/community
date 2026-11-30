<?php

namespace Iquesters\Community\Support;

use Illuminate\Validation\Rule;
use Iquesters\Foundation\Rules\MobileNumber;
use Iquesters\Foundation\Support\Phone;

/**
 * The mobile number on the membership forms (application, a member's details):
 * a country code beside it (every country, India first) and the number checked
 * for that country, as on event registration. Kept as "+919800000001".
 * Bulk uploads are not affected (their cells carry the whole number).
 */
class MemberPhone
{
    public const CODE_FIELD = 'phone_code';

    public const DEFAULT_CODE = '+91';

    /** Required on the membership forms (application, a member's details), not on bulk uploads. */
    public const REQUIRED_FIELDS = ['email', 'phone'];

    /** A field's rules with "required" in place of "nullable" when it must be given on the forms. */
    public static function requireOnForms(string $id, array $rules): array
    {
        return in_array($id, self::REQUIRED_FIELDS, true)
            ? array_map(fn ($r) => $r === 'nullable' ? 'required' : $r, $rules)
            : $rules;
    }

    /** The country code field, placed before the phone field of a form. */
    public static function codeField(): array
    {
        return ['id' => self::CODE_FIELD, 'label' => 'Country code', 'type' => 'select', 'default' => self::DEFAULT_CODE, 'options' => Phone::options()];
    }

    /** The form's fields with the country code before "phone" (and the phone field said plainly). */
    public static function addCodeField(array $fields): array
    {
        $out = [];
        foreach ($fields as $field) {
            if (($field['id'] ?? null) === 'phone') {
                $out[] = self::codeField();
                $field['type'] = 'tel';
                $field['label'] = ($field['label'] ?? 'Phone') === 'Phone' ? 'Mobile' : $field['label'];
                $field['placeholder'] ??= 'e.g. 98000 00000';
                $field['maxLength'] = 20;
            }
            $out[] = $field;
        }

        return $out;
    }

    /** Rules for phone_code and phone, added to the phone's own (required or not). */
    public static function rules(array $phoneRules): array
    {
        return [
            self::CODE_FIELD => ['nullable', Rule::in(Phone::codes())],
            'phone' => [...array_filter($phoneRules, fn ($r) => ! (is_string($r) && str_starts_with($r, 'max:'))), 'max:25', new MobileNumber(self::CODE_FIELD, self::DEFAULT_CODE)],
        ];
    }

    /** The number as kept: "+919800000001" (null when empty). */
    public static function combine(?string $code, ?string $number): ?string
    {
        $number = trim((string) $number);
        if ($number === '') {
            return null;
        }
        $formatted = Phone::format($code ?: self::DEFAULT_CODE, $number);

        return MemberValue::phone($formatted ?? (str_starts_with($number, '+') ? $number : ($code ?: self::DEFAULT_CODE).$number));
    }

    /** "+919800000001" / "+91 98000 00001" / "9800000001" → ["+91", "9800000001"], for prefilling the form. */
    public static function split(?string $phone): array
    {
        $phone = trim((string) $phone);
        if ($phone === '' || ! str_starts_with($phone, '+')) {
            return [self::DEFAULT_CODE, $phone];
        }
        $digits = '+'.preg_replace('/\D+/', '', $phone);
        $codes = Phone::codes();
        usort($codes, fn ($a, $b) => strlen($b) <=> strlen($a));
        foreach ($codes as $code) {
            if (str_starts_with($digits, $code)) {
                return [$code, substr($digits, strlen($code))];
            }
        }

        return [self::DEFAULT_CODE, $phone];
    }
}
