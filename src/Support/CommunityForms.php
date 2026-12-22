<?php

namespace Iquesters\Community\Support;

use Iquesters\Foundation\Support\Author;
use Iquesters\Organisation\Models\Organisation;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Iquesters\Foundation\Support\Uid;
use Iquesters\UserInterface\Support\LiveForms;

/**
 * Community's other form schemas (the application and decision forms have
 * their own classes): bulk upload, its confirm step, and the organisation
 * choice on Membership. community:seed rebuilds them; the module owns them.
 * The forms of one organisation are built when they are opened (live()).
 */
class CommunityForms
{
    public const IMPORT = 'community-member-import';

    public const IMPORT_CONFIRM = 'community-member-import-confirm';

    public const ORGANISATION_CHOICE = 'community-organisation-choice';

    public const MEMBERSHIP_PAY = 'community-membership-pay';

    /** The same, with an optional donation (the organisation offers it with every paid order). */
    public const MEMBERSHIP_PAY_DONATION = 'community-membership-pay-donation';

    public static function syncAll(): void
    {
        self::upsert(self::IMPORT, 'Bulk upload of members', self::import());
        self::upsert(self::IMPORT_CONFIRM, 'Confirm bulk upload', self::importConfirm());
        self::upsert(self::ORGANISATION_CHOICE, 'Choose an organisation', self::organisationChoice());
        self::upsert(self::MEMBERSHIP_PAY_DONATION, 'Pay membership (with a donation)', [
            'endpoint' => '/community/membership/{uid}/pay',
            'method' => 'POST',
            'submitButtonLabel' => 'Pay membership',
            'allowCancel' => false,
            'modes' => ['edit' => ['allowCancel' => false, 'allowDelete' => false]],
            'disableSnackbar' => true,
            'defaultFieldSize' => 12,
            'fields' => [
                ['id' => 'donation', 'label' => 'Add a donation, ₹ (optional)', 'type' => 'number', 'min' => 1, 'step' => '1', 'placeholder' => 'No donation', 'helperText' => 'Leave empty for none.'],
            ],
        ]);
        self::upsert(self::MEMBERSHIP_PAY, 'Pay membership', [
            'endpoint' => '/community/membership/{uid}/pay',
            'method' => 'POST',
            'submitButtonLabel' => 'Pay membership',
            'allowCancel' => false,
            'modes' => ['edit' => ['allowCancel' => false, 'allowDelete' => false]],
            'disableSnackbar' => true,
            'fields' => [],
        ]);
    }

    /** An organisation's "Pay membership" with its donation: community-membership-pay-donation-{uid}. */
    public static function payDonationSlug(Organisation $organisation): string
    {
        return self::MEMBERSHIP_PAY_DONATION.'-'.strtolower($organisation->uid);
    }

    /**
     * An organisation's "Pay membership" form with its donation (commerce donation
     * product): its "Why give", its suggested amounts as buttons (one marked Suggested),
     * "Other amount", and a plain "No thanks" once an amount is picked; nothing picked
     * beforehand. Without suggestions: one amount box. Null: it offers no donation.
     */
    public static function payDonation(Organisation $organisation): ?array
    {
        $product = MembershipPurchase::donation($organisation);
        if (! $product || ! method_exists($product, 'amountLimits')) {
            return null;
        }

        return [
            'endpoint' => '/community/membership/{uid}/pay',
            'method' => 'POST',
            'submitButtonLabel' => 'Pay membership',
            'allowCancel' => false,
            'modes' => ['edit' => ['allowCancel' => false, 'allowDelete' => false]],
            'disableSnackbar' => true,
            'defaultFieldSize' => 12,
            'fields' => self::donationFields($organisation, $product),
        ];
    }

    /**
     * The forms of one organisation: how each one's slug starts (its uid follows) => its name
     * and how it is built; null when it has no such form. Nothing is saved for them: they follow
     * its questions, school levels and prices, and the lists of master data, at once.
     *
     * @return array<string, array{0: string, 1: \Closure(Organisation): ?array}>
     */
    public static function live(): array
    {
        return [
            ApplicationForm::SLUG.'-' => ['Membership application', fn (Organisation $organisation) => ApplicationForm::schema($organisation)],
            ApplicationForm::DETAILS_SLUG.'-' => ['Member details', fn (Organisation $organisation) => ApplicationForm::details($organisation)],
            SchoolForms::RECORDS.'-' => ['School records', fn (Organisation $organisation) => SchoolForms::records($organisation)],
            self::MEMBERSHIP_PAY_DONATION.'-' => ['Pay membership (with a donation)', fn (Organisation $organisation) => self::payDonation($organisation)],
        ];
    }

    /** The service provider: tell user-interface how the forms of one organisation are built. */
    public static function registerLive(): void
    {
        foreach (self::live() as $prefix => [, $build]) {
            LiveForms::register($prefix, function (string $uid) use ($build): ?array {
                $organisation = Organisation::query()->where('uid', $uid)->first();

                return $organisation ? $build($organisation) : null;
            });
        }
    }

    /** The donation's fields: "Support {organisation}", its amount buttons (or one box), "Other amount", "No thanks". */
    public static function donationFields(Organisation $organisation, $product): array
    {
        $limits = $product->amountLimits();
        $text = $product->amountLimitsText();
        $fields = [[
            // Stands out (a tinted panel), so people notice they can give.
            'id' => 'giving', 'type' => 'section', 'label' => 'Support '.$organisation->name, 'highlight' => true,
            'description' => (method_exists($product, 'donationMessage') ? $product->donationMessage() : null)
                ?? 'Would you like to add a donation? Every gift helps '.$organisation->name.'. It is optional.',
        ]];
        $amount = ['id' => 'donation', 'type' => 'number', 'min' => $limits['min'], 'step' => '1', 'helperText' => $text.'.']
            + ($limits['max'] !== null ? ['max' => $limits['max']] : []);
        $suggested = method_exists($product, 'suggestedAmounts') ? $product->suggestedAmounts() : [];
        if ($suggested) {
            $highlight = $product->highlightedAmount();
            $options = array_map(fn (float $a) => ['value' => self::amountKey($a), 'label' => $product->formatAmount($a)]
                + ($a === $highlight ? ['highlight' => true, 'badge' => 'Suggested'] : []), $suggested);
            $options[] = ['value' => 'other', 'label' => 'Other amount'];
            $options[] = ['value' => 'none', 'label' => 'No thanks', 'clear' => true];
            $fields[] = ['id' => 'donation_choice', 'label' => 'Choose an amount', 'type' => 'radio', 'display' => 'buttons', 'options' => $options];
            $fields[] = $amount + ['label' => 'Your amount', 'placeholder' => 'Enter the amount', 'showWhen' => ['field' => 'donation_choice', 'equals' => 'other']];
        } else {
            $fields[] = $amount + ['label' => 'Add a donation, ₹ (optional)', 'placeholder' => 'No donation', 'helperText' => $text.'; leave empty for none.'];
        }

        return $fields;
    }

    /** A saved donation as the form's choice: its suggested amount, "other", or none. */
    public static function donationChoiceOf($product, float $donation): array
    {
        $choices = self::donationChoices($product);
        if ($donation <= 0) {
            return [];
        }
        if ($choices === []) {
            return ['donation' => $donation];
        }

        return in_array(self::amountKey($donation), $choices, true)
            ? ['donation_choice' => self::amountKey($donation)]
            : ['donation_choice' => 'other', 'donation' => $donation];
    }

    /** The donation chosen on that form: a suggested amount, the amount typed for "Other", else 0. */
    public static function donationFrom($product, array $data): float
    {
        $suggested = method_exists($product, 'suggestedAmounts') ? array_map(fn (float $a) => self::amountKey($a), $product->suggestedAmounts()) : [];
        $choice = (string) ($data['donation_choice'] ?? '');
        if ($suggested !== [] && $choice !== 'other') {
            return in_array($choice, $suggested, true) ? round((float) $choice, 2) : 0.0;
        }

        return max(0, round((float) ($data['donation'] ?? 0), 2));
    }

    /** @return array<int, string> the choices that form accepts */
    public static function donationChoices($product): array
    {
        $suggested = method_exists($product, 'suggestedAmounts') ? array_map(fn (float $a) => self::amountKey($a), $product->suggestedAmounts()) : [];

        return $suggested ? [...$suggested, 'other', 'none'] : [];
    }

    private static function amountKey(float $amount): string
    {
        return rtrim(rtrim(number_format($amount, 2, '.', ''), '0'), '.');
    }

    public static function import(): array
    {
        return [
            'endpoint' => '/community/members/import/preview',
            'method' => 'POST',
            'submitButtonLabel' => 'Preview',
            'allowCancel' => false,
            'modes' => ['edit' => ['allowCancel' => false]],
            'defaultFieldSize' => 12,
            'disableSnackbar' => true,
            'fields' => [
                ['id' => 'upload', 'type' => 'section', 'label' => 'Upload a CSV file', 'description' => 'One row per person. You see a preview with errors and duplicates before anything is saved.'],
                ['id' => 'organisation_uid', 'label' => 'Organisation', 'type' => 'select', 'required' => true, 'optionsFrom' => ['url' => '/community/members/import/organisations']],
                ['id' => 'file', 'label' => 'CSV file', 'type' => 'file', 'required' => true, 'accept' => '.csv,text/csv', 'helperText' => 'From Excel: File → Save As → "CSV UTF-8". Download the template for the columns.'],
            ],
        ];
    }

    public static function importConfirm(): array
    {
        return [
            'endpoint' => '/community/members/import/{uid}',
            'method' => 'POST',
            'submitButtonLabel' => 'Import',
            'allowCancel' => false,
            'modes' => ['edit' => ['allowCancel' => false]],
            'defaultFieldSize' => 12,
            'disableSnackbar' => true,
            'fields' => [
                ['id' => 'on_duplicate', 'label' => 'People already in your data', 'type' => 'select', 'required' => true, 'options' => [
                    ['value' => 'skip', 'label' => 'Skip them'],
                    ['value' => 'update', 'label' => 'Update their record with the new values (one match only)'],
                ]],
            ],
            // One row: drop this preview and choose another file, or import it.
            'actions' => [
                [
                    'type' => 'link',
                    'route' => '/community/members/import',
                    'text' => 'Upload another file',
                    'element' => ['type' => 'a', 'variant' => 'outline', 'color' => 'secondary', 'size' => 'sm'],
                    'align' => 'end',
                    'row' => 0,
                ],
                [
                    'type' => 'submit',
                    'route' => '#',
                    'text' => 'Import',
                    'element' => ['type' => 'button', 'color' => 'primary', 'size' => 'sm'],
                    'align' => 'end',
                    'row' => 0,
                ],
            ],
        ];
    }

    public static function organisationChoice(): array
    {
        return [
            'endpoint' => '/community/membership/organisation',
            'method' => 'POST',
            'submitButtonLabel' => 'Continue',
            'allowCancel' => false,
            'modes' => ['edit' => ['allowCancel' => false]],
            'defaultFieldSize' => 12,
            'disableSnackbar' => true,
            'fields' => [
                ['id' => 'organisation_uid', 'label' => 'Which organisation do you want to join?', 'type' => 'select', 'required' => true, 'optionsFrom' => ['url' => '/community/membership/organisations']],
            ],
        ];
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
