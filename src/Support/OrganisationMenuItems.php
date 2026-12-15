<?php

namespace Iquesters\Community\Support;

use Iquesters\Community\Database\Seeders\CommunitySeeder;
use Iquesters\Foundation\Models\Module;
use Spatie\Permission\Models\Role;

/**
 * Setting organisation_menu: the organisers' member pages in the Organisation
 * menu (organisation module's OrganisationMenu), for apps where a community is
 * an organisation (e.g. Shoz): Members, Applications and Membership form. The
 * Community menu is then hidden from everyone, super-admins too (they find the
 * same pages under Organisation; /module/community still opens). Off (the
 * default, e.g. the alumni app): nothing is added and the Community menu stays.
 * After changing the setting, run community:seed (or apply()).
 */
final class OrganisationMenuItems
{
    public static function register(): void
    {
        $registry = 'Iquesters\\Organisation\\Support\\OrganisationMenu';
        if (class_exists($registry)) {
            app($registry)->add('community', fn () => self::on() ? self::entries() : [], 20);
        }
    }

    public static function on(): bool
    {
        return (bool) (DirectoryFields::conf()->organisation_menu ?? false);
    }

    /**
     * The setting, now: who sees the Community menu (CommunitySeeder::MODULE_ROLES, or
     * nobody), and the Organisation menu with these items or without them.
     */
    public static function apply(): void
    {
        $module = Module::query()->where('name', CommunitySeeder::MODULE_NAME)->first();
        if ($module) {
            $names = self::on() ? [] : CommunitySeeder::MODULE_ROLES;
            $module->assignRoles(Role::query()->whereIn('name', $names)->where('guard_name', 'web')->pluck('id')->all());
        }

        $registry = 'Iquesters\\Organisation\\Support\\OrganisationMenu';
        if (class_exists($registry)) {
            $registry::sync();
        }

        // The organisation's forms say where Membership form is (the kind of community's hint).
        $questions = 'Iquesters\\Organisation\\Support\\OrganisationQuestions';
        if (class_exists($questions)) {
            $questions::syncForms();
        }
    }

    /** The items, as a sidebar declares them ("table": a table schema's slug). */
    public static function entries(): array
    {
        $tab = fn (string $key, string $icon, string $label, ?string $status) => array_filter([
            'key' => $key,
            'icon' => $icon,
            'label' => $label,
            'table' => ApplicationTable::SLUG,
            'params' => $status ? ['status' => $status] : null,
        ]);

        return [
            [
                'key' => 'community-members',
                'icon' => 'fas fa-address-book',
                'label' => 'Members',
                'table' => CommunitySeeder::MEMBER_TABLE,
                'permission' => CommunitySeeder::MANAGE_PERMISSION,
            ],
            [
                // As in the Community menu: "Waiting" opens the table itself, the others filter it.
                'key' => 'community-applications',
                'icon' => 'fas fa-user-check',
                'label' => 'Applications',
                'table' => ApplicationTable::SLUG,
                'permission' => CommunitySeeder::MANAGE_PERMISSION,
                'children' => [
                    $tab('waiting', 'fas fa-hourglass-half', 'Waiting', null),
                    $tab('on-hold', 'fas fa-circle-pause', 'On hold', 'on_hold'),
                    $tab('approved', 'fas fa-circle-check', 'Approved', 'approved'),
                    $tab('rejected', 'fas fa-circle-xmark', 'Rejected', 'rejected'),
                    $tab('all', 'fas fa-list', 'All', 'all'),
                ],
            ],
            [
                // The organisation's kind of community and its own questions.
                'key' => 'community-membership-form',
                'icon' => 'fas fa-list-check',
                'label' => 'Membership form',
                'route' => 'community.membership-form.index',
                'permission' => CommunitySeeder::MANAGE_PERMISSION,
            ],
        ];
    }
}
