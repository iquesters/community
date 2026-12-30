# Member directory and bulk upload

## Records

A **member record** is a person in the directory. It may have no login: a 1962 alumnus from the school's register is a full record. A user is linked later, when their registration is approved (step 2).

| Table | Model | Holds |
|---|---|---|
| `member_records` | `MemberRecord` | `uid`, `organisation_id`, `user_id` (nullable), `name`, `email`, `phone` (normalised), `source` (`bulk_upload` / `manual` / `registration`), `status` |
| `member_record_metas` | `MemberRecordMeta` | The app's own fields: `ref_parent`, `meta_key`, `meta_value` (unique per record and key) |

Model names follow Laravel: singular class, plural table.

## Directory fields

`DirectoryFields::all()` returns the directory's fields from the form schema named by `directory_form`:

- `name`, `email` and `phone` are `member_records` columns; every other field is a meta field (`"meta": true` in the form, so the form saves it in `meta`);
- `name` is always there, even if removed from the form;
- value-less types (hidden, spacer, heading, file, image…) are skipped.

The seeder creates the form once from `directory_preset` (`DirectoryPresets`), then leaves it to the admins. After changing the form's fields, run `php artisan community:seed`: it writes the meta fields onto the `member_records` entity (`DirectoryFields::syncEntity()`), which the entity API needs to save them.

### An organisation's own questions (Membership form)

An organisation that chose its kind of community (`CommunityCategories::of($organisation)`, organisation meta `community_category`) asks its own questions instead: `DirectoryFields::all($organisation)` returns `name`, `email`, `phone`, then its active `community_fields` rows in `sort` order (`key` is the meta key; `type` one of `CommunityField::TYPES`). Without a kind, `all($organisation)` is the same as `all()`.

- The organisation module's forms ask it too: `CommunityCategories::registerQuestion()` (community's service provider) adds it to `OrganisationQuestions` — required on Start hosting for a community, on the profile and the super-admins' organisation form. Its save calls `apply()` only when the kind changes.
- `CommunityCategories::all()` lists the kinds and the questions each starts with; `apply($organisation, $key)` adds them (answered questions of the previous kind are hidden, unanswered ones deleted, admins' own kept).
- `DirectoryFields::definition($field)` draws a question for the form engine: `checkboxes` is a `checkbox` with `options` (its value a list), `yesno` a single `checkbox`.
- `DirectoryFields::value($field, $value)` is what is saved: several ticks joined with ", ", a ticked yes/no as "Yes". `MemberDetailsController::formValues()` turns them back for the form.
- `CommunityCategories::hasSchoolRecords()`: school records (and the app's proof questions, `ProofFields::all($organisation)`) only for a school alumni association, or an organisation without a kind.
- An organisation's forms (application, a member's details, school records, *Pay membership* with a donation) are not saved: `CommunityForms::live()` builds them when they are opened, by the slug `{form}-{organisation uid}`, so nothing has to be rebuilt after a change. Only the shared ones are in `form_schemas`.
- `GenderList`: the `gender` question with its usual choices takes them from master data (list `gender`); choices an administrator changed stay as they are.
- Callers with an organisation pass it: the application (`ApplicationForm::schema`, `MembershipApplication::submit`, `MembershipService`), the member's details, the member home, the event registration's membership details (`EventMembershipDetails::fields()` is empty for other kinds). Bulk upload, matching and the directory form still use the app's directory fields.

## Matching

`MemberMatcher::find($organisationId, $data)` returns existing records that match any key of `match_keys`, with the keys each matched on. Values are compared case-insensitively; emails lower-case and phones as digits (`MemberValue`).

## Applications and approval

`MembershipService`:

- `apply($user, $organisation, $data, $proofs)`: checks the directory fields (`DirectoryFields::rulesFor`) and `ProofFields::rules()`, then creates a `Membership` (`applied`), or sends an application on hold back to `applied`. Refused while one is waiting or once approved; after a rejection it creates a new one.
- `matches($membership)`: `MemberMatcher::find()` on the application, flagging records linked to another account.
- `approve($membership, $adminId, ?$linkRecordUid, ?$note)`: links the account to the record (same organisation, not linked to someone else), or creates one from the application (source `registration`, values normalised, meta fields written).
- `hold(...)` / `reject(...)` need a note, which the applicant sees.

What the applicant entered is `$membership->application_data` (an array, as the forms send it), kept without JSON (team rule): name, email and mobile in `applicant_name`, `applicant_email`, `applicant_phone`; the terms they agreed to in `terms_version`, `terms_accepted_at` (UTC); the organisation's own questions in `membership_metas` (directory field id => answer); what they completed at the school in `membership_school_records`. Setting `application_data` replaces every answer; the rows are written when the membership is saved. The admin list searches and sorts by `applicant_name`.

Moves allowed (`Membership::TRANSITIONS`): applied → on hold / approved / rejected; on hold → applied / approved / rejected. Each move adds a `membership_status_histories` row.

Approval status is separate from payment and validity, which come with membership periods (step 3).

## Messages (`Support\CommunityNotifications`)

Each is declared once with foundation's `Support\Messages` and sent when its hook is fired (`Support\Hook`). `iquesters/notifications` sends them; without it nothing is sent.

| Hook (subject; data) | Message, to the member |
|---|---|
| `community.membership.applied` (membership) | `membership.applied` |
| `community.membership.held` (membership; `note`) | `membership.on_hold` |
| `community.membership.rejected` (membership; `note`) | `membership.rejected` |
| `community.membership.approved` (membership; `validity`, in words) | `membership.approved` |
| `community.membership.ordered` (order; `product`, `user`) | `membership.order_placed` |

## Bulk upload

`MemberImportService`:

1. `preview($path, $organisation, $userId)` reads the CSV, maps columns to fields (by id or label), checks each row and sorts it into `valid`, `error`, `duplicate_in_file` or `existing`. The result is cached for 30 minutes under a token, for that user only.
2. `import($token, $userId, 'skip'|'update')` creates the valid rows in one transaction. `existing` rows are skipped, or updated (only cells with a value) when exactly one record matches. The token can be used once.

Web: `community.members.import.index | template | preview | store` (`/community/members/import`). API: see the [CHANGELOG](../../CHANGELOG.md). Both need `ensure.admin` (super-admin); organisation admins come with the tenant policy.

## My communities (apps and the public website)

`GET /api/community/v1/me/memberships` (Bearer token) answers `{member_label, memberships: [...]}`: every organisation the person belongs to or is joining; rejected ones are left out, and a platform admin gets none. Each item:

| Key | What |
|---|---|
| `organisation` | As the public community cards (`PublicOrganisations::card`): `uid`, `name`, `tagline`, `summary`, `place`, `founded_year`, `logo_url`, `cover_url`, `colors`, `url` |
| `status` | `member`, `under_review`, `to_pay`, `payment_checking`, `in_order` (the same words as below, from `Support\MembershipStanding`) |
| `reason` | A line for anything but `member`, e.g. *The organisers are checking your application.* |
| `order_uid` | To pay, being checked, or in another order: the order to open |
| `since` | When they became a member (UTC, ISO 8601) |
| `validity` | A member's, from `Support\MembershipValidity`: `{name, from, until, state, days_left}`. The paid period covering today, else the next one bought, else the last one that ended; `state` `active`, `upcoming`, `expired`, or `no_end` (no period: a free membership, or one the admins added). Dates are calendar days (`2027-12-31`). |
| `next` | A period already bought while this one runs (same shape), else `null` |

Order: one to pay first, then members, then the ones being checked, then ended memberships; by name within each.

## The directory (apps and the public website)

`GET /api/community/v1/me/directory/{organisation uid}?q=&page=` (Bearer token), for the organisation's approved members and super-admins (anyone else: 403). 25 a page, by name. Each item: `{uid, name, school, details: [{label, value}]}`: `school` a line such as *ICSE 2003 · ISC 2005* or `null`, `details` the fields of `directory_public_fields` that have a value; never an email or mobile. `q` finds a name, one of those fields' values or a school year. `meta`: `organisation {uid, name}` and `pagination {total, page, per_page, has_more}`.

Approved members get a **Directory** button on the organisation's public page (`Support\DirectoryButton`, key `directory`). The rules are in `Support\MemberDirectory`, shared with the Directory table.

## Joining from an app

`GET /api/community/v1/me/membership/{organisation uid}` (Bearer token) answers `{organisation, member_label, status, may_apply, reason, paid, price, order_uid, changing, form: {fields, submit_label}, file_fields, values}`.
`status`: `none`, `member`, `under_review` (the admins are checking it; on hold: `may_apply` to send it again), `to_pay` (a paid one waiting for payment; `changing` while it may still change), `payment_checking`, `in_order` (being paid with something else, e.g. an event registration), `rejected` (may apply afresh).
`POST` the same path with the form (multipart when a proof is a file) applies: `{status, order_uid, to_pay, message}`; pay `order_uid` with the payment API. 422 with `errors` by field (`proof__{id}`, `accept_terms`, `donation`…). The website's Membership page and the API both use `Support\MembershipApplication`.

## How the lists show a member

- Member records: `member.summary` in the list, `member.details` opened (the view mode of the form `community-member-record`), from `Support\MemberCard::row()` and `details()`.
- Directory: `directory.summary` and `directory.details`, from `MemberCard::directory()`: the picture or initials, the name, the school years and the public fields only. The API (`me/directory`) has no picture. One member: `GET /community/directory/data/{uid}`.
- How a component is written: user-interface's `docs/record-components.md`.
