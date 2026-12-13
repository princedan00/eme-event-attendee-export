=== EME Event Attendee Export ===
Contributors: Online Marketing Design
Tags: events, export, excel, attendees, events made easy
Requires at least: 6.0
Tested up to: 6.9
Requires PHP: 8.2
Stable tag: 1.2.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Export Events Made Easy attendees to Excel workbooks and automatically clean up attendee details for past events older than a configured retention period while keeping events intact.

== Description ==

On the **Events Made Easy → Attendee Export** page you can:

* **Export Attendees:** Tick events (newest first by event start date, 20 per page, with an optional From/To filter on the event start date) and download a ZIP holding one `.xlsx` workbook per ticked event, or export a single event directly. Each workbook lists the people who booked that event — one row per booking — with Person name, Email, Phone, Seats, Status, Waiting list, Paid, Booking date, Booking comment, then one column per custom answer field from the booking form.
* **Scheduled Cleanup:** Automatically (daily via WP-Cron) or manually remove bookings, custom booking-form answers, attendance check-in records, and orphaned person profiles for past events older than a configurable retention window (default: 3 months, measured from event end date falling back to start date). The events themselves (title, description, dates, location, etc.) are always retained, and anonymized booking/seat totals can optionally be kept with zero personal data. People who still have any booking in a recent or upcoming event, or belong to an EME group/membership, are always preserved.

Included bookings: approved, pending, and awaiting user confirmation. Trashed bookings are left out. Event Made Easy has no separate cancelled / rejected / no-show status — a cancelled booking is a trashed one — so the only exclusion is trashed. Events with no bookings still get a workbook, with just the header row.

Workbooks are written natively with ZipArchive + SpreadsheetML (no spreadsheet library). Every cell is stored as text, so spreadsheet apps never evaluate values as formulas.

== Installation ==

1. In wp-admin, go to Plugins → Add New → Upload Plugin and upload `eme-event-attendee-export.zip`.
2. Activate the plugin. Event Made Easy must already be active.
3. Go to Events Made Easy → Attendee Export, tick the events, and download the ZIP.
4. When you are done, deactivate and delete the plugin — it leaves nothing behind.

== Frequently Asked Questions ==

= Where do I find the export page? =

Events Made Easy → Attendee Export. If Event Made Easy is not active, the page appears under Tools instead and tells you EME is required.

= Which bookings are included? =

Approved, pending, and awaiting user confirmation. Trashed bookings are excluded. Waiting-list bookings are included and marked Yes in the Waiting list column.

= What are the custom answer columns? =

One column per custom field from the booking form that has an answer on at least one included booking of that event, in field order. Per-seat dynamic answers are not included — the export is one row per booking.

= What if two events have the same name? =

The second workbook gets `-{event ID}` appended, so no file in the ZIP overwrites another.

== Changelog ==

= 1.2.0 =
* Added **Scheduled Cleanup** tab under Events Made Easy → Attendee Export.
* Automatically (daily WP-Cron) or manually purges bookings, custom form answers, attendance records, and orphaned person records for past events older than a configurable retention window (default: 3 months, based on event end date with fallback to start date) while retaining the events themselves.
* Safely preserves any person record that still has a booking in a recent/upcoming event, a membership, a group assignment, or a task signup.
* Added optional retention of anonymized booking & seat summary counts (zero PII) displayed on the Export Attendees list.
* Added dry-run preview of qualifying events/records, manual Run Cleanup Now button, and recent cleanup history log.
* Updated uninstall.php and deactivation hook to cleanly remove plugin options and scheduled cron hooks.

= 1.1.0 =
* Added individual event XLSX export action in the events table.
* Redesigned date filter toolbar with a slim, modern inline UI.
* Fixed filename and XML character sanitization for event names with colons, trailing dots, or special/box characters.

= 1.0.0 =
* First release. One-off export: one .xlsx per event, zipped.
