# School Website — Custom Plugins

Source control for the custom WordPress plugins running the school site
(English-language school, students in Turkey). This repo intentionally
holds only the plugins written for this site — not WordPress core, not
third-party plugins (LiteSpeed Cache, WPForms, Site Kit, etc., which are
managed as normal installs from the WordPress plugin directory), and not
themes, media uploads, or the database (which holds real student data and
must never be committed here).

## Layout

Each folder under `plugins/` maps directly to a folder in
`wp-content/plugins/` on the live site — same name, same contents. To
deploy a change, copy the relevant folder back into `wp-content/plugins/`
on the server (or set up a proper deploy step later; see "Suggested next
steps" below).

| Plugin | What it does |
|---|---|
| `eh-classroom-manager` | **Current/active.** Branches, groups, teacher-to-group assignment, attendance, a unified teacher portal, and a minimal student dashboard. Replaces the four legacy plugins (removed from this repo on the `feature/branches-and-dashboards` branch — see note below). |
| `student-profile-plugin` | Student-facing attendance/homework summary (logged-in student portal). Not modified as part of the classroom-manager work. |
| `eh-student-password-changer-plugin` | Admin tool to reset a student's WordPress password. |
| `audio-recorder-plugin` | Records student audio for homework/practice. |
| `chapter-pictures-plugin` | Displays chapter reference images. |
| `recording-viewer-plugin` | Lets staff review student audio recordings. |
| `student-recording-gallery-plugin` | Student-facing gallery of their own recordings. |
| `insert_plugin` (EH Student List Importer) | Bulk-imports the currently-enrolled roster for a selected branch. |
| `media-scanner` (IE Chapter Media Scanner) | Scans/matches chapter media files. |
| `practice-plugin` | Simple header/shortcode helper. |

## Removed legacy plugins (`feature/branches-and-dashboards`)

`group-manager-plugin`, `ie-StudentToGroupAssignment`, `eh-student-attendance-plugin`,
and `eh-group-attendance-report-plugin` were removed from this repo on the
`feature/branches-and-dashboards` branch — `eh-classroom-manager` fully
replaces all four. Their history is still in git (`git log --diff-filter=D`
if you ever need to look back). **This only removes them from source
control** — deactivate and delete those four folders from
`wp-content/plugins/` on the live site yourself once `eh-classroom-manager`
is confirmed working there, otherwise their old shortcodes could still be
registered alongside the new plugin's.

## Working with this repo

This is source code only — there's no build step (plain PHP/CSS/JS, no
npm/composer dependencies as of this writing). To make a change:

1. Pull the latest.
2. Edit the plugin in question.
3. Commit and push.
4. Copy the updated plugin folder to the live site (manually via your
   hosting file manager/SFTP for now — see below for a lighter-weight
   option going forward).

## Suggested next steps (not done yet, worth considering later)

- **Deploy automation**: right now getting a change from this repo onto
  the live site is a manual copy. A simple GitHub Action that rsyncs
  `plugins/` to the server over SFTP on every push to `main` would remove
  that step - worth doing once you're comfortable with the current
  workflow.
- **Per-plugin changelogs**: several of these plugins already have version
  numbers in their header comments; bumping those on real changes and
  tagging releases in git would make rollbacks easier to reason about.
- **Table prefix / schema docs**: the custom database tables these plugins
  share (`ehGroups`, `ehStudents`, `ehStudentsGroup`, `ehAttendance`,
  `ehGroupTeachers`, `ie_program_day`, etc.) aren't documented anywhere
  outside the code. A short `SCHEMA.md` here would help if anyone else
  ever needs to work on this.

## Security note

If you ever consider making this repo public: double-check first that no
plugin ever gets a hardcoded API key, database credential, or student data
added to it (this was verified clean as of the initial commit). Keep this
private until that's a deliberate, re-checked decision.
