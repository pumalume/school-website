# Student Profile Plugin - Installation Guide

## File Structure

```
wp-content/plugins/student-profile-plugin/
├── student-profile-plugin.php
├── class-spp-shortcode.php
├── class-spp-attendance.php
├── class-spp-homework.php
└── README.md (this file)
```

## Requirements

- WordPress with WP User Registration plugin installed
- User ID must match Student ID in `ehStudents` table
- Required database tables:
  - `ehStudents` (studentId, firstName, lastName)
  - `ehStudentsGroup` (studentId, groupId)
  - `ehGroups` (groupId, groupName)
  - `ehAttendance` (studentId, attendanceDate)
  - `wp_student_chapter_completion` (student_id, chapter_id, completion_status, teacher_notes, reviewed_by, reviewed_date)
  - `wp_arp_audio_recordings` (student_id, chapter_id, sentence_id, audio_url)
- Existing `ehStyles.css` file in `wp-content/plugins/eh-shared/` directory

## Installation

1. Upload all 4 PHP files to the plugin directory
2. Activate the plugin in WordPress admin
3. Create or edit a page
4. Add the shortcode: `[student_profile]`
5. Publish the page

## Usage

Students log in using their WordPress credentials (via WP User Registration plugin). When they visit a page with the `[student_profile]` shortcode, they will see:

- **Welcome header** with their name and group
- **Attendance section** showing attendance percentage and recent days
- **Homework section** showing chapter completion status and teacher feedback

## Security

- Only logged-in users can view the profile
- Students only see their own data (user_id = student_id)
- No admin privileges required for students

## Customization

### Modify Attendance Display
Edit `class-spp-attendance.php`:
- Change the number of days shown (line 25: `array_slice($attendance_records, 0, 30)`)
- Adjust percentage calculation logic
- Uncomment the `render_with_absences()` method if you want to show absences

### Modify Homework Display
Edit `class-spp-homework.php`:
- Change status badge styles
- Add more information to chapter items
- Uncomment `get_all_chapters_with_recordings()` to show unreviewed chapters
- Uncomment `render_chapter_recordings()` to add expandable recording lists (requires adding JavaScript)

### Modify Styles
Edit the inline styles in `student-profile-plugin.php` (starting at line 35), or create a separate CSS file.

## Troubleshooting

### "No student profile found" error
- Verify the user_id matches a studentId in `ehStudents` table
- Check that `ehStudentsGroup` and `ehGroups` tables have correct data

### No attendance showing
- Verify `ehAttendance` table has records for this student_id
- Check that attendanceDate values are valid dates

### No homework showing
- Verify `wp_student_chapter_completion` table has records for this student
- Check table prefix (should be `wp_` or your custom prefix)

### Styling issues
- Verify `ehStyles.css` exists in `../eh-shared/` directory
- Check browser console for CSS loading errors

## Future Enhancements

The modular architecture allows easy additions:

1. **Add audio playback**: Modify `class-spp-homework.php` to include audio players
2. **Add achievements module**: Create `class-spp-achievements.php`
3. **Add progress charts**: Add JavaScript charting library
4. **Add date range filters**: Add form controls and modify queries
5. **Add print functionality**: Add print-friendly CSS

## Support

For questions or issues, check:
- WordPress error logs
- Browser console for JavaScript errors
- Database connection and table structure