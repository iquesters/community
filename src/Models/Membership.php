<?php

namespace Iquesters\Community\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Iquesters\Foundation\System\Traits\HasMetas;
use Iquesters\Foundation\Support\Author;
use Iquesters\Foundation\Support\UserModel;
use Iquesters\Organisation\Models\Organisation;
use Iquesters\Foundation\Support\Uid;

/**
 * A person's membership of one organisation: their application and its approval.
 * (Paid / unpaid and validity are separate and come with membership periods.)
 *
 * What the applicant entered is read and written as application_data (an array, as the forms
 * send it): its name, email and mobile and the terms they agreed to are columns, the
 * organisation's own questions membership_metas, what they completed at the school
 * membership_school_records. No JSON column (team rule).
 *
 * @property string $uid
 * @property string $status
 * @property array|null $application_data
 */
class Membership extends Model
{
    use HasMetas;

    /** Answers kept in columns: the key in application_data => the column. */
    private const ANSWER_COLUMNS = ['name' => 'applicant_name', 'email' => 'applicant_email', 'phone' => 'applicant_phone'];

    /** @var array{metas: array<string, string>, schools: list<array<string, mixed>>}|null set with application_data, saved with the membership */
    private ?array $pendingAnswers = null;

    public const STATUS_APPLIED = 'applied';

    public const STATUS_ON_HOLD = 'on_hold';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUSES = [self::STATUS_APPLIED, self::STATUS_ON_HOLD, self::STATUS_APPROVED, self::STATUS_REJECTED];

    /** Waiting for an admin. */
    public const OPEN_STATUSES = [self::STATUS_APPLIED, self::STATUS_ON_HOLD];

    /** Which status may follow which. A rejected person applies again with a new application. */
    public const TRANSITIONS = [
        self::STATUS_APPLIED => [self::STATUS_ON_HOLD, self::STATUS_APPROVED, self::STATUS_REJECTED],
        self::STATUS_ON_HOLD => [self::STATUS_APPLIED, self::STATUS_APPROVED, self::STATUS_REJECTED],
        self::STATUS_APPROVED => [],
        self::STATUS_REJECTED => [],
    ];

    public const LABELS = [
        self::STATUS_APPLIED => 'Applied',
        self::STATUS_ON_HOLD => 'On hold',
        self::STATUS_APPROVED => 'Approved',
        self::STATUS_REJECTED => 'Rejected',
    ];

    protected $table = 'memberships';

    protected $fillable = [
        'uid',
        'organisation_id',
        'user_id',
        'member_record_id',
        'status',
        'application_data',
        'applicant_name',
        'applicant_email',
        'applicant_phone',
        'terms_version',
        'terms_accepted_at',
        'decision_note',
        'decided_by',
        'decided_at',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'decided_at' => 'datetime',
        'terms_accepted_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $membership) {
            $membership->uid ??= Uid::make();
        });
        // The answers set with application_data: after the row, as they need its id.
        static::saved(fn (self $membership) => $membership->saveAnswers());
    }

    public function metas(): HasMany
    {
        return $this->hasMany(MembershipMeta::class, 'ref_parent');
    }

    public function schoolRecords(): HasMany
    {
        return $this->hasMany(MembershipSchoolRecord::class)->orderBy('position');
    }

    /** What the applicant entered (directory field id => answer, school_records, _terms), or null. */
    public function getApplicationDataAttribute(): ?array
    {
        $data = [];
        foreach (self::ANSWER_COLUMNS as $key => $column) {
            if (($value = $this->getAttributeFromArray($column)) !== null) {
                $data[$key] = $value;
            }
        }
        if ($this->exists) {
            $metas = $this->metas->where('status', 'active')->pluck('meta_value', 'meta_key')->all();
            $data += Arr::undot($metas);
            $schools = $this->schoolRecords->map(fn (MembershipSchoolRecord $row) => $row->toRow())->all();
            if ($schools !== []) {
                $data['school_records'] = $schools;
            }
        }
        if (($version = $this->getAttributeFromArray('terms_version')) !== null) {
            $data['_terms'] = ['version' => $version, 'accepted_at' => $this->terms_accepted_at?->toIso8601String()];
        }

        return $data === [] ? null : $data;
    }

    /** Replaces every answer (null: none, e.g. a deleted account's). */
    public function setApplicationDataAttribute(?array $data): void
    {
        $data ??= [];
        foreach (self::ANSWER_COLUMNS as $key => $column) {
            $value = $data[$key] ?? null;
            $this->attributes[$column] = is_scalar($value) && trim((string) $value) !== '' ? (string) $value : null;
        }
        $terms = is_array($data['_terms'] ?? null) ? $data['_terms'] : [];
        $this->attributes['terms_version'] = isset($terms['version']) && $terms['version'] !== '' ? (string) $terms['version'] : null;
        $this->terms_accepted_at = ! empty($terms['accepted_at']) ? Carbon::parse($terms['accepted_at'])->utc() : null;

        $metas = [];
        foreach (Arr::dot(array_diff_key($data, array_flip([...array_keys(self::ANSWER_COLUMNS), '_terms', 'school_records']))) as $key => $value) {
            if ($value !== null && $value !== [] && ! is_object($value)) {
                $metas[(string) $key] = is_bool($value) ? ($value ? '1' : '0') : (string) $value;
            }
        }
        $schools = [];
        foreach (array_values(array_filter((array) ($data['school_records'] ?? []), 'is_array')) as $position => $row) {
            $schools[] = [
                'position' => $position,
                'level' => isset($row['level']) && $row['level'] !== '' ? (string) $row['level'] : null,
                'year' => is_numeric($row['year'] ?? null) ? (int) $row['year'] : null,
                'class_left' => is_numeric($row['class_left'] ?? null) ? (int) $row['class_left'] : null,
                'stream' => isset($row['stream']) && $row['stream'] !== '' ? (string) $row['stream'] : null,
            ];
        }
        $this->pendingAnswers = ['metas' => $metas, 'schools' => $schools];
    }

    private function saveAnswers(): void
    {
        if ($this->pendingAnswers === null) {
            return;
        }
        [$metas, $schools] = [$this->pendingAnswers['metas'], $this->pendingAnswers['schools']];
        $this->pendingAnswers = null;
        DB::transaction(function () use ($metas, $schools) {
            $this->metas()->delete();
            $by = Author::current();
            foreach ($metas as $key => $value) {
                $this->metas()->create(['meta_key' => $key, 'meta_value' => $value, 'status' => 'active', 'created_by' => $by, 'updated_by' => $by]);
            }
            $this->schoolRecords()->delete();
            foreach ($schools as $row) {
                $this->schoolRecords()->create($row);
            }
        });
        $this->unsetRelation('metas');
        $this->unsetRelation('schoolRecords');
    }

    public function organisation(): BelongsTo
    {
        return $this->belongsTo(Organisation::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(UserModel::name());
    }

    public function memberRecord(): BelongsTo
    {
        return $this->belongsTo(MemberRecord::class);
    }

    public function histories(): HasMany
    {
        return $this->hasMany(MembershipStatusHistory::class)->orderBy('id');
    }

    public function proofs(): HasMany
    {
        return $this->hasMany(ApplicationProof::class)->orderBy('id');
    }

    public function canMoveTo(string $status): bool
    {
        return in_array($status, self::TRANSITIONS[$this->status] ?? [], true);
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN_STATUSES, true);
    }

    public function statusLabel(): string
    {
        return self::LABELS[$this->status] ?? Str::headline($this->status);
    }
}
