# Settings

Community's settings live in the DB conf (`CommunityConf`, identifier `iquesters/community`), like the other modules. Read them with:

```php
use Iquesters\Community\Enums\Module;
use Iquesters\Foundation\Support\ConfProvider;

ConfProvider::from(Module::COMMUNITY)->organisation_mode;
```

| Setting | Default | Meaning |
|---|---|---|
| `organisation_mode` | `single` | `single`: every record uses one organisation. `multiple`: the admin picks one per upload (and later per record) |
| `default_organisation_uid` | empty | Single mode: the organisation's uid. Empty: the first active organisation |
| `member_label` | `Member` | Wording in the UI (e.g. "Alumnus") |
| `record_label` | `Member record` | Wording in the UI (e.g. "Alumni record") |
| `directory_form` | `community-member-record` | Form schema whose fields are the directory |
| `directory_preset` | `alumni` | `alumni`, `club` or `association`. Used only when the seeder creates the directory form |
| `match_keys` | `email,phone,batch+name` | How records are matched: comma-separated keys; `+` joins fields that must all be equal. A key naming a field the directory doesn't have is ignored |
| `import_max_rows` | `5000` | Most rows in one bulk upload (1–50000) |
| `self_registration` | `true` | Whether people can apply themselves (`/community/apply`, and the dashboard's Apply button). Each organisation can say no for itself: "Can people join as members?" on its profile (`Support\Joining`) |
| `organisation_menu` | `false` | For apps where a community is an organisation (e.g. Shoz). On: **Members**, **Directory**, **Applications** (with its Waiting, On hold, Approved, Rejected, All tabs) and **Membership form** are in the **Organisation** menu, and nobody sees the **Community** menu, super-admins too (they find the same pages under Organisation; `/module/community` still opens for them). Off: the Community menu for its roles, as before (e.g. the alumni app). After changing it run `php artisan community:seed`, or call `OrganisationMenuItems::apply()` |
| `directory_public_fields` | `batch,section` | Fields members see of each other in the directory, besides the name. Email and phone are never shown |
| `member_role` | `member` | Role added on approval (the sign-up role stays). Empty: no role is given |
| `proof_fields` | registration number (text) and a proof file (PDF/JPG/PNG, 5 MB), both optional | Proof asked for when applying. Each entry: `id`, `label`, `kind` (`identifier` or `file`), `required`, and for files `types` (e.g. `pdf,jpg`) and `max_kb` (up to 20480) |

On a live install, add a changed key as one meta row; `community:seed` doesn't overwrite stored settings.
