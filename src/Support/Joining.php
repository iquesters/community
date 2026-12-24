<?php

namespace Iquesters\Community\Support;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Iquesters\Community\Models\Membership;
use Iquesters\Organisation\Models\Organisation;

/**
 * Whether people can join an organisation as members themselves: the app's setting
 * (self_registration) and the organisation's own answer to "Can people join as members?" (yes
 * until its admins say no). It is about new members only: members stay, and someone who applied
 * before can still answer the admins or pay.
 */
class Joining
{
    /** Organisation meta: "no" when people can't join. */
    public const META = 'join_members';

    public static function open(?Organisation $organisation): bool
    {
        return (bool) DirectoryFields::conf()->self_registration && $organisation?->getMetaValue(self::META) !== 'no';
    }

    /** May this person send the form: a new member while joining is open, or someone who has applied already. */
    public static function allows(?Organisation $organisation, ?Membership $membership): bool
    {
        return self::open($organisation) || ((bool) DirectoryFields::conf()->self_registration && (bool) $membership?->isOpen());
    }

    /** Of these organisations, the ones people can join. */
    public static function among(Collection $organisations): Collection
    {
        $closed = DB::table('organisation_metas')->where('meta_key', self::META)->where('meta_value', 'no')
            ->whereIn('ref_parent', $organisations->pluck('id'))->pluck('ref_parent')->all();

        return $organisations->reject(fn ($organisation) => in_array($organisation->id, $closed))->values();
    }

    /** The question on the organisation's own forms (organisation module's OrganisationQuestions). */
    public static function registerQuestion(): void
    {
        $registry = 'Iquesters\\Organisation\\Support\\OrganisationQuestions';
        if (! class_exists($registry)) {
            return;
        }
        app($registry)->add(self::META, [
            'field' => fn () => [
                'label' => 'Can people join as members?',
                'type' => 'select',
                'options' => [['value' => 'yes', 'label' => 'Yes'], ['value' => 'no', 'label' => 'No']],
                'helperText' => 'No: the public page has no "Join as member" button. An event whose registration includes membership still makes members.',
            ],
            'rules' => fn () => ['string', Rule::in(['yes', 'no'])],
            'value' => fn (Organisation $organisation) => $organisation->getMetaValue(self::META) === 'no' ? 'no' : 'yes',
            'save' => fn (Organisation $organisation, $value, ?int $by) => $organisation->setMetaValue(self::META, (string) $value, $by),
        ], 20);
    }
}
