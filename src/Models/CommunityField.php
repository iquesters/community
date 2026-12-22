<?php

namespace Iquesters\Community\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Iquesters\Community\Support\AnswerLists;
use Iquesters\Community\Support\GenderList;
use Iquesters\Foundation\Support\Uid;
use Iquesters\Organisation\Models\Organisation;

/**
 * One of an organisation's membership questions (Membership form): from its
 * kind of community or added by an admin. The answer is a member record meta
 * under `key`.
 */
class CommunityField extends Model
{
    protected $table = 'community_fields';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_HIDDEN = 'hidden';

    public const SOURCE_CATEGORY = 'category';

    public const SOURCE_CUSTOM = 'custom';

    /** What an admin can ask, and what the form engine draws for each. */
    public const TYPES = [
        'text' => 'Short answer',
        'textarea' => 'Long answer',
        'number' => 'Number',
        'date' => 'Date',
        'email' => 'Email',
        'tel' => 'Phone number',
        'url' => 'Link (website)',
        'select' => 'Drop-down list (one choice)',
        'radio' => 'Buttons (one choice)',
        'checkboxes' => 'Tick boxes (several choices)',
        'yesno' => 'One tick box (yes or no)',
    ];

    /** Types with a list of choices. */
    public const WITH_OPTIONS = ['select', 'radio', 'checkboxes'];

    protected $fillable = ['uid', 'organisation_id', 'key', 'label', 'type', 'required', 'options', 'help_text', 'sort', 'status', 'source', 'created_by', 'updated_by'];

    protected $casts = ['required' => 'boolean', 'options' => 'array', 'sort' => 'integer'];

    protected static function booted(): void
    {
        static::creating(fn (self $field) => $field->uid ??= Uid::make());
    }

    public function organisation(): BelongsTo
    {
        return $this->belongsTo(Organisation::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE);
    }

    public function hasOptions(): bool
    {
        return in_array($this->type, self::WITH_OPTIONS, true);
    }

    /**
     * The choices: value => label. A choice is a word (its own value), or
     * {value, label} (e.g. gender: male → Male, as event registrations save it).
     *
     * @return array<string, string>
     */
    public function choiceLabels(): array
    {
        // The usual gender choices: from master data, so an admin's change there shows here too.
        if ($this->key === GenderList::FIELD && GenderList::isUsual($this->options)) {
            return GenderList::choices();
        }
        // So are the other ready-made lists (blood group, T-shirt size…), unless the organisation changed them.
        if (($listed = AnswerLists::choicesOf($this)) !== null) {
            return $listed;
        }
        $choices = [];
        foreach ((array) $this->options as $option) {
            $value = trim((string) (is_array($option) ? ($option['value'] ?? '') : $option));
            if ($value !== '') {
                $choices[$value] = trim((string) (is_array($option) ? ($option['label'] ?? $value) : $option));
            }
        }

        return $choices;
    }

    /** @return list<string> the choices' values */
    public function choices(): array
    {
        return array_map('strval', array_keys($this->choiceLabels()));
    }

    public function typeLabel(): string
    {
        return self::TYPES[$this->type] ?? ucfirst($this->type);
    }
}
