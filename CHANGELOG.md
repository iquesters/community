# Changelog

All notable changes to `iquesters/community` are documented here.
The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [Unreleased]

### Fixed (30 Dec): the directory of an inactive organisation
- **A super-admin working in an inactive organisation sees its directory.** It showed the members of the first active one. With no organisation chosen, its members can be opened too.

### Fixed (30 Dec): bulk upload for an inactive organisation
- **A super-admin can upload members into an inactive organisation**, which they manage as any other since organisation 2.10. Before, it was missing in the upload's list. For everyone else, and for joining, only active ones are offered, as before.

### Changed (30 Dec): Members and the Directory are easier to read
- **Member records**: each person with picture or initials, whether they are on the app as a badge, school years, email and phone (record component `member.summary`). Opened (`member.details`, the view mode of the form): contact details to tap, *At school*, *Answers* and every field that is filled in. *Edit* opens the form as before.
- **Directory**: each member with picture or initials, the school years and the public fields (`directory.summary`); a member can be opened (`directory.details`), with all public fields, or *No school details yet* where the community asks about the school. Never an email or phone. The API is unchanged: it has no pictures.
- **Both lists open in split view.** A member list that was there before changes to it once, when it gets its new rows; a view an admin chooses later stays.
- **`GET /community/directory/data/{uid}`**: one member of the directory, for those who may see the list; anyone else, and someone who is not in the directory, 404.
- The lists read their organisations and pictures in one query each.
- Needs user-interface 2.16. Run `php artisan community:seed`: it gives the lists their components; a row component an admin set stays.

### Changed (28 Dec): messages through hooks
- **Community says what happened with foundation's `Hook` and declares its 5 messages with `Messages`**, instead of calling `iquesters/notifications` itself. People get the same messages as before.
- **Email is marked *Recommended* too** in *Notification settings*, for all of them but *Membership application received*.
- `CommunityNotifications::available()`, `applied()`, `onHold()`, `rejected()`, `approved()` and `orderPlaced()` are gone: the hooks do it.
- Needs foundation 2.9; with `iquesters/notifications`, 1.5.

### Added (24 Dec): the directory for members on the public website and in the apps
- **`GET /api/community/v1/me/directory/{organisation uid}`** (`q`, `page`): an organisation's approved members, for its approved members only: name, school details and the fields of `directory_public_fields`, never an email or mobile.
- **"Directory" on an organisation's public page**, for its approved members.
- **Directory in the Organisation menu** (setting `organisation_menu`), after Members. It follows the organisation chosen at the top; with *All organisations*, the members of every one the person manages.
- The Directory table also opens where `public_pages` is off.
- After updating run `php artisan community:seed`.

### Added (24 Dec): each organisation chooses whether people can join
- **"Can people join as members?"** on the organisation's profile, *Start hosting* and the super-admin's organisation form: yes until its admins say no. No: no "Join as member" button on its public page (website and apps) and no form. An event whose registration includes membership still makes members. Members stay, and those who applied before can still answer or pay.

### Changed (23 Dec): the organisation chosen in the header
- **Membership form and School levels have no list of organisations any more:** they follow the one chosen at the top of the page, and ask to choose one when none is. The older addresses, with the organisation in them, choose it and open the page.
- Needs organisation 2.8.

### Fixed (22 Dec): updating the database
- **The conversion of membership answers can run again after it stopped halfway** (`php artisan migrate`), and so can undoing it: nothing is lost and nothing is there twice. A year or a date that can't be read becomes empty, instead of stopping it.

### Changed (22 Dec): seven more lists are master data
- **Blood group, T-shirt size, year of study, owner or tenant, when someone is free, experience, and mother / father / guardian** take their choices from master data (`Support\AnswerLists`): an admin renames, reorders, adds or hides a choice and every form that asks it follows. Saved answers stay valid, and choices an organisation changed in its Membership form stay its own. Run `php artisan community:seed` once: it writes the lists.

### Added (22 Dec): a new version cuts nothing off
- A member import is finished first.

### Fixed (22 Dec): what a person downloads about themselves
- **Their member record, school history, membership applications and periods are in it** (`person:export`, Download my data). Run the module's seeder after the update.

### Changed (22 Dec): an organisation's forms are built when they are opened
- **No copy of a form is saved for each organisation any more**: the membership application, a member's details, school records and *Pay membership* with a donation are built each time they are opened (`CommunityForms::live()`, user-interface `LiveForms`). A new question, school level, price, or a choice changed in master data shows at once. Their names, addresses and fields are the same.
- Migration `2026_12_22_000010_remove_organisation_form_copies` removes the copies saved before; its `down()` builds and saves them again. The shared forms are still saved by `community:seed`.
- **The gender question takes its choices from master data** (foundation's list `gender`, without *Prefer not to say*), in the directory form and in an organisation's own questions, and the server checks the answer against the same list. Choices an administrator changed on the form stay as they are. Run `php artisan community:seed` once: it moves the saved directory form over.
- Gone, as nothing needs rebuilding: `ApplicationForm::syncOne()`, `ensureDetailsFor()` (now `detailsSlugFor()`), `SchoolForms::syncRecords()`, `CommunityForms::syncPayDonation()` (now `payDonationSlug()`), `CommunityCategories::rebuildForms()`.
- **The application form the apps get has the choices of master data lists filled in** (`GET /api/community/v1/me/membership/{uid}`: country codes, gender), as the website's form does.

### Added (22 Dec): History tab
- **Records open with a History tab** for super-admins and the organisation's admins. After the update, run the module's seeder once: it adds the tab to the tables.

### Changed (22 Dec): 0 = the system (team rule)
- **`created_by` / `updated_by` are a user's id, `0` for the system (a seeder, a job, a visitor not signed in), and empty only when our code forgot to say who**, so a mistake can be found (foundation `Support\Author`). Migration `2026_12_22_000009_community_authors_zero_is_system`: the columns are nullable with no default and no foreign key to users, and the rows that were empty, which meant the system, become 0. A membership or record made by an online payment is the system's.

### Added (22 Dec)
- **Memberships, member records, uploads, questions and school levels are in the activity log**: who approved, held or refused a membership (the system for an online payment), and which details of a record changed, never what they say.
- **A paid membership that couldn't be created is emailed** to the addresses in iquesters/notifications' `alert_emails` (when that module is installed), with the order's number; before, it was only in the log.

### Fixed (22 Dec)
- **A membership paid online, with no admin confirming it, is decided by the system** (`decided_by` empty, `created_by` 0).

### Changed (22 Dec): no JSON in memberships (team rule)
- **An application's answers are columns, metas and rows** (migration `2026_12_22_000001_membership_answers_to_tables`): `memberships.application_data` → `applicant_name`, `applicant_email`, `applicant_phone`, `terms_version`, `terms_accepted_at` (columns), the organisation's own questions in the new `membership_metas`, what they completed at the school in the new `membership_school_records`. Code reads and writes `$membership->application_data` as before (an array); setting it replaces every answer. The admin list searches and sorts by the applicant's name column. Deleting an account empties them all, as before.
- Every membership is converted; `down()` puts the JSON back. Checked on a copy of a database: forward and back gives the same answers (empty answers aside, which were never used).
- **A membership's unpaid order is found through commerce's line notes** (`order_line_metas`, commerce 2.4) instead of a JSON search. With commerce installed it must be 2.4 or later (`conflict` in composer.json).

### Added (21 Dec)
- **Your own gender filled in when joining**, once you have saved it in your profile; until then a tick box under *Gender* saves it (foundation `PersonGender`). Only where the form asks Male / Female / Other; `ask_gender` and `save_gender` can't be used as a question's key. After updating, run `php artisan community:seed`. Needs foundation 2.7.

### Fixed (review, 21 Dec)
- **Approving with an existing record keeps the answers to the organisation's own questions** (`MembershipService::linkRecord()`): they were copied only onto a new record, so on one from a bulk upload the *Answers* section was empty and an answered question could be deleted. What the record has already stays as it is.
- **My communities loads only the person's own unpaid membership orders** (`MembershipPurchase::openLines()`): it read every unpaid one on the platform and looked for theirs afterwards.

### Fixed (review of #21, 19 Dec)
- **Needs user-interface 2.11 and organisation 2.6** (`composer.json`): it uses what those releases add, so an older one is no longer accepted.
- **Rolling the uid move back** also gives the *default organisation* setting its old uid back.

### Fixed (19 Dec)
- **Old links (ULIDs) are converted only while this module's uid migration has run**: not before `migrate`, and not after a rollback, when a redirect to the new uid found nothing (foundation `Uid::acceptLegacyFor()` with the migration's name).

### Added (19 Dec)
- **My communities API**: `GET /api/community/v1/me/memberships` (Bearer token). Every organisation the person belongs to or is joining (rejected ones left out): the organisation as the community cards show it (logo, colours, its page), `status` (`member`, `under_review`, `to_pay`, `payment_checking`, `in_order`), `reason`, `order_uid`, `since` (UTC) and how long a membership is good for: `validity` from its paid periods (the one covering today, else the next one bought, else the last one that ended; `state` `active` / `upcoming` / `expired` / `no_end`, `days_left`) and `next` (a period already bought while one runs). One to pay first, then members, then the ones being checked, then ended ones. Shoz's *My communities* (app and website) shows it.
- **The application form's own email and mobile get the phone box**: the country code in the mobile's box and *Verify* on the applicant's own email and mobile (`MemberPhone::addCodeField($fields, own: true)`; the form-engine keys `codeField` and `verify: "self"`).

### Changed (19 Dec)
- Where a person stands with an organisation is worked out in one place, `Support\MembershipStanding`, for the Membership API and My communities. `MembershipPurchase::openOrders()` lists every organisation they're joining in an order not paid yet.

### Added (18 Dec)
- **A WhatsApp line for each membership message** (approved, application received, on hold, not approved, please pay), e.g. *Your membership of TTV Alumni Association is approved. Welcome!* with the membership page link; *Recommended* for *Membership approved*. Sent only where iquesters/notifications has WhatsApp set up and the organisation switched the message on (its Notification settings); the member's mobile is passed along (their account's, else the one they applied with).

### Added (17 Dec)
- **Bulk upload and School levels in the Organisation menu** (setting `organisation_menu`, e.g. Shoz). *Bulk upload* (member import) is there for every organiser. *School levels* shows only when the organisation worked in (chosen at the top) is a school alumni association, as it is the only kind with school levels: a gate ability `community-school-levels` (`OrganisationMenuItems::SCHOOL_LEVELS`) decides, and the School levels pages refuse other kinds while the Organisation menu is on. Without the setting (the alumni app) nothing changes. Run `community:seed` to add the two menu items. New: `CommunityCategories::isSchool()` and `schoolKinds()`.

### Fixed (16-17 Dec, QA)
- **A membership question never opens with a blank question or an unknown answer type** (saving would then change it): an empty question shows its key in words, an unknown type as *Short answer* (and is logged).


### Fixed (review of #16 and #17, issues #18 and #19)
- **School records are no longer wiped in a community that keeps none.** After a change to a kind other than a school's alumni, saving a member's *At school* section deleted all their records; now it is refused ("This community doesn't keep school records…") and the records stay. The section shows only where the kind keeps them (record flag `school_records`; run `community:seed` to update the Members table).
- **Answers on applications waiting for a decision count as answered**, so their question can only be hidden, not removed; and approving copies the answers to hidden questions too.
- **Choosing the same kind again changes nothing**: questions the admins hid or removed stay so.
- **An application opened again (on hold, or changed before paying) keeps its tick-box and yes/no answers ticked.**
- **After combining two accounts, an approved membership comes first** (`MembershipService::current()`), so a newer waiting or rejected one from the other account can't hide it.
- **Deleting an account removes its school history** (no longer listed in the directory with levels and years), and its proof files once the deletion is saved; one that can't be removed is logged.
- **The app's join API makes an organisation's admins its members first**, as the website does, so they aren't asked to apply.
- **The Membership form page counts answers in one go** (review of #17): `CommunityCategories::answeredCounts()` counts every question with one query and reads the waiting applications once (500 at a time), instead of once for each question. Choosing a kind uses it too.

### Added
- **Setting `organisation_menu`** (off by default): on, organisers find **Members**, **Applications** (its five tabs) and **Membership form** in the **Organisation** menu (needs the organisation module's `OrganisationMenu`), and nobody sees the **Community** menu, super-admins too, for apps where a community is an organisation (e.g. Shoz). Off: the Community menu for its roles, as before (e.g. the alumni app). `community:seed` applies it (`Support\OrganisationMenuItems::apply()`). `CommunitySeeder::MODULE_NAME` and `MEMBER_TABLE` are public.
- **The organisation's own forms ask the kind of community too** (needs the organisation module's `OrganisationQuestions`): *Start hosting* asks a community *What kind of community is it?* (it must answer), and its admins change it on the organisation **profile**; super-admins on the organisation form. Choosing there is the same as on Community → Membership form (`CommunityCategories::apply()`); saving the same kind again changes nothing, so questions the admins hid stay hidden. `community:seed` rebuilds the organisation's forms.
- **Membership form for any kind of community** (Community → *Membership form*, org-admins): an organisation chooses what kind of community it is (school alumni association, college or university alumni, club, sports or fitness group, residents' association or housing society, professional body, NGO or volunteer group, religious or cultural group, hobby group, workplace community, students' club, parents' association, something else; `Support\CommunityCategories`). Its usual questions are added to the organisation's form; admins change, hide or remove them and **add their own** from the page: short or long answer, number, date, email, phone, link, drop-down, buttons, several tick boxes or one yes/no tick box, with choices, a line under it and *must answer*. A question people answered can't be removed (hide it; the answers stay); choosing another kind later keeps answered questions, hidden. The application form (website and apps), the member's own details form and the event registration's membership details follow at once. **Only a school alumni association asks what people completed at the school**, and the app's proof questions (a school's by default). The answers are member record metas; Applications and Member records show them in an *Answers* section. Organisations that don't choose keep the app's directory form and school records, as before (nothing changes for them). New table `community_fields` (migration `2026_12_12_000001`, adds only), organisation meta `community_category`, forms `community-category`, `community-field-add`, `community-field`, generic table `community-fields`. `DirectoryFields::all()`, `find()`, `ProofFields::all()`, `rules()` and `attributes()` take the organisation. Run `php artisan community:seed` (the menu item, forms, table and record sections).

### Fixed
- **"Class left after" shows only for *Left before finishing***: in each school record of the membership form the field has `showWhen: level = left` (the apps and the website hide it otherwise). It is not made required, because the admin form renderer ignores conditions inside lists. The service still refuses *Left before finishing* without a class. Run `php artisan community:seed` after deploying, so each organisation's copy of the form is rebuilt.
- **The Join form shows the mobile the way the country writes it** (98000 00001), like Register, Donate and Settings: `MemberPhone::split()` uses foundation's `Phone::split()`. Only the prefill changes; numbers are still stored as +919800000001.

### Changed
- **Membership, member record, school record, period and proof uids are UUIDv7.** New rows get a UUIDv7 (`Uid::make()`, needs foundation with `Support\Uid`). The migration `2026_12_09_000002_…_uids_to_uuid7` converts the rows there are: each old ULID becomes its UUIDv7 by a fixed rule (the same 128 bits with the version and variant set, so the time order is kept) and is kept in a new `legacy_uid` column; `uid` becomes 36 characters wide. Nothing is deleted and it can run again. Old links and API calls with ULIDs keep working: the routes take both (`Uid::PATTERN`) and foundation's `ConvertLegacyUids` sends a page to its new address (301) or converts the call in place. The setting `default_organisation_uid` is converted with them. A member import's preview token is a UUIDv7 too. Proof files keep their folders (paths are not changed).
- **The donation on the membership form stands out**: its section ("Support {organisation}") is marked `highlight`, drawn as a tinted panel with a heart (user-interface, the apps).
- **The membership form marks *What you completed at this school* as required** (`required: true` on the `school_records` list, which the service already refused empty) and names each row *School record*, so the apps keep Send off until a row is added and the error isn't a surprise. The admin's school-records form still allows none.

### Added
- Deleting or merging accounts (foundation `AccountLifecycle`, `Support\AccountData`): a deleted account's member records and membership periods stay as "Deleted user" (no email, mobile or directory details), its application answers and proof files are removed, statuses and amounts stay; merging moves member records, memberships and periods (both kept, and said, where both accounts were members of one organisation).
- **Setting `public_pages`** (on by default): off, Membership (apply, follow, pay, own details) and the directory go to the public site (foundation `public_site_url`) at the same path; applications, members and proofs stay. *Join* buttons and the links in emails point to the public site. Needs foundation 2.6.
- **Join from the apps** (`/api/community/v1/me/membership/{organisation uid}`, Bearer token): `GET` where the person stands (`status`: none, member, under_review, to_pay, payment_checking, in_order, rejected), whether they may send the form (`may_apply`, `reason`), the website's application form (form schema) with its prefill, a paid membership's `price` and order, and the proofs asked as files (`file_fields`); `POST` applies (a paid membership: and its order to pay), or changes a paid one before going on to pay. The Membership page and the API share `Support\MembershipApplication` (prefill, checks, application and order).

### Changed
- **The membership form prefills the mobile only when it is the person's own**: verified (they signed in with it by code) or saved by them in Settings (foundation `PersonPhone`); a number an admin typed is left for them to type. An application on hold still shows its own number. Needs foundation 2.5.

## [1.5.2] – 2026-12-02

### Fixed
- **Every column header sorts**, by what the column shows (a status by its status, an amount by the amount, a date by the date), not only a few; **Shift-click sorts by several columns** (`?sort=status_label,-created_at`). Columns worked out per row (At school) no longer show a sort arrow that did nothing. Directory (Name and each public field), Applications (Account, Organisation) and Member records (Phone, On the app) sort too.

## [1.5.1] – 2026-12-01

### Fixed
- **Name is prefilled only when it's a real name**: an account made with a sign-in code gets a name guessed from its email (`pritam@…` → *Pritam*) or phone (*User 0001*); the membership application form now leaves *Name* empty for such an account, so the person types their real name (a name they typed, or from Google, is still filled in). Needs foundation 2.4 (`PersonName`).
- **The membership form's total follows every tap on a donation amount, on phones too**, and is worked out again when coming back to the page (the phone's back button).

## [1.5.0] – 2026-12-01

### Changed
- **Dates and times shown the way each viewer wants** (their time zone, date format and clock; foundation `LocalTime`): Applied on, the application history, member since, the applications and member records lists. Needs foundation 2.3. Stored times stay UTC; dates on their own (no time of day) are shown in the person's date format.

## [1.4.1] – 2026-11-30

### Fixed
- **Paying the membership on its own refuses a donation the organisation doesn't take with it** ("Donations are not taken with the membership."); since 1.4.0 such an amount was silently dropped.

### Changed (paid membership: one form, approved by its payment)
- **When the membership has a price** (commerce product > ₹0, payment installed): the application form also shows the membership (name, validity, price), the donation (its message and amount buttons, as on events) and a live **Total**; *Continue to payment* saves the application and its order (ref_type `membership`) and opens the pay page.
- **Paying approves it**: the order's membership line says "together", so verifying the payment makes them a member; an admin **can't approve before** (*Waiting for payment (MEM-0001): the membership is approved automatically once the payment is verified.*). Applications lists show *Waiting for payment* / *Payment being checked*. Membership orders made before (their lines said "separate") are approved by their payment too.
- **The person sees where it stands**: *Waiting for your payment* (Pay now, **Change membership**) or *Payment being checked*, not "waiting for a decision". *Change membership* (also on the pay page) opens the form filled in, until they continue to payment: the same application and the same order, with the new donation.
- **Free membership, or no payment module**: as before (the application waits for an admin).
- **Email and mobile are required** on the application and *Edit my details* (bulk uploads unchanged). **The Terms and Privacy links sit under the "I agree" checkbox**, not above the form.
- **Paying the membership on its own** (members' *Pay membership* card): the donation has the organisation's amount buttons too (form `community-membership-pay-donation-{uid}`).

### Changed (mobile numbers)
- **The membership forms' mobile has a country code** (the application and a member's *Edit my details*): every country's code (India first) beside the number, which is checked for that country, as on event registration (foundation's `MobileNumber`). Kept as `+919800000001`; the forms show it back split. Bulk uploads are unchanged (their cells carry the whole number). `MemberPhone`. Requires foundation `^2.2`.

### Added (the organisation's public page)
- **The membership button on the organisation's public page** (organisation `PublicPage`, when installed), for whoever is looking: *Join as member* (not signed in: sign in or sign up, then straight to the membership form with this organisation chosen); *Membership under review* for an application waiting for the admins, or a membership waiting in an order (e.g. an event registration with membership: unpaid → to the pay page, or its payment being checked); *You're a member* for members. `JoinButton::for()`.

### Changed (year of passing)
- **The year someone passed out or left runs from the organisation's earliest year of passing to this year**: no future years, none before it. On the membership application, the event's membership details and bulk uploads; the form fields show the same limits. `SchoolLevels::yearRange()`, `firstYear()`.
- **"Earliest year of passing"** is set on *Community → School levels* (section *Years of passing*; organisation meta `community_first_passing_year`; empty: from 1900). It is only used to check years and is not shown anywhere public. It is deliberately **not** the profile's public *Founded (year)*: an alumni association may be founded long after its school (the association in 2026, the school in 1962).

### Added (membership emails, with iquesters/notifications)
- **Membership: please pay**: buying the membership on its own (Membership page) emails the order number, the amount and the pay link. Going back to an unpaid order sends nothing again.
- **Application received**: when someone applies, or sends their application again after being asked for more.
- **More details needed**: when an admin puts the application on hold, with the admin's note and a link to update it.
- **Not approved**: when an admin rejects the application, with the reason.
- With the existing *Membership approved* and the payment module's emails (details received, confirmed, not accepted), every step of the membership now sends an email. Each is a template the organisation can reword or switch off.

## [1.2.0] - 2026-11-27

### Added (emails, with iquesters/notifications)
- **The member gets an email when their membership is approved** (by an admin, by a payment, or by matching the school's records), with its validity when paid. Declared by `CommunityNotifications`, sent by the notifications module (templates editable per organisation). Organisation admins' automatic memberships send nothing. Without that module nothing is sent (`suggest`).

### Fixed (dashboard card)
- **"Join another organisation" only when there is one**: in multiple-organisation mode the card offered *Apply for membership* even to a member of the only organisation. It now shows only while there is an active organisation they haven't joined or applied to.

### Added (dashboard card)
- **How long the membership lasts**: under *You're a member*, the paid period, e.g. *Membership 2027: 1 Jan 2027 – 31 Dec 2027* (the current one, else the latest; *(ended)* once past).

### Fixed
- **Requires `iquesters/organisation` ^2.2**: the Membership page uses `OrganisationContext::cameFrom()` (new in organisation 2.2); with ^2.0 an older organisation could be installed and the page would fail.

## [1.1.0] – 2026-11-27

_Also covers 1.0.0 and 1.0.1, which were tagged without their own heading._

### Changed (event registration)
- **The membership details carry a line in words** (`member_details.summary`, e.g. *ISC 2005*, *Left after Class 8, 2001*), so the payment and registration pages can show them without knowing them.
- **A membership being paid shows instead of "Apply"**: when someone's membership is in an order that isn't paid yet (e.g. they registered for an event with it, or are a guest whose email is on it), the dashboard card and the Membership page say *Membership 2027 is in your order ORD-0001: waiting for your payment* (or *being checked*, *not accepted*) with *Pay now* / *See payment*, and offer no application meanwhile (in multiple-organisation mode too). Once paid, the membership itself shows. `MembershipPurchase::inOpenOrder()`.
- **The membership donation follows the donation product's limits** (its minimum, else ₹1; its maximum): checked on the server, and the card says *A donation is optional: ₹50 or more*.
- **Plainer labels for a member's details**: *Studied up to* (was *Completed at {organisation}*), *Year of passing* (was *Year*), *Left after class* (was *Class left after*).

### Added (a donation with the membership)
- **Paying the membership on its own** offers an optional donation (form `community-membership-pay-donation`) when the organisation's donation is set to *Offer with every paid order*; it's added to the same order.

### Added (event registration)
- **What an event asks of a member** (`EventMembershipDetails`, bound when the event module is installed): the member label (conf `member_label`, e.g. Alumnus), what they completed at the school (the organisation's levels or *Left before finishing* with the class) and the year, checked like an application and prefilled from the member's record. Given with a paid membership, it reaches their member record. Test: `OrderMembershipsTest`.

### Added (the organisation they came through)
- **The membership page has the organisation chosen** when the person came through its public page or one of its public events (e.g. signed up from an event link): no "which organisation?" step. Test: `MultipleOrganisationsTest`.

### Added (paid memberships; with iquesters/commerce 2.x and iquesters/payment)
- **Membership periods** (`membership_periods`): when a commerce order is paid (`OrderPaid`), each membership line becomes a period (e.g. 1 Jan – 31 Dec 2027) with its order reference and amount.
  - **The person has an account** (the line's user, else an account with that *verified* email): their membership. With approval **together** (the event's setting) an open or new application is approved on payment, linking the school's record when exactly one unlinked record has their email ; off, it waits in Applications. A member stays a member.
  - **No account** (e.g. an alumnus guest at the meet): the school's record with that email or phone, else a new record (source `event_registration`). When they sign up and verify that email they become a member automatically (as for uploaded records) and the period is theirs.
  - Errors are logged and never block a payment.
  - Setting **`approve_paid_memberships`** (default on): paying approves the application; off: it waits in Applications. An order line may say otherwise (meta `approval`), e.g. buying the membership alone always waits for an admin.
- **Pay the membership on its own** (Membership page): the organisation's membership product on sale now (made by a paid event, or in commerce) → an order (`MEM-0001`) → the pay page. Shown to members (renewal) and applicants; paying doesn't decide an application. Form schema `community-membership-pay`.
- **Gender** (Male / Female / Other) in the directory: in the presets, and added once to an existing directory form by `community:seed` (after phone; admins may move or remove it). Paid registrations fill it in.
- commerce is optional (`suggest`); without it nothing of this shows.

### Fixed (staging)
- **Membership page crashed (500) in multiple-organisation mode** before a school was chosen: the organisation choice form inherited the page's `$formData` (an array) through `@include`. It now gets its own empty data. Test: `MultipleOrganisationsTest`.

### Fixed (test round 3)
- **Super-admins see the Directory** of any organisation (read-only: the one chosen with `?organisation=`, the header switcher's, else the first). They still have no Membership. `community:seed` gives them `view-member-directory`.
- **Member records were empty for organisation admins** ("You do not have permission"): the table read foundation's generic entity API, which is super-admin only. It now reads `GET /community/members/data` (limited to the organisations managed, or the one worked in), and **Add member** / **Edit** save through `POST /community/members` and `PUT /community/members/{uid}`. New columns **At school** and **On the app**; search also matches a field value or a school year. Existing installs: `community:seed` sets the table's `data_url` and the directory form's endpoints (admins' columns and fields stay).

### Added
- **Members straight from the school's records:** when someone signs in (or verifies their email) with a **verified** email or phone matching exactly **one** record of an organisation that isn't linked to anyone, the account is linked to it and the membership is **approved** ("Matched the school's records"), with the member role. Several matches, a name match or an unverified email/phone: they apply as before. Setting `auto_approve_matches` (default on).

### Fixed (test round 2)
- **School levels and Edit school records saved to a wrong address** (`PUT /community/school-levels`): the pages now give their forms the record's uid. Both open **read-only** with **Edit**.
- **Members edit their own details:** Membership → **Edit my details** (the directory fields and what they completed at the school, with their school's levels; form `community-member-details-{organisation uid}`). Saved straight away and noted in the membership history. A member without school records (e.g. an org-admin made a member automatically) sees **Complete your details**.
- **Members → Member records**, with a one-line description on Member records, Directory and Applications.
- **Directory** opens its table directly (highlighted in the sidebar); someone who isn't a member yet gets an empty list instead of an error.
- **Bulk upload preview:** **Upload another file** (was "Start again") sits beside **Import** in the form's button row.

### Added (school records: Class 10 and Class 12 batches)
- **What a member completed at the school** is a list of **school records** (new table `member_school_records`: member record, level, year, class left, stream), not one "batch". A person can have an ICSE (Class 10) **and** an ISC (Class 12) batch at the same school, one at each of two schools (a membership in each), or have **left earlier** ("Left before finishing": the class they left after, and the year).
- **Levels per school** (Community → **School levels**, new sidebar item for admins): short code, name, class and first year, e.g. ICSE (Class 10) and ISC (Class 12) from 2005. Default levels in the new setting `school_levels`. A level members already have records of can't be removed.
- **Checks:** a year from 1900 to next year; not before the level's first year (no ISC before 2005); the higher class after the lower one (ISC after ICSE); "left" needs the class (1–12); each level once.
- **Application form:** "What you completed at this school" (a list: Completed, Year, Class left after, Stream), at least one row. Each organisation has its own copy of the form with its levels (`community-membership-application-{organisation uid}`, rebuilt by `community:seed` and when the levels are saved).
- **Bulk upload:** new columns **Level** (code or name; empty: the first level), **Year**, **Class left**, **Stream** (in the template). An older **Batch** column is read as the first level's year. The preview has a **School** column.
- **Matching** key `school` (default match keys `email,phone,school+name`; `batch` in saved settings means `school`): the same name and a school record of the same level and year, or of the other exam level within 3 years. So the **ICSE register and the ISC register merge into one record** (choose "Update their record" on import).
- **Directory:** a new **At school** column ("ICSE 2003 · ISC 2005 (Science)", "Left after Class 8, 1998"); search by a year; filter `?level=isc&year=2010`. `directory_public_fields` defaults to `section`.
- **Members:** the record shows **At school** with **Edit school records** (form `community-member-school-records-{organisation uid}`). Approving an application creates the record's school records, or adds the levels a linked record doesn't have yet.
- **Applications:** an **At school** column instead of Batch; match suggestions show the school years.
- **Existing data is kept:** the migration copies each record's `batch` into an ICSE school record and removes Batch from the directory form (the batch values stay in the metas).

### Changed (test round 1)
- **Default organisation name:** single mode's seeder creates it as the new setting `default_organisation_name` (default `iq-test-org`), not after `APP_NAME`.
- **Organisation admins come from the organisation module only** (per-organisation org-admin role). The fallback "global `admin` role + member of it" is gone. Approving a membership adds the person as a **member** of that organisation, never as its admin, and keeps a role they already have there.
- **The application asks to agree to the organisation's Terms and Privacy policy** (required checkbox; the page links that organisation's pages, else the platform's). The version agreed to and the time are kept with the application (`application_data._terms`).

### Fixed
- **Membership and Apply pages use the full content width** like every other page, instead of a narrow centred column with an empty gap beside the sidebar.

### Changed (admins and members)
- **Organisation admins are members of their organisations** without applying: an approved membership (history note "Organisation admin"), a member record from their account (source `admin`) and the `member` role. Created when they open community (dashboard card, Membership, Directory) and by **`community:sync-admins`** for existing admins. They pay membership fees like other members.
- **Super-admins aren't members:** no Membership card on the dashboard, no Membership / Directory items (the seeder takes `use-community` and `view-member-directory` from the super-admin role), and `/community/membership` opens Community's dashboard. They still manage every organisation's members.

### Changed (every form is a form schema)
- **Bulk upload** uses the `community-member-import` form schema (organisation, CSV file) → JSON → the preview has its own address (`/community/members/import/{token}`) with the `community-member-import-confirm` form schema; a plain form post still works.
- **Membership's organisation choice** (multiple organisations) uses `community-organisation-choice`.
- **Directory** is a generic table (`community-directory-table`, rows from `/community/directory/data`): approved members of the viewer's organisation, name and public fields; the table's search matches the name or a public field (e.g. the batch). `/community/directory` opens it (non-members go to Membership).
- Application and Proof sections in the application form.

### Changed (member pages)
- **Membership, for a member,** shows only their membership: the organisation (with a link to its profile), member since, and the details on record. The directory left this page.
- **Directory** (`/community/directory`, new sidebar item, permission `view-member-directory` for the `member` role and admins): approved members of their organisation as cards, searchable by name and filtered by a public field. Non-members are sent to Membership.

### Changed (Applications on the generic table)
- **Community → Applications is the generic table** (`community-application-table`, table and split modes, search, sort, paging, list URLs), with tabs Waiting / On hold / Approved / Rejected / All (`?status=`).
- Rows come from **`GET /community/applications/data`** (user-interface's table `data_url`), limited to the organisations the admin manages (and to the one worked in, if chosen); a record from `/community/applications/data/{uid}`.
- **The record shows as sections:** the application (application form, view mode), the proof files (open in the browser), the decision form while the application is open, and the history. Saving a decision reloads the record in place and refreshes the list.
- The decision answers JSON without a redirect; the form engine shows the toast.
- `/community/applications` and `/community/applications/{uid}` redirect to the table (and the open record). The old pages are gone.
- Needs user-interface's `data_url` and record sections.

### Changed (application review page)
- **The application** shows as the application form in view mode (form schema), like other records.
- **The decision is a form schema** (`community-application-decision`, rebuilt by `community:seed`): "Matching records" (radio; options from `GET /community/applications/{uid}/matches`, one clear match preselected), Approve / Hold / Reject, and the note. Errors show under the fields (e.g. a missing note for hold or reject); the outcome is a toast after the redirect.
- **Proof files open in the browser** (images as thumbnails; PDFs in a new tab); `?download=1` downloads.
- Needs user-interface's `{uid}` support in `optionsFrom.url`.

### Changed (one Membership page, application form on a form schema)
- **One page:** `/community/membership` is where people apply, follow their application and, once approved, find their member home. `/community/apply` redirects there.
- **The application form is a form schema** (`community-membership-application`), drawn by user-interface's form engine like the rest of the app: the directory fields, then the proof fields (`proof__{id}`; files upload as multipart). `community:seed` rebuilds it from the directory form and `proof_fields`, so change those, not this form.
- It posts to `POST /community/membership`: JSON for the form engine (errors under each field, `redirect_url` on success), a redirect for a plain form post.

### Added (roles and access)
- **Organisation context** (organisation module's header switcher): the apply page, the approval queue and the bulk upload default to the organisation the user works in; the queue then lists only that organisation's applications.
- **Who sees what:** the Community module is shown to `super-admin`, `admin`, `user` and `member`.
  - **Membership** (`/community/membership`, permission `use-community`): apply and follow the application; once approved, the **member's home**: their membership and the **member directory** (approved members of their organisation; name plus `directory_public_fields`, default batch and section; searchable; email and phone stay private).
  - **Members, Applications, Bulk upload** (permission `manage-community`): super-admins and **organisation admins**, each limited to the organisations they manage: queue, decisions, matching, uploads and proof downloads. Another organisation's application answers 404.
- **Organisation admins** (`CommunityAccess`): Track B's `TenantAuthorization` (explicit `organisation_role_assignments`) when that table exists; until then, a user with the `admin` role manages the organisations they belong to (logged once as a warning).
- Admin pages use the new `ensure.community.manager` middleware instead of `ensure.admin` (super-admin only since Track B).
- **Community's Dashboard:** admins see counts (waiting applications, members) and their pages; everyone sees their membership card.
- Settings: `directory_public_fields`.
- **Approval adds the user to the organisation** (`model_has_organisations`), so members can open its profile (organisation module).
- Organisation admins are decided by the organisation module's `OrganisationAccess` when it is installed, so both modules agree; super-admins always reach the admin pages, even before any organisation exists.

### Added (step 2: registration and approval)
- **Apply** (`/community/apply`, any signed-in user): the directory fields (same rules as bulk upload) plus proof: identifiers (e.g. registration number) and files. In multiple-organisation mode the person picks the organisation first. The page then shows the application's status, the administrator's note, and the form again when it is on hold or was rejected.
- **Approval queue** (Community → Applications, `ensure.admin`): navigation tabs Waiting (applied and on hold) / On hold / Approved / Rejected / All (managed in Admin → Navigation); each application with its data, proof and **matching records** (by the match keys), and:
  - **Approve**, linking the account to a matching record (the school's data stays as it is), or creating a record from the application (source `registration`);
  - **Hold** with a note: the applicant updates the application and sends it again;
  - **Reject** with a note; the person can apply again with a new application.
  - A record already linked to another account can't be chosen.
- **Statuses** `applied`, `on_hold`, `approved`, `rejected`, with allowed moves only; every change is kept (who, when, note). Payment comes after approval, in a later step.
- Tables `memberships` (one per person per organisation), `membership_status_histories`, `application_proofs`; models `Membership`, `MembershipStatusHistory`, `ApplicationProof`; `MembershipService`.
- **Proof files are private:** stored on the `local` disk under `community/proofs/{membership}`, downloaded only by the applicant or a super-admin (`/community/proofs/{uid}`; anyone else gets 404).
- **Approval makes the user a member:** the role in `member_role` (default `member`, created by `community:seed`) is added; the sign-up role (e.g. `user`) stays.
- **"Apply for membership" on the dashboard:** a Membership card (registered as a `dashboard-cards` service; user-management's dashboard shows them) while the community module is on: Apply, or where the application is (waiting, update it, see why), or "You're a member". In single-organisation mode it disappears from Apply once there is a membership, until a rejection.
- Settings: `self_registration` (default on), `member_role` (default `member`) and `proof_fields` (registration number, and a PDF/JPG/PNG up to 5 MB, both optional by default).
- Directory validation rules moved to `DirectoryFields::rulesFor()`, shared by bulk upload and applications.

### Added (step 1: directory and bulk upload)
- **Member directory:** `member_records` (one row per person, with or without a login: organisation, optional user, name, email, phone, source, status) and `member_record_metas` for the app's own fields. Models `MemberRecord` and `MemberRecordMeta`.
- **Configurable directory fields:** the fields come from the directory form schema (`community-member-record`). The seeder creates it once from a preset (`alumni`: batch, section, roll number, house; `club`; `association`); after that admins edit it in the form builder. The same fields drive the form, the bulk upload columns, validation and matching.
- **Bulk upload** (Community → Bulk upload; `ensure.admin`):
  - upload a CSV (comma or semicolon, Excel's UTF-8 BOM is fine), columns named by label or id in any order;
  - a preview first: every row checked (required, email, numbers and their range, options, length), duplicates inside the file, and matches with existing records;
  - then import: valid rows are created (source `bulk_upload`); existing ones are skipped, or updated when exactly one record matches; rows with errors are left out;
  - a template download with the directory's columns.
- **Matching** (`MemberMatcher`) by the conf's match keys (`email,phone,batch+name`). Emails are compared lower-case, phones as digits.
- **One or many organisations** (`organisation_mode`): single uses the configured organisation (or the first active one); multiple asks for one per upload.
- **API v1** (`/api/community/v1`, `auth:sanctum` + `ensure.admin`): `GET directory/fields`, `POST member-records/import/preview`, `POST member-records/import/{token}`. Responses use foundation's `ApiResponse` envelope (data in `response_schema.data`).
- **Settings** in the DB conf: `organisation_mode`, `default_organisation_uid`, `member_label`, `record_label`, `directory_form`, `directory_preset`, `match_keys`, `import_max_rows`.
- Sidebar: **Members** (the directory table, with "Add member") and **Bulk upload**.
- **Every record has an organisation.** Foundation's entity API scopes tables with an `organisation_id` column (organisation's new scope resolver), and hides rows without one. So:
  - the directory form starts with an **Organisation** select (`GET /api/community/v1/organisations`: the default organisation in single mode, every active one in multiple mode); `community:seed` adds it to a form seeded earlier;
  - a bulk upload refuses to run when there is no organisation ("Create an organisation first"); the upload page then shows a notice with a **Create organisation** button instead of the form, and the form's select has one option explaining why;
  - single mode: `community:seed` creates a default organisation (named after the app) when none exists, so a new install works straight away;
  - `organisation_id` and `user_id` are never directory fields or upload columns.
- Requires the organisation module's entity scope resolver (organisation `[Unreleased]`).

### Fixed
- "Source is required" when adding a member through the form: `community:seed` marks the columns the database fills (`source`, `status`, audit columns) as not required on the `member_records` entity.

### Known limitations
- Records added through the directory form (entity API) save email and phone as typed (uploads normalise them). Fixed when registration and approval (step 2) add the record service.
- Meta fields (batch…) aren't table columns yet; the members list with directory filters is step 5.
- Excel files (`.xlsx`) aren't read yet: save as "CSV UTF-8".
