# Approved settings profiles

An accountant reviewed how a connection books tax codes and payments. Which settings did they see, and does their
approval still cover the settings as they are today? A profile answers both. It is a named set of settings of one
connection. Each version records the values that were reviewed, who approved them and on which day, and what the
approval relies on. aFina keeps that record and shows when something changed since. It does not judge whether the
values suit the business: that is the reviewer's part.

A profile reads, previews and writes settings through the [versions of accounting settings](settings-history.md). Its
values hide secrets in the same way.

## What a version holds

| Part | What it is |
| --- | --- |
| Settings | Settings of the profile's connection and of its environment, such as the connection's fields, the tax mappings or the rules for who issues invoices. For each setting, the reviewed places (`/mode`, or the whole value) and their values, as the settings history shows them. A connection's own settings default to each field it has. |
| Approver | An accountant who approved it in aFina with their own manager account, or a person the owner names together with the day and the evidence (a letter, an email, a file). The name is personal data and appears on the manager pages only. |
| Scope | The connection, its environment and the account it was connected to. |
| Period | First and last day, in a named time zone. Both are optional. |
| Guidance | The versions of [guidance](guidance.md) the reviewer relied on, as `id@version`. |
| Connector versions | The versions of the connector the values were reviewed for, such as `0.1.*` or `0.1.4, 0.1.5`. Default: the version installed when the draft was made. |
| Exclusions | What the approval does not cover, in the reviewer's words: "Gift cards", "Sales to Austria". |

A version has one of these states:

| State | Means |
| --- | --- |
| `draft` | Being prepared. It can be filled in and approved. |
| `approved` | Approved for its period. It can be activated. |
| `expired` | Approved, and its last day has passed. Read from the period; nothing is stored for it. |
| `superseded` | A later version of the same profile was approved. |
| `withdrawn` | The approval was revoked, or the draft was discarded, with the actor and a reason if one was given. |

Versions are never deleted. Once approved, their values never change. A withdrawn or superseded version still tells
which values were approved until when.

## Bound to the values

On approval each setting is bound to the version of the setting, in the [settings history](settings-history.md), that
holds the approved values. A setting that holds other values at that moment is approved but **not in force**
(`bound_revision` is empty) until the profile is activated.

Afterwards these changes leave a **flag** on the approved version:

| Flag | When |
| --- | --- |
| `settings_changed` | A later version of a bound setting changed one of its reviewed places, whether through aFina, a file, a service or straight in the database. |
| `guidance_changed` | A guidance version it relies on was withdrawn, or a newer version applies to today. |
| `guidance_missing` | No installed package has a guidance version it relies on any more. |
| `scope_changed` | The connection was removed, moved to another environment or uses another account. |
| `connector_version` | The installed connector is not one of the listed versions. |
| `setting_unreadable` | A bound setting cannot be read any more, for example because its package was removed. |

A flag says what changed. It does not say whether the new value is right: ask the reviewer. Flags are recorded every
minute by `afina:settings:activate`, and whenever a profile is read.

**A flag is never removed.** Setting a value back by hand or taking a change back leaves the version flagged. Only a
newly approved version of the profile counts again. Nothing is approved again without a person approving it.

Changes that leave the approval alone:

- a changed place of the same setting that was not reviewed, such as the notes field of a connection when only `/mode`
  was reviewed;
- a new credential: credentials are no setting;
- a hidden value inside a setting, such as a token in a mapping. The reviewer never saw it, so it is no part of the
  review;
- any change of another connection, or of settings another profile covers.

## Activation

```php
use Elcreator\aFina\Profiles\SettingProfiles;

$profiles = app(SettingProfiles::class);
$preview = $profiles->preview($ref);    // what would change, and what stands in the way
// show $preview to a person with afina_manage, then with the token they confirmed:
$profiles->activate($ref, $preview['token'], 'manager:5', 'Same setup as the main shop');
```

The preview shows the differences against the connection, as in the [settings preview](settings-history.md#changing-settings).
It also lists problems:

| Problem | Means |
| --- | --- |
| `not_approved`, `expired`, `not_in_effect` | Only an approved version, inside its period, is activated. |
| `needs_review` | The version is flagged. Draft a new version and have it approved. |
| `needs_value` | A value has to be entered first; see [cloning](#to-another-business). |
| `hidden_value` | A reviewed setting has a hidden value that the connection does not hold. Enter it in the connection form first. |
| `managed_elsewhere`, `invalid` | The settings history refuses a value, for example because a file sets it, or because the connector's check of a mapping refused it. |

Activation writes only the reviewed places. It keeps the other places and the hidden values of the connection. Like any
change, it makes new versions of the settings, and it binds the profile to them. When the values are in force already,
activation only binds them. A stale token is refused.

## To another business

`clone()` makes a draft of a new profile for another connection of the same service. The draft has no approver.

- **Credentials never travel.** Hidden places stay masked, and activation fills them in from the destination's own
  values.
- **Account ids stay behind** when the destination uses another account. Fields that the package fills in after
  connecting (such as the organization) are left out; when the fields of the service are not known, the clone is
  refused. Mapping values are not copied: they name tax codes and accounts of the source account, and a connector's check
  passes values of domains it does not check, so it proves nothing. The draft marks each one `unverified_id`, and
  somebody enters it with `fill()` before the draft can be approved.
- Within the same account (another environment, or a fresh draft of the same connection) the values are copied as they
  are.
- A profile holds settings only. Documents, customers and orders are not part of it.

**Restoring an older configuration** works the same way. Clone the older version into a draft of the same connection,
have it approved and activate it. The older version itself stays as it was.

## Explaining earlier transactions

`coverage($key, $at, $revision)` lists the approvals that covered a setting at a time: approved by then, not yet
withdrawn or superseded, within their period, and bound to a version of the setting with no change of a reviewed place
since, and no other flag found by then. Give the setting version that a transaction used ([`SettingUses::of()`](settings-history.md#the-version-a-transaction-uses))
to ask whether that version was covered. Withdrawn and superseded versions are listed too, with their state today.

## Who may do what

`Admin\ProfileAdmin` checks the permissions:

| Action | Needs |
| --- | --- |
| List, read, preview, coverage | `afina_manage`. The accountant named as reviewer of a version may read that version. |
| Draft, fill, clone, withdraw, activate | `afina_manage` |
| Approve in aFina | `afina_advice_answer`, and being the reviewer the draft names. The account is read from the signed-in manager, never from the arguments. |
| Record an approval given elsewhere | `afina_manage`. It is stored as recorded by the owner. |

A manager cannot name their own account as reviewer. Approving, recording, withdrawing and activating are also recorded as
[decision evidence](decision-evidence.md), linked to the approval before. The log has one line per write (`aFina settings profile`: actor,
action, profile version, change, outcome), never a value or a name.

## Tables

`afina_setting_profiles`, `afina_setting_profile_versions`, `afina_setting_profile_bindings`,
`afina_setting_profile_flags` and `afina_setting_profile_events`. Times are UTC. The migration has a no-op `down()`: an
approval is evidence.

## Limits

- Agents read profiles with `afina.profile.list`. The manager page and the agent tools that change profiles follow;
  until then packages and scripts use `SettingProfiles` through `ProfileAdmin`.
- A package setting whose id names the connection is cloned with the same id. Such a package re-keys it itself.
- Ordinary fields of a connection, such as an address or an id typed in by hand, are copied as they are: only fields the
  package fills in after connecting are known to belong to the account. The reviewer checks the draft.
- A connector that ships a profile with its package is the connector's part (see its documentation).
- Flags are found by comparing versions in the settings history: a write straight to the database is seen at the next
  check, as in the [history](settings-history.md#limits).
