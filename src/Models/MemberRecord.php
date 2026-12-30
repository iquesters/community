<?php

namespace Iquesters\Community\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Iquesters\Foundation\System\Traits\HasMetas;
use Iquesters\Foundation\Support\UserModel;
use Iquesters\Organisation\Models\Organisation;
use Iquesters\Foundation\Support\Uid;

/**
 * One person in the member directory, with or without a login.
 *
 * @property string $uid
 * @property string $name
 * @property ?string $email
 * @property ?string $phone
 * @property string $source
 */
class MemberRecord extends Model
{
    use HasMetas;

    public const SOURCE_BULK_UPLOAD = 'bulk_upload';

    public const SOURCE_MANUAL = 'manual';

    public const SOURCE_REGISTRATION = 'registration';

    /** An organisation admin, made a member automatically (AdminMemberships). */
    public const SOURCE_ADMIN = 'admin';

    /** An alumnus guest of a paid event registration, without an account yet (linked when they sign in). */
    public const SOURCE_EVENT = 'event_registration';

    protected $table = 'member_records';

    protected $fillable = [
        'uid',
        'organisation_id',
        'user_id',
        'name',
        'email',
        'phone',
        'source',
        'status',
        'created_by',
        'updated_by',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $record) {
            $record->uid ??= Uid::make();
        });
    }

    /** What they completed at the school: levels and years (ICSE 2003, ISC 2005), or the class they left after. */
    public function schoolRecords(): HasMany
    {
        return $this->hasMany(MemberSchoolRecord::class);
    }

    public function metas(): HasMany
    {
        return $this->hasMany(MemberRecordMeta::class, 'ref_parent');
    }

    public function organisation(): BelongsTo
    {
        return $this->belongsTo(Organisation::class);
    }

    /** Their account, once they are on the app. */
    public function user(): BelongsTo
    {
        return $this->belongsTo(UserModel::name());
    }
}
