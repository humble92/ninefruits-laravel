# 28. LMS Integration

Menu: **LMS integration > LMS platforms**, **Course links**, **Sync logs** (`Manage LMS platforms, links and synchronization` permission; default: Academic Affairs, besides System Administrator and Registrar). Instructors use the LMS links under **My teaching** and in the section detail, and **Load scores from the LMS** on the grade entry screen. Loading follows the same conditions as grade entry (instructors within the grade entry window, staff within their `Grades` management scope).

Developer details are in the [LMS integration guide](../../../lms-integration-guide.md).

## What goes where

| SIS → LMS | When |
|---|---|
| Section (course creation) + instructors | When the section is **published**, and with `lms:sync` |
| Confirmed registration → enrollment | Immediately on registration, waitlist promotion or staff registration |
| Drop or withdrawal → unenrollment | Immediately |
| Full reconcile | Daily at 02:30 (`lms:reconcile`) |

| LMS → SIS | When |
|---|---|
| Final scores (draft) | When the instructor clicks **Load scores from the LMS** on the grade entry screen. Saving and submitting is done by the instructor |

Finalized grades are not sent to the LMS. Course materials, assignments and quizzes live in the LMS.

## Platforms

**LMS platforms** have the following fields.

- Code, name, driver, base URL.
- Credentials: key/value. Stored encrypted; leaving them empty on edit keeps the stored values.
- Options: key/value. Driver settings.
- Active, synchronize rosters, pull final scores.

| Driver | Credentials | Required options |
|---|---|---|
| **None (records only)** | None | None |
| **Moodle** | `token` (web service token) | None (`category_id` and others are optional) |
| **Open edX** | `client_id`, `client_secret` | `org`, `studio_url` |
| **D2L Brightspace** | `client_id`, `private_key` (RSA private key PEM), optional `key_id` | `course_template_id`, `user_role_id`, `role_instructor`, `role_student` |
| **Blackboard Learn** | `key`, `secret` | None (`data_source_id` recommended) |
| **Canvas LMS** | `token` (administrator access token) | None (`account_id` recommended) |

- **None (records only)**: calls nothing and records what would be sent. Use it to check the flow or for demonstrations before integrating. The `DEMO` platform in the demo data uses it.
- The other drivers call the LMS's REST API directly. Courses are created with the code `{term}-{course}-{section}`. Users are first looked up by their institutional email among existing accounts and created only when none is found.
- What to prepare in each LMS (service account, permissions, issuing tokens) and the full list of options are in section 4 of the [LMS integration guide](../../../lms-integration-guide.md). Role options are written with underscores, like `role_student`.
- **D2L Brightspace** authenticates by signing with a private key. Paste the contents of the PEM file into `private_key` as they are. Even if it ends up on one line, the system restores the line breaks. When registering the app in Brightspace, enter `https://{this system's address}/lms/{platform code}/jwks.json` as the JWKS URL. The address only works once the platform has been saved.
- Turning **Active** on makes section publications and registration changes flow immediately from then on and includes the platform in the nightly reconcile. Try **Synchronize again** with one section on a test instance before turning it on.

## Course links and sync logs

- **Course links**: which section is linked to which platform course (id, URL), status (Pending/Linked/Failed), last synchronization and error. **Synchronize again** pushes the section, instructors and roster again.
- **Sync logs**: result and message per step (course, add and remove member, pull scores, reconcile). Look here for the cause of a failure.
- Commands: `lms:sync {platform} --term={term}` (full push, `--dry-run`), `lms:reconcile` (reconcile).

## Portal

- The platform course link is shown in the course detail for students and instructors and in the instructor's **My teaching** list (linked sections only).
- Grade entry: when **Pull final scores** is on for the platform and the section is linked, the **Load scores from the LMS** button appears. It only fills the score column and does not save.

## Frequently asked questions

- **A student is missing in the LMS.** The student needs an account (user) to be synchronized. Without one, invite them ([chapter 14](14-merge-and-invitations.md)); the next reconcile adds them.
- **A synchronization stays failed.** Read the message in the sync log.
  - `Credential [...] is missing` or `Option [...] is missing`: enter that credential or option.
  - `HTTP 401` or `403`: the token has expired or lacks permissions.
  - After correcting the values, **Synchronize again**.
- **A student's registration was dropped, but they are still in Canvas.** By default Canvas "concludes" the enrollment and keeps the scores. Concluded students drop out of the course roster. To delete the enrollment entirely, use the option `unenroll_task=delete`.
- **We switched platforms.** Create the new platform and turn the old one's Active off. Links are created separately per platform.
