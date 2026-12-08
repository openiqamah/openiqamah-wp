=== Open Iqamah ===
Contributors: openiqamah
Tags: masjid, mosque, prayer times, iqamah, salah
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: trunk
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Publish your masjid's iqamah times as an open feed that apps, screens and websites can read, and show them on your site.

== Description ==

Open Iqamah is an open format for a masjid's congregation times. With this plugin, your WordPress site publishes them at `/.well-known/iqamah.json`, where any app, screen or website that reads Open Iqamah finds them. You keep your times in one place, and everyone who shows them stays up to date.

* **A weekly schedule:** a time for every day, and any weekday that differs. Add later schedules for Ramadan or a change of clocks; each takes over on its date.
* **Exceptions** for one prayer on one date, such as a holiday.
* **Maghrib after sunset:** "+5" means five minutes after sunset, computed from your masjid's coordinates.
* **Jumu'ah:** several sessions with khateeb, language and place, and Fridays when there is no Jumu'ah at the masjid.
* **Special prayers:** Eid, Taraweeh, Qiyam, at any time of night.
* **Import a timetable** from a SalahAPI CSV file.
* **Show the times on your site** with the "Iqamah times" block or the `[openiqamah days="7"]` shortcode.
* **Check your feed** as apps get it, from the settings page or Site Health.

Learn more about the format at [openiqamah.org](https://openiqamah.org).

= Privacy =

The feed is public: everything you enter on the settings page is published for anyone to read. The plugin stores nothing about your visitors and sends nothing to anyone. Its only outgoing request is the self-check, which fetches your own site's feed: when an administrator asks for it on the settings page or opens Site Health, and in Site Health's weekly check.

== Installation ==

1. Install and activate the plugin.
2. Go to Settings → Open Iqamah, enter the masjid's name and time zone, and its iqamah times.
3. Click "Check the feed as apps get it".

If the check says `/.well-known/iqamah.json` doesn't reach WordPress, either turn on "Also write the feed to the file /.well-known/iqamah.json", or keep "Link to the feed from the home page" on: apps then find the feed through your home page. Apps only read feeds from https sites.

== Frequently Asked Questions ==

= Isha is after midnight in summer. How do I write it? =

As it is, such as 0:30. The plugin knows Isha (and Maghrib) after midnight belong to the evening before.

= Why does the plugin ask me to write a time again? =

Write times with 24 hours, or with am and pm: 13:30 or 1:30 pm. A time such as 1:30 for Dhuhr, or 4:45 for Maghrib, reads as a time of the night, so the plugin does not publish it and asks which one you mean. For Maghrib or Isha that really is that late, write 4:45 am or 28:45.

= What happens to past dates? =

They leave the feed by themselves: each date after its last prayer, which for Isha after midnight is in the early morning. Exceptions and special prayers dated before yesterday are removed the next time you save.

= Where does the file of times come from? =

Many timetable tools export SalahAPI CSV: a column `day`, `sunrise`, and `fajr_athan`, `fajr_iqama` and so on for each prayer. Imported dates replace the weekly schedule on those dates. A file with other column names, or with its dates in another order than the one you choose, is not imported: the plugin says what it found.

= My site has a page cache. Does the table on my site stay right? =

The block and the shortcode show the days from the day the page was made. If your cache keeps pages for many hours, the table can still start on an earlier day. Have the cache keep the page with the times for an hour or less, or leave that page out of the cache. The feed that apps read does not depend on this.

= The settings page says there is already a file at /.well-known/iqamah.json. What do I do? =

The plugin only writes over a file it wrote itself. After a restored backup, it may no longer know its own file. If the file is an old feed, click "Replace that file with the feed" on the settings page. If something else made the file, remove that first.

== Changelog ==

= 0.2.0 =
* First release: the feed in Open Iqamah format 0.1 or 0.2, schedules, exceptions, Jumu'ah, special prayers, CSV import, the block and shortcode, the feed file, and the self-check.
