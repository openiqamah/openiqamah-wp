# Security

## Reporting a problem

Report it privately through GitHub's form:
<https://github.com/openiqamah/openiqamah-wp/security/advisories/new>. Only the maintainers can read it. Please don't
open a public issue.

We aim to acknowledge a report within 7 days, and to agree with you when it's published.

Problems in the Open Iqamah format itself go to <https://github.com/openiqamah/openiqamah/security/advisories/new>.

## How the plugin is built to be safe

- **Only administrators change anything.** The settings, the CSV import and the self-check need the
  `manage_options` capability and a nonce. Settings go through the Settings API, and every field is checked by
  `Settings::sanitize`, which only keeps what makes a valid feed.
- **Everything shown is escaped**, on the settings page and on the site. Text that goes into the feed is cleaned to
  one line of plain text (SPEC 3.10): no markup, control characters or line breaks, and no bidirectional embeddings,
  overrides or isolates, which could make a name or a note read as something else. Noncharacters are removed too,
  since one would make every app reject the whole feed (SPEC 3.1). The feed is cleaned again as it is written, so
  text saved before a rule was added is covered.
- **The feed is public by design.** Everything on the settings page, including notes and khateeb names, is published
  for anyone to read. The plugin stores nothing about visitors and sends nothing anywhere: its only request is the
  self-check, to the site's own feed URL. It runs when an administrator asks on the settings page, when someone who
  can view Site Health opens it (through a REST route that checks the `view_site_health_checks` capability), and in
  Site Health's weekly check.
- **The feed file** (an option, off by default) is written only to `/.well-known/iqamah.json` in the folder the website
  is served from, through a temporary file and a rename, under a lock. That folder is worked out from the site's
  settings and `ABSPATH` alone, never from the request. The option doesn't exist on multisite, where one site's file
  would be served for every site. The plugin never replaces or deletes a file there that it didn't write, or that
  changed since it wrote it.
- **The feed is served only at its two URLs**, so that a cache that ignores query strings can't store it for a page.
- **CSV imports are bounded**: at most 1,000 lines and 64 columns are read, whatever the file holds.
- **Uploads** are read as data, never stored: a CSV import must be an uploaded file of at most 1 MiB, in UTF-8.
