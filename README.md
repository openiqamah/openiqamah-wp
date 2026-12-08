# Open Iqamah for WordPress

Publishes a masjid's iqamah times as an [Open Iqamah](https://openiqamah.org) feed, so that apps, screens and other
websites can show them, and shows them on the masjid's own site.

- **The feed** is served at `/.well-known/iqamah.json`, with the headers the spec asks for (`application/json`, CORS,
  `Cache-Control` and an `ETag`), and at `/?openiqamah=feed` for servers that keep `/.well-known/` from WordPress. The
  home page links to it when the site is on https. For servers that serve `/.well-known/` from disk only, the plugin
  can also write the feed as a file.
- **Times** come from a weekly schedule (a time for every day, and for any weekday that differs), later schedules for
  Ramadan or a change of clocks, exceptions for one prayer on one date, and an imported SalahAPI CSV timetable. Maghrib
  can be a number of minutes after sunset, computed from the masjid's coordinates. Isha after midnight, Jumu'ah
  sessions, Fridays without Jumu'ah and special prayers (Eid, Taraweeh, Qiyam) are all in the feed.
- **The feed declares the oldest format version it is valid in**: 0.1, unless it uses something only 0.2 has.
- **On the site:** the block "Iqamah times", or the shortcode `[openiqamah days="7"]`, shows the times and the next
  Jumu'ah from the same feed apps get.
- **The self-check** on the settings page, and in Site Health, fetches the site's own feed as an app would and checks
  how it is served.

Requires WordPress 6.5 and PHP 7.4 or later. Settings → Open Iqamah once it is active.

## Development

The parts that make the feed (`includes/Text.php`, `Times.php`, `Sun.php`, `Csv.php`, `Settings.php`, `Feed.php`)
don't need WordPress, and have their own tests:

```bash
php tests/run.php
```

The feeds they make must pass the reference implementation. With a checkout of
[openiqamah/openiqamah](https://github.com/openiqamah/openiqamah) next to this one, after `npm ci && npm run build` in
its `js/` folder:

```bash
php tests/generate.php /tmp/feeds 2026-12-07T12:00:00Z
```

```bash
for f in /tmp/feeds/*.json; do node ../openiqamah/js/dist/cli.js validate "$f" --now 2026-12-07T12:00:00Z; done
```

`tests/wordpress.sh` runs the plugin in a real WordPress on SQLite, with PHP's built-in server, and checks it end to
end: settings saved through the settings page, the feed's URLs and headers, conditional and HEAD requests, the CSV
import, the self-check, the feed file, the block and shortcode, deactivating and uninstalling. It downloads WordPress
and the SQLite plugin, pinned by SHA-256:

```bash
OPENIQAMAH_CLI=../openiqamah/js/dist/cli.js tests/wordpress.sh
```

CI runs the tests on PHP 7.4 and 8.5, checks the generated feeds with both the JavaScript and the Python reference
implementations (no warning, nothing dropped, and the version declared is the oldest the feed is valid in), and runs
the WordPress test on the runner's PHP. Actions and images are pinned by hash.

## License

GPL-2.0-or-later, the license WordPress itself uses. See [LICENSE](LICENSE) for the GPL version 2.
