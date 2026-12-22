<?php

namespace Iquesters\Community\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** What an applicant said they completed at the school (a level and year, or the class they left after). */
class MembershipSchoolRecord extends Model
{
    protected $table = 'membership_school_records';

    protected $fillable = ['membership_id', 'position', 'level', 'year', 'class_left', 'stream'];

    protected $casts = ['position' => 'integer', 'year' => 'integer', 'class_left' => 'integer'];

    public function membership(): BelongsTo
    {
        return $this->belongsTo(Membership::class);
    }

    /** @return array{level: ?string, year: ?int, class_left: ?int, stream: ?string} */
    public function toRow(): array
    {
        return ['level' => $this->level, 'year' => $this->year, 'class_left' => $this->class_left, 'stream' => $this->stream];
    }
}
