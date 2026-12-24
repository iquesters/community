<?php

namespace Iquesters\Community\Support;

use Illuminate\Support\Facades\Gate;
use Iquesters\Community\Database\Seeders\CommunitySeeder;
use Iquesters\Foundation\Models\Module;
use Iquesters\Organisation\Models\Organisation;
use Spatie\Permission\Models\Role;

/**
 * Setting organisation_menu: the organisers' member pages in the Organisation
 * menu (organisation module's OrganisationMenu), for apps where a community is
 * an organisation (e.g. Shoz): Members, Directory, Applications, Membership form, Bulk upload
 * and, for a school alumni association, School levels. The Community menu is then
 * hidden from everyone, super-admins too (they find the same pages under
 * Organisation; /module/community still opens). Off (the default, e.g. the alumni
 * app): nothing is added and the Community menu stays.
 * After changing the setting, run community:seed (or apply()).
 */
final class OrganisationMenuItems
{
    /**
     * Who sees School levels in the Organisation menu (a gate ability, as the menu checks an
     * item's "permission"): an organiser working in a school alumni association.
     */
    public const SCHOOL_LEVELS = 'community-school-levels';

    public static function register(): void
    {
        $registry = 'Iquesters\\Organisation\\Support\\OrganisationMenu';
        if (class_exists($registry)) {
            app($registry)->add('community', fn () => self::on() ? self::entries() : [], 20);
        }

        Gate::define(self::SCHOOL_LEVELS, fn ($user) => self::schoolLevelsFor($user));
    }

    /**
     * School levels are for a school alumni association: the organisation worked in (chosen at
     * the top) is one, or, with none chosen (a super-admin's All organisations), one of those
     * the person manages is.
     */
    public static function schoolLevelsFor($user): bool
    {
        if (! $user || ! $user->can(CommunitySeeder::MANAGE_PERMISSION)) {
            return false;
        }

        $context = OrganisationResolver::context();
        if ($context) {
            return CommunityCategories::isSchool($context);
        }

        $ids = CommunityAccess::manageableOrganisationIds($user);

        return $ids !== [] && Organisation::query()->whereIn('id', $ids)
            ->whereHas('metas', fn ($m) => $m->where('meta_key', CommunityCategories::META)->whereIn('meta_value', CommunityCategories::schoolKinds()))
            ->exists();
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
                // What the members see of each other.
                'key' => 'community-directory',
                'icon' => 'fas fa-users',
                'label' => 'Directory',
                'table' => DirectoryTable::SLUG,
                'permission' => CommunitySeeder::DIRECTORY_PERMISSION,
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
            [
                // Members from a spreadsheet (CSV / Excel).
                'key' => 'community-members-import',
                'icon' => 'fas fa-file-import',
                'label' => 'Bulk upload',
                'route' => 'community.members.import.index',
                'permission' => CommunitySeeder::MANAGE_PERMISSION,
            ],
            [
                // Only for a school alumni association (the exams people pass out with).
                'key' => 'community-school-levels',
                'icon' => 'fas fa-graduation-cap',
                'label' => 'School levels',
                'route' => 'community.school-levels.index',
                'permission' => self::SCHOOL_LEVELS,
            ],
        ];
    }
}
