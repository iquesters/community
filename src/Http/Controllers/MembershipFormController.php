<?php

namespace Iquesters\Community\Http\Controllers;

use Iquesters\Foundation\Activity\ActivityLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Iquesters\Community\Models\CommunityField;
use Iquesters\Community\Models\MemberRecord;
use Iquesters\Community\Models\Membership;
use Iquesters\Community\Support\CommunityAccess;
use Iquesters\Community\Support\CommunityCategories;
use Iquesters\Community\Support\DirectoryFields;
use Iquesters\Community\Support\FieldForms;
use Iquesters\Community\Support\OrganisationResolver;
use Iquesters\Foundation\System\Http\ApiResponse;
use Iquesters\Foundation\System\Traits\Loggable;
use Iquesters\Organisation\Models\Organisation;

/**
 * Membership form (org-admins, website only): the organisation's kind of
 * community and its own questions. Choosing a kind adds its usual questions;
 * admins change, hide or remove them and add their own (any of
 * CommunityField::TYPES). The application form, the member's details form and
 * the apps follow at once. Also the record sections that show the answers.
 */
class MembershipFormController extends Controller
{
    use Loggable;

    public function index(Request $request): RedirectResponse
    {
        $ids = CommunityAccess::manageableOrganisationIds($request->user());
        $context = OrganisationResolver::context();
        $organisation = $context && in_array((int) $context->id, $ids, true)
            ? $context
            : Organisation::query()->whereIn('id', $ids)->orderBy('name')->first();
        abort_unless($organisation, 404, 'Create an organisation first.');

        return redirect()->route('community.membership-form.edit', $organisation->uid);
    }

    public function edit(Request $request, string $uid): View
    {
        $organisation = $this->organisation($request, $uid);
        FieldForms::syncAll();
        $category = CommunityCategories::of($organisation);

        return view('community::members.membership-form', [
            'organisation' => $organisation,
            'organisations' => Organisation::query()->whereIn('id', CommunityAccess::manageableOrganisationIds($request->user()))->orderBy('name')->get(['uid', 'name']),
            'category' => $category,
            'categoryLabel' => CommunityCategories::label($category),
            'categories' => CommunityCategories::all(),
            'categoryFormId' => FieldForms::CATEGORY,
            'addFormId' => FieldForms::ADD,
            'table' => [FieldForms::ensureTable(), route('community.membership-form.fields', $organisation->uid, false)],
            // What the form asks now, in order (the applicant's view).
            'asks' => $this->asks($organisation),
        ]);
    }

    public function category(Request $request, string $uid): JsonResponse
    {
        $organisation = $this->organisation($request, $uid);
        $data = $request->validate(['category' => ['required', 'string', Rule::in(array_keys(CommunityCategories::all()))]], [], ['category' => 'kind of community']);
        // The same kind again changes nothing: questions the admins hid or removed stay so.
        if (CommunityCategories::of($organisation) === $data['category']) {
            return response()->json(['success' => true, 'message' => 'That is already its kind of community: nothing changed.', 'redirect_url' => route('community.membership-form.edit', $organisation->uid).'#questions']);
        }
        CommunityCategories::apply($organisation, $data['category'], (int) $request->user()->id);
        session()->flash('success', 'The form now asks what a '.strtolower((string) CommunityCategories::label($data['category'])).' needs. Change the questions below.');

        return response()->json(['success' => true, 'message' => 'Saved.', 'redirect_url' => route('community.membership-form.edit', $organisation->uid).'#questions']);
    }

    // ---- The questions (generic table community-fields) ----

    public function fields(Request $request, string $uid): JsonResponse
    {
        $organisation = $this->organisation($request, $uid);
        $fields = CommunityField::query()->where('organisation_id', $organisation->id)->orderBy('sort')->orderBy('id')->get();
        $answers = CommunityCategories::answeredCounts($organisation, $fields->pluck('key')->all());
        $rows = $fields->map(fn (CommunityField $f) => FieldForms::row($f, $answers[$f->key] ?? 0))->all();

        return ApiResponse::success($rows, 'OK', 200, ['pagination' => ['total' => count($rows), 'offset' => 0, 'length' => max(1, count($rows))]]);
    }

    /** {data_url}/{uid}: one question for its form. */
    public function field(Request $request, string $uid, string $field): JsonResponse
    {
        $organisation = $this->organisation($request, $uid);
        $row = CommunityField::query()->where('organisation_id', $organisation->id)->where('uid', $field)->firstOrFail();

        return ApiResponse::success(FieldForms::row($row, CommunityCategories::answered($organisation, $row->key)));
    }

    public function store(Request $request, string $uid): JsonResponse
    {
        $organisation = $this->organisation($request, $uid);
        if (! CommunityCategories::of($organisation)) {
            return response()->json(['success' => false, 'message' => 'Choose the kind of community first.'], 422);
        }
        $data = $this->validated($request, false);
        $field = CommunityField::create($data + [
            'organisation_id' => $organisation->id,
            'key' => CommunityCategories::keyFor($organisation, $data['label']),
            'sort' => (int) CommunityField::query()->where('organisation_id', $organisation->id)->max('sort') + 10,
            'status' => CommunityField::STATUS_ACTIVE,
            'source' => CommunityField::SOURCE_CUSTOM,
            'created_by' => (int) $request->user()->id,
        ]);
        static::logInfo('Membership question added', ['organisation' => $organisation->uid, 'field' => $field->key]);
        ActivityLog::record('community.question_created', $field, ['question' => $field->label]);
        session()->flash('success', "\"{$field->label}\" is on the form.");

        return response()->json(['success' => true, 'message' => 'Question added.', 'redirect_url' => route('community.membership-form.edit', $organisation->uid).'#questions'], 201);
    }

    /** {uid} = the question. */
    public function update(Request $request, string $uid): JsonResponse
    {
        [$field, $organisation] = $this->question($request, $uid);
        $field->update($this->validated($request, true, $field) + ['updated_by' => (int) $request->user()->id]);
        if ($changed = array_values(array_diff(array_keys($field->getChanges()), ['updated_at', 'updated_by']))) {
            ActivityLog::record('community.question_changed', $field, ['question' => $field->label, 'changed' => $changed]);
        }

        return response()->json(['success' => true, 'message' => 'Question saved.', 'data' => FieldForms::row($field, CommunityCategories::answered($organisation, $field->key))]);
    }

    /** {uid} = the question: removed only when nobody answered it (else hide it). */
    public function destroy(Request $request, string $uid): JsonResponse
    {
        [$field, $organisation] = $this->question($request, $uid);
        if (($answers = CommunityCategories::answered($organisation, $field->key)) > 0) {
            $message = ($answers === 1 ? '1 member has' : "{$answers} members have").' answered it. Hide it instead: the answers stay.';

            return response()->json(['success' => false, 'message' => $message], 422);
        }
        $field->delete();
        ActivityLog::record('community.question_deleted', $field, ['question' => $field->label]);

        return response()->json(['success' => true, 'message' => 'Question removed.']);
    }

    // ---- Record sections: the answers to the organisation's own questions ----

    /** An application's answers (Applications record). */
    public function applicationAnswers(Request $request, string $uid): View
    {
        $membership = Membership::query()->with('organisation')->where('uid', $uid)->firstOrFail();
        abort_unless(CommunityAccess::canManageOrganisation($request->user(), (int) $membership->organisation_id), 404);

        return $this->answers($membership->organisation, (array) $membership->application_data);
    }

    /** A member record's answers (Member records record). */
    public function memberAnswers(Request $request, string $uid): View
    {
        $record = MemberRecord::query()->with('organisation')->where('uid', $uid)->firstOrFail();
        abort_unless(CommunityAccess::canManageOrganisation($request->user(), (int) $record->organisation_id), 404);

        return $this->answers($record->organisation, $record->metaValues());
    }

    private function answers(?Organisation $organisation, array $values): View
    {
        $rows = [];
        if (CommunityCategories::of($organisation)) {
            foreach (CommunityField::query()->where('organisation_id', $organisation->id)->orderBy('sort')->orderBy('id')->get() as $field) {
                $value = $values[$field->key] ?? null;
                $value = is_array($value) ? implode(', ', $value) : $value;
                // A choice as people saw it (male → Male).
                $value = is_bool($value) ? ($value ? 'Yes' : null) : ($field->choiceLabels()[(string) $value] ?? $value);
                $rows[] = ['label' => $field->label, 'value' => $value, 'hidden' => $field->status !== CommunityField::STATUS_ACTIVE];
            }
        }

        return view('community::members.answers-section', ['rows' => $rows, 'category' => CommunityCategories::label(CommunityCategories::of($organisation))]);
    }

    // ----

    /** @return list<string> the form's questions, as an applicant meets them */
    private function asks(Organisation $organisation): array
    {
        $asks = array_map(fn ($f) => $f['label'].($f['required'] ? ' *' : ''), DirectoryFields::all($organisation));
        if (CommunityCategories::hasSchoolRecords($organisation)) {
            $asks[] = 'What you completed at the school (School levels)';
        }

        return $asks;
    }

    private function validated(Request $request, bool $edit, ?CommunityField $existing = null): array
    {
        $data = $request->validate([
            'label' => ['required', 'string', 'max:120'],
            'type' => ['required', Rule::in(array_keys(CommunityField::TYPES))],
            'options' => ['nullable', 'string', 'max:2000', Rule::requiredIf(fn () => in_array($request->input('type'), CommunityField::WITH_OPTIONS, true))],
            'help_text' => ['nullable', 'string', 'max:255'],
            'required' => ['nullable', 'boolean'],
            'status' => [$edit ? 'required' : 'nullable', Rule::in([CommunityField::STATUS_ACTIVE, CommunityField::STATUS_HIDDEN])],
            'sort' => ['nullable', 'integer', 'min:0', 'max:9999'],
        ], [], ['label' => 'question', 'type' => 'answer', 'options' => 'choices', 'help_text' => 'line under it']);

        $choices = [];
        if (in_array($data['type'], CommunityField::WITH_OPTIONS, true)) {
            // One per line; commas would split a saved answer ("A, B"), so they go.
            $choices = collect(preg_split('/\r\n|\r|\n/', (string) ($data['options'] ?? '')))
                ->map(fn ($c) => trim(str_replace(',', ' ', $c)))->filter()->unique()->values()->all();
            if (count($choices) < 2) {
                throw \Illuminate\Validation\ValidationException::withMessages(['options' => 'Give at least two choices, one per line.']);
            }
            if (count($choices) > 30) {
                throw \Illuminate\Validation\ValidationException::withMessages(['options' => 'At most 30 choices.']);
            }
            // A choice kept as it was keeps its saved value (gender: "Male" stays male); none changed:
            // saved as they were, so the usual gender choices still come from master data.
            $values = array_flip($existing?->choiceLabels() ?? []);
            $unchanged = $existing && $choices === array_map('strval', array_values($existing->choiceLabels()));
            $choices = $unchanged ? $existing->options : array_map(fn ($label) => isset($values[$label]) && $values[$label] !== $label ? ['value' => (string) $values[$label], 'label' => $label] : $label, $choices);
        }

        return array_filter([
            'label' => trim($data['label']),
            'type' => $data['type'],
            'options' => $choices ?: null,
            'help_text' => isset($data['help_text']) ? (trim($data['help_text']) ?: null) : null,
            'required' => $request->boolean('required'),
            'status' => $edit ? $data['status'] : null,
            'sort' => $edit && isset($data['sort']) ? (int) $data['sort'] : null,
        ], fn ($v, $k) => $v !== null || in_array($k, ['options', 'help_text'], true), ARRAY_FILTER_USE_BOTH);
    }

    /** @return array{0: CommunityField, 1: Organisation} */
    private function question(Request $request, string $uid): array
    {
        $field = CommunityField::query()->with('organisation')->where('uid', $uid)->firstOrFail();
        abort_unless($field->organisation && CommunityAccess::canManageOrganisation($request->user(), (int) $field->organisation_id), 404);

        return [$field, $field->organisation];
    }

    /** One of the organisations the admin manages; another looks missing. */
    private function organisation(Request $request, string $uid): Organisation
    {
        $organisation = Organisation::query()->where('uid', $uid)->firstOrFail();
        abort_unless(CommunityAccess::canManageOrganisation($request->user(), (int) $organisation->id), 404);

        return $organisation;
    }
}
