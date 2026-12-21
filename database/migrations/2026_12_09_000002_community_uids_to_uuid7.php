<?php

use Illuminate\Database\Migrations\Migration;
use Iquesters\Foundation\Database\UidUpgrade;

/**
 * Membership, member record and proof uids, and the default organisation in the settings, become UUIDv7 (foundation Support\Uid):
 * each old ULID becomes its UUID by the fixed rule, and is kept in `legacy_uid`.
 * Nothing is deleted, and it can run again.
 */
return new class extends Migration
{
    private const TABLES = ['member_records', 'memberships', 'membership_periods', 'member_school_records', 'application_proofs'];

    public function up(): void
    {
        UidUpgrade::tables(self::TABLES);

        // The organisation chosen in the settings ("default_organisation_uid").
        UidUpgrade::jsonKeys('module_settings', 'settings', ['default_organisation_uid'], ['module' => 'iquesters/community']);
    }

    public function down(): void
    {
        // The chosen organisation in the settings: its old ULID again (from organisations' legacy_uid).
        UidUpgrade::restoreJsonKeys('module_settings', 'settings', ['default_organisation_uid'], ['organisations'], ['module' => 'iquesters/community']);
        UidUpgrade::restore(self::TABLES);
    }
};
