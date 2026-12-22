<?php

namespace Iquesters\Community\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One answer of a membership application to an organisation's own question (directory field id => answer). */
class MembershipMeta extends Model
{
    protected $table = 'membership_metas';

    protected $fillable = ['ref_parent', 'meta_key', 'meta_value', 'status', 'created_by', 'updated_by'];

    public function membership(): BelongsTo
    {
        return $this->belongsTo(Membership::class, 'ref_parent');
    }
}
