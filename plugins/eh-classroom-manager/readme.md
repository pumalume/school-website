# EH Classroom Manager - Install Guide

One plugin covering branches, groups, attendance, the teacher portal,
student accounts, and now student practice (picture + voice recording),
replacing seven separate plugins that used to do these jobs on their own.

**Plugins this replaces (deactivate these, don't delete yet):**
- EH Group Manager (`group-manager-plugin`)
- Assign Students to Groups (`ie-StudentToGroupAssignment`)
- EH Take Attendance (`eh-student-attendance-plugin`)
- GAR Attendance Plugin (`eh-group-attendance-report-plugin`)
- My Audio Recorder Plugin (`audio-recorder-plugin`)
- Student Recording Gallery (`student-recording-gallery-plugin`)
- Recording Viewer Plugin (`recording-viewer-plugin`)

**Not touched / still separate:** Student Profile Plugin, Student Password
Changer, `chapter-pictures-plugin` (the public listening/picture grid), and
`media-scanner` (the admin tool that scans chapter folders and ingests
picture + audio rows). Those stay exactly as they are - this plugin reads
the tables `media-scanner` fills in, but doesn't replace it.

## Install steps

1. In wp-admin -> Plugins, deactivate the seven plugins listed above. (Deactivating is enough - don't delete them yet, in case you want to roll back.)
2. Upload `eh-classroom-manager.zip` via Plugins -> Add New -> Upload Plugin, then activate it. Activation automatically runs all migrations, which are purely additive - nothing existing is deleted, renamed, or altered:
   - creates `ehGroupTeachers` (which teacher is assigned to which group)
   - adds `groupId`/`takenBy` columns to `ehAttendance`, backfilled from each student's current group
   - creates `ie_arp_audio_recordings` and `ie_student_chapter_completion` **only if they don't already exist** - these tables were already live on the site from the old recording plugins; this just brings their schema into version control without touching existing rows
3. **No page edits needed for existing shortcodes.** They're identical to the old plugins and keep working wherever they're already placed: `[eh_group_manager]`, `[assign_students_to_groups]`, `[take_attendance_plugin]`, `[gar_attendance-report-report]`, `[eh_student_dashboard]`, `[eh_teacher_portal]`.
4. Two admin-only shortcodes for setup: `[eh_teacher_group_assignment]` (assign teachers to groups) and `[eh_branch_manager]` (manage branches). Put each on its own private, admin-restricted page if you haven't already.
5. On the teacher-assignment page, make sure every teacher has at least one group. Until they do, their "Take Attendance" and "Review Recordings" tabs will show "No groups have been assigned to you yet" instead of an empty/full list.
6. As the site admin (an account with the Administrator role), you'll always see every group and branch everywhere, regardless of teacher assignments.
7. Delete the old recording folders' PHP files from the server is **not** required - deactivating them in step 1 is enough, and the audio files already on disk under `wp-content/uploads/.../arp-audio-recordings/` are left exactly where they are and keep working with the new Practice/Review tabs (see "File storage" below).

## What's new in 1.3: Practice, My Recordings, Review Recordings, Season Reset

**For students** (`[eh_student_dashboard]` now has three tabs):
- **Overview** - the existing attendance record and summary, unchanged.
- **Practice** - shows a chapter picture the student hasn't recorded yet, lets them record themselves saying the sentence (up to 12 seconds), and upload it. Re-recording the same picture replaces the old take rather than piling up extra files.
- **My Recordings** - lets a student play back everything they've recorded so far, most recent first.

The dashboard never shows a student their own studentId/user ID anywhere - it's not something they need, so it's simply not in the markup.

**For teachers** (`[eh_teacher_portal]` has a new **Review Recordings** tab):
- A teacher sees only their own assigned groups - not every group in the school. Picking a group shows its chapters, picking a chapter shows which students have recorded it (and lets the teacher play each recording and mark it reviewed/complete).
- Every action re-checks server-side that the requesting teacher actually owns the group and that the student is actually a member of it - the UI scoping is a convenience, not the only thing preventing a teacher from reaching another group's recordings.
- Administrators see this tab too, scoped the same way as a teacher would be if they had every group assigned to them.

**For admins only** (`[eh_teacher_portal]` has a new **Season Reset** tab, hidden from non-admins):
- Deletes recordings in bulk for cleanup between seasons: a single student's recordings for a chapter, a whole group's recordings for a chapter, or every recording for a branch (or the whole school). Each bulk option can be scoped further by branch.
- Deletion removes the database rows **and** the actual audio files on disk - this isn't just clearing a gallery view, the files are genuinely removed, so it's meant for real end-of-season cleanup, not something to click casually.
- Because this is destructive and can't be undone, it requires literally typing `RESET` in a confirmation field before it will run, the same pattern already used by the Student List Importer's replace mode.

## What's new in 1.4: mobile-friendly base styles + Admin tab

**Mobile-friendliness**, applied across both portals (teacher and student)
by fixing the shared base CSS classes both load, not screen-by-screen:
- Every `.eh-btn`/`.eh-btn-small` now meets the ~44px minimum touch-target
  size (Apple/Google's guideline) - previously only the Assign Students
  tab (fixed in 1.1.3) had this.
- Every text input/dropdown is 16px, not 14px, which stops iOS Safari from
  auto-zooming in when a student or teacher taps into it.
- The tab bar (`[eh_teacher_portal]` has up to six tabs now) scrolls
  horizontally on a narrow phone instead of squeezing every tab down to an
  unreadable, hard-to-tap width.
- Smaller controls that are still genuinely secondary (breadcrumb chips,
  the recording delete button, the teacher-chip remove "×") got a modest
  size bump too, without changing their compact look.
- **Not changed on purpose:** the data tables (Group Manager, attendance
  grids, etc.) keep their existing horizontal-scroll-on-mobile pattern
  rather than being redesigned into a stacked/card layout - a bigger
  change than this pass was meant to cover.

**For admins only** (`[eh_teacher_portal]` has a new **Admin** tab, hidden
from non-admins, right next to Season Reset):
- **Import students** - a link straight to the existing Student List
  Importer (still its own separate wp-admin page under Tools; not
  rebuilt here).
- **Add a teacher** - creates a new staff WordPress account (given a
  first name, last name, and email) with the minimum built-in role that
  can be assigned to groups. The generated username and one-time
  temporary password are shown once in the admin's browser - write them
  down or share them with the teacher immediately, they aren't shown
  again or emailed anywhere.
- **Deactivate / Reactivate a teacher** - "removing" a teacher does NOT
  delete their WordPress account. It strips their group assignments (so
  they immediately stop appearing anywhere attendance/rosters/recordings
  are scoped by group) and demotes their account so they can no longer
  access any teacher tool - but their account, and every historical
  record that references them (attendance they took, reviews they wrote),
  is left completely intact. Reactivating restores their prior access
  (group assignments are not restored automatically - re-add them from
  the Teacher - Group Assignment page). Administrators can't be
  deactivated from this screen.

## File storage

Recordings live at
`wp-content/uploads/arp-audio-recordings/{chapter_number}/{studentId}/`,
same convention as the old plugin, so nothing already on disk needs to move.
The one behavior change: the old plugin timestamped every filename, so
re-recording the same picture left the old take behind as an orphaned file
forever. The new upload path always writes to the same deterministic
filename and overwrites in place, matching the database (which also
upserts rather than appending a new row per take). If you notice extra old
timestamped files sitting around from before this update, they're safe to
leave (nothing points at them anymore) or clean up by hand.

## Branch scoping fix included

The old Recording Viewer Plugin was gated only by "is this user an
administrator" with no group or branch filtering at all - any admin account
could see every student's recordings from every branch with no way to
narrow it down. The new Review Recordings tab is scoped to whichever
groups the reviewing teacher (or admin) is actually assigned to, using the
same `get_groups_for_user()` logic the rest of this plugin already relies
on for attendance, and the Season Reset tool adds an explicit branch filter
so a cleanup can be targeted rather than all-or-nothing.

## Security fixes included

- **GAR Attendance Plugin** (fixed in 1.0): its data endpoint had no login
  check at all and was reachable by anyone on the internet - any visitor
  who found the report page URL could pull real student names and
  attendance history. This plugin's attendance-report module requires
  login + staff permission on both the page and the underlying AJAX call,
  and checks that the requesting teacher is actually assigned to the group
  they're asking about.
- **Recording Viewer Plugin** (fixed in 1.3): it built its results table by
  inserting group and student names directly into HTML strings, so a group
  or student name containing HTML/script would have run in whoever viewed
  the page's browser. The new Review Recordings and Practice/My Recordings
  UIs build every element with safe DOM methods (`createElement` +
  `textContent`) instead of raw HTML strings, so this class of bug isn't
  possible in the new code.

## Known limitation, worth knowing about

Attendance is still "row exists = present" (same as the old plugins) -
there's no explicit "absent" or "excused" marker, so this plugin doesn't
change how Student Profile Plugin reads attendance data (it keeps working
unmodified). If down the road you want real present/absent/late/excused
tracking (so you can tell "class didn't happen" from "everyone skipped"),
that's a follow-up that would also touch Student Profile Plugin's
attendance calculation - worth doing as a separate, deliberate change
rather than bundling it in here.

## Rollback

If something looks wrong with attendance/groups: deactivate EH Classroom
Manager and reactivate the four groups/attendance plugins. The
`ehGroupTeachers` table and the two new `ehAttendance` columns are left in
place but harmless to the old plugins, which never look at them.

If something looks wrong specifically with practice/recordings: reactivate
the three retired recording plugins instead. They read/write the same
`ie_arp_audio_recordings` table and the same upload folder, so recordings
made under 1.3 remain visible to them. The one thing that won't carry over
cleanly is `ie_student_chapter_completion` (the "reviewed" marks a teacher
makes in the new Review Recordings tab) - the old plugins never wrote to
that table and won't read it either, so a rollback loses visibility into
which recordings were already reviewed, though no recordings or files are
lost.
