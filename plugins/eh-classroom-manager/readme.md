# EH Classroom Manager - Install Guide

Replaces four separate plugins with one, and adds teacher-to-group
assignment so "Take Attendance" only shows a teacher their own groups.

**Plugins this replaces (deactivate these, don't delete yet):**
- EH Group Manager (`group-manager-plugin`)
- Assign Students to Groups (`ie-StudentToGroupAssignment`)
- EH Take Attendance (`eh-student-attendance-plugin`)
- GAR Attendance Plugin (`eh-group-attendance-report-plugin`)

**Not touched / still needed as-is:** Student Profile Plugin, Student
Password Changer, and everything homework/recording related.

## Install steps

1. In wp-admin -> Plugins, deactivate the four plugins listed above. (Deactivating is enough - don't delete them yet, in case you want to roll back.)
2. Upload `eh-classroom-manager.zip` via Plugins -> Add New -> Upload Plugin, then activate it. Activation automatically:
   - creates a new `ehGroupTeachers` table (which teacher is assigned to which group)
   - adds two new columns to your existing `ehAttendance` table (`groupId`, `takenBy`) so each attendance record now knows which group and which teacher it belongs to
   - backfills those new columns on your existing attendance history using each student's current group (nothing is deleted or renamed - this is purely additive)
3. **No page edits needed.** The shortcodes are identical to the old plugins: `[eh_group_manager]`, `[assign_students_to_groups]`, `[take_attendance_plugin]`, `[gar_attendance-report-report]` all keep working on whatever pages already have them.
4. One new shortcode to place somewhere admin-only: `[eh_teacher_group_assignment]`. This is the new "who teaches which group" screen. A simple approach: create a private page (e.g. `/admin-teacher-assignment/`) with just that shortcode, restricted to yourself.
5. On that new page, assign each teacher account to their group(s). Until a teacher has at least one group assigned, their "Take Attendance" page will show "No groups have been assigned to you yet" instead of an empty/full list.
6. As the site admin (an account with the Administrator role), you'll always see every group everywhere, regardless of teacher assignments - so you can still take attendance or pull reports for any group yourself.

## What changed for teachers day-to-day

- **Take Attendance**: the group dropdown now only lists groups that teacher is assigned to (previously it showed every group in the school to every teacher).
- **Attendance Report**: same scoping - a teacher sees reports for their own groups only.
- Everything else (checkbox list, "Mark All Present", submit button, the report grid) looks and works the same as before.

## Security fix included

The old GAR Attendance Plugin's data endpoint had no login check at all and
was reachable by anyone on the internet, logged in or not - so any visitor
who found the report page URL could pull real student names and attendance
history for any group. This plugin's attendance-report module requires
login + staff permission on both the page and the underlying AJAX call, and
also checks that a teacher is actually assigned to the group they're
requesting (not just that *some* group_id was supplied).

## Known limitation, worth knowing about

Attendance is still "row exists = present" (same as the old plugins) - there's
no explicit "absent" or "excused" marker, so this plugin doesn't change how
Student Profile Plugin reads attendance data (it keeps working unmodified).
If down the road you want real present/absent/late/excused tracking (so you
can tell "class didn't happen" from "everyone skipped"), that's a follow-up
that would also touch Student Profile Plugin's attendance calculation -
worth doing as a separate, deliberate change rather than bundling it in here.

## Rollback

If something looks wrong: deactivate EH Classroom Manager and reactivate the
four original plugins. The new `ehGroupTeachers` table and the two new
`ehAttendance` columns are left in place but harmless to the old plugins,
which never look at them.
