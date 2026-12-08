#!/usr/bin/env bash
# Runs the plugin in a real WordPress, on SQLite, with PHP's built-in server, and checks it as a masjid and an app
# would use it: settings saved through the admin page, the feed at both URLs with its headers, conditional and HEAD
# requests, the CSV import, the self-check, the feed file, the block and shortcode, deactivating and uninstalling.
#
#   tests/wordpress.sh [download folder]
#
# Needs php (with pdo_sqlite and dom), curl, unzip, sha256sum, node, and the Open Iqamah command line at
# $OPENIQAMAH_CLI (js/dist/cli.js of github.com/openiqamah/openiqamah), which checks every feed served.
set -euo pipefail

WP_VERSION=7.1.5
WP_SHA256=cd44160a3fcce179fe170331132fcfc05e84e2f9284e2aad38df2aea6edaeab1
# WordPress.org can rebuild a plugin's zip: if this hash stops matching, check the new zip's contents, then update it.
SQLITE_VERSION=3.2.0
SQLITE_SHA256=e2878e7b130cdd607fdd7b5f39991383c8d8452944202f3c20aa9d2860a2377c

PLUGIN="$(cd "$(dirname "$0")/.." && pwd)"
DOWNLOADS="$(mkdir -p "${1:-$PLUGIN/.wordpress}" && cd "${1:-$PLUGIN/.wordpress}" && pwd)"
CLI="${OPENIQAMAH_CLI:?Set OPENIQAMAH_CLI to the path of js/dist/cli.js}"
PORT="${PORT:-8089}"
SITE="http://127.0.0.1:$PORT"
WORK="$(mktemp -d)"
WP="$WORK/wordpress"
JAR="$WORK/cookies"
SERVER=""

finish() {
	status=$?
	[ -n "$SERVER" ] && kill "$SERVER" 2>/dev/null
	if [ $status -ne 0 ]; then
		echo "--- server log"; tail -n 30 "$WORK/server.log" 2>/dev/null || true
		echo "--- debug log"; tail -n 30 "$WP/debug.log" 2>/dev/null || true
	fi
	rm -rf "$WORK"
}
trap finish EXIT

fail() { echo "not ok - $*" >&2; exit 1; }
pass() { echo "ok - $*"; }

download() { # url file sha256
	[ -f "$DOWNLOADS/$2" ] || curl -fsSL --retry 3 -o "$DOWNLOADS/$2" "$1"
	echo "$3  $DOWNLOADS/$2" | sha256sum -c --quiet - || fail "$2 is not the file this test was written for"
}
download "https://wordpress.org/wordpress-$WP_VERSION.zip" "wordpress-$WP_VERSION.zip" "$WP_SHA256"
download "https://downloads.wordpress.org/plugin/sqlite-database-integration.$SQLITE_VERSION.zip" \
	"sqlite-database-integration.$SQLITE_VERSION.zip" "$SQLITE_SHA256"

unzip -q "$DOWNLOADS/wordpress-$WP_VERSION.zip" -d "$WORK"
unzip -q "$DOWNLOADS/sqlite-database-integration.$SQLITE_VERSION.zip" -d "$WP/wp-content/plugins"
cp "$WP/wp-content/plugins/sqlite-database-integration/db.copy" "$WP/wp-content/db.php"
mkdir "$WP/wp-content/plugins/openiqamah"
cp -R "$PLUGIN/openiqamah.php" "$PLUGIN/uninstall.php" "$PLUGIN/includes" "$PLUGIN/blocks" "$WP/wp-content/plugins/openiqamah/"

# What other plugins and hosts do to a request, switched on by a request header: only this test sends them.
mkdir "$WP/wp-content/mu-plugins"
cat > "$WP/wp-content/mu-plugins/test-switches.php" <<'EOF'
<?php
if ( isset( $_SERVER['HTTP_X_TEST_NOISE'] ) ) {
	// A plugin with a byte order mark and a blank line before its "<?php", and one that starts a session.
	ob_start();
	echo "\xEF\xBB\xBF\n";
	header( 'Set-Cookie: session=1; path=/' );
	header( 'Pragma: no-cache' );
	header( 'Expires: Thu, 19 Nov 1981 08:52:00 GMT' );
}
if ( isset( $_SERVER['HTTP_X_TEST_HTTPS'] ) ) {
	// The same site behind https.
	$_SERVER['HTTPS'] = 'on';
	$https = function ( $url ) {
		return preg_replace( '/^http:/', 'https:', $url );
	};
	add_filter( 'option_home', $https );
	add_filter( 'option_siteurl', $https );
}
EOF

salt() { php -r 'echo bin2hex(random_bytes(32));'; }
cat > "$WP/wp-config.php" <<EOF
<?php
define( 'DB_NAME', 'wordpress' );
define( 'DB_USER', '' );
define( 'DB_PASSWORD', '' );
define( 'DB_HOST', '' );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );
define( 'DB_DIR', __DIR__ . '/wp-content/database/' );
define( 'DB_FILE', '.ht.sqlite' );
define( 'AUTH_KEY', '$(salt)' );
define( 'SECURE_AUTH_KEY', '$(salt)' );
define( 'LOGGED_IN_KEY', '$(salt)' );
define( 'NONCE_KEY', '$(salt)' );
define( 'AUTH_SALT', '$(salt)' );
define( 'SECURE_AUTH_SALT', '$(salt)' );
define( 'LOGGED_IN_SALT', '$(salt)' );
define( 'NONCE_SALT', '$(salt)' );
\$table_prefix = 'wp_';
define( 'WP_HOME', '$SITE' );
define( 'WP_SITEURL', '$SITE' );
define( 'WP_DEBUG', true );
define( 'WP_DEBUG_LOG', __DIR__ . '/debug.log' );
define( 'WP_DEBUG_DISPLAY', false );
define( 'DISABLE_WP_CRON', true );
define( 'AUTOMATIC_UPDATER_DISABLED', true );
define( 'WP_HTTP_BLOCK_EXTERNAL', true );
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}
require_once ABSPATH . 'wp-settings.php';
EOF

wp_php() { # Runs PHP inside WordPress, from the command line.
	(cd "$WP" && php -d display_errors=stderr -r "define('WP_USE_THEMES', false); \$_SERVER['HTTP_HOST'] = '127.0.0.1:$PORT'; require 'wp-load.php'; require_once ABSPATH . 'wp-admin/includes/plugin.php'; $1")
}
(cd "$WP" && php -r "define('WP_INSTALLING', true); function wp_mail() { return true; } \$_SERVER['HTTP_HOST'] = '127.0.0.1:$PORT'; require 'wp-load.php';
	require ABSPATH . 'wp-admin/includes/upgrade.php';
	wp_install('Test site', 'admin', 'admin@example.org', false, '', 'test-password');" >/dev/null)
wp_php "global \$wp_rewrite; \$wp_rewrite->set_permalink_structure('/%postname%/');
	\$r = activate_plugin('openiqamah/openiqamah.php'); if (is_wp_error(\$r)) { fwrite(STDERR, \$r->get_error_message()); exit(1); }"
pass "WordPress $WP_VERSION installed, with the plugin active"

cat > "$WORK/router.php" <<'EOF'
<?php
// Serves files that exist, as a web server would, and everything else from WordPress.
$path = urldecode( parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH ) );
$file = $_SERVER['DOCUMENT_ROOT'] . $path;
if ( '/' !== $path && ( is_file( $file ) || is_file( rtrim( $file, '/' ) . '/index.php' ) ) ) {
	return false;
}
$_SERVER['SCRIPT_NAME'] = '/index.php';
require $_SERVER['DOCUMENT_ROOT'] . '/index.php';
EOF
PHP_CLI_SERVER_WORKERS=4 php -S "127.0.0.1:$PORT" -t "$WP" "$WORK/router.php" >"$WORK/server.log" 2>&1 &
SERVER=$!

get() { rm -f "$WORK/b"; curl --noproxy '*' -sS -b "$JAR" -c "$JAR" "$@"; } # curl writes no file for an empty body
header() { { grep -i "^$1:" "$2" || true; } | head -n1 | cut -d: -f2- | tr -d '\r' | sed 's/^ *//'; }
status() { head -n1 "$1" | cut -d' ' -f2; }
nonce() { # the nonce of the form with this action or option_page, in the page on stdin
	php -r '$html = stream_get_contents(STDIN); $q = "[\"\x27]";
		foreach (preg_split("/<form\\b/i", $html) as $form) {
			if (preg_match("/name=$q(?:action|option_page)$q value=$q" . preg_quote($argv[1], "/") . "$q/", $form)
				&& preg_match("/name={$q}_wpnonce$q value=$q([0-9a-f]+)$q/", $form, $m)) { echo $m[1]; exit(0); }
		}
		exit(1);' "$1"
}
json() { # the value of a PHP expression over the JSON file, as $f. In a feed, "days" starts today: just after
	# midnight a feed starts a day earlier, while a time of last night written from 24:00 is still to come.
	php -r '$f = json_decode(file_get_contents($argv[1]), true);
		if (isset($f["days"][0]["date"]) && $f["days"][0]["date"] < getenv("TODAY")) { array_shift($f["days"]); }
		echo json_encode(eval("return " . $argv[2] . ";"));' "$1" "$2"
}
validate() { # the feed in $1 passes the reference implementation, as its oldest version, with no warnings
	node "$CLI" validate "$1" --json >"$WORK/result.json" || { cat "$WORK/result.json"; fail "$2: the validator refuses the feed"; }
	[ "$(json "$WORK/result.json" '[$f["accepted"], $f["warnings"], $f["dropped"], $f["oldestVersion"] === $f["version"]]')" = '[true,[],[],true]' ] \
		|| { cat "$WORK/result.json"; fail "$2: the validator has remarks"; }
}

curl --noproxy '*' -s --retry 30 --retry-connrefused --retry-delay 1 -b "$JAR" -c "$JAR" -o /dev/null "$SITE/wp-login.php"
get -D "$WORK/h" -o "$WORK/b" "$SITE/.well-known/iqamah.json"
[ "$(status "$WORK/h")" = 404 ] || fail "no feed before the settings are made"
pass "404 until the masjid has a name and a time zone"

# Log in, and save the settings through the settings page, as a person would.
get -o /dev/null -d "log=admin&pwd=test-password&wp-submit=Log+In&testcookie=1" "$SITE/wp-login.php"
masjid_date() { php -r 'date_default_timezone_set("America/New_York"); echo date("Y-m-d", strtotime($argv[1]));' "$1"; }
TODAY=$(masjid_date today)
export TODAY
TOMORROW=$(masjid_date tomorrow)
CANCELLED=$(masjid_date "next friday +7 days")
SPECIAL=$(masjid_date "+10 days")
save() { # Saves the settings form, with or without the feed file. With "cut": as a server that reads only so many
	# fields of a form gets it, without the last ones.
	page=$(get "$SITE/wp-admin/options-general.php?page=openiqamah")
	n=$(printf '%s' "$page" | nonce openiqamah) || fail "the settings page has no settings form"
	s="openiqamah_settings"
	fields=(
		"option_page=openiqamah" "action=update" "_wpnonce=$n" "_wp_http_referer=/wp-admin/options-general.php?page=openiqamah"
		"$s[name]=Masjid <b>Test</b> & Co" "$s[timezone]=America/New_York" "$s[address]=1 Main St, New York"
		"$s[latitude]=40.7128" "$s[longitude]=-74.006"
		"$s[schedules][0][times][fajr][all]=6:15" "$s[schedules][0][times][dhuhr][all]=1:30 pm"
		"$s[schedules][0][times][dhuhr][5]=none" "$s[schedules][0][times][asr][all]=15:15"
		"$s[schedules][0][times][maghrib][all]=+5" "$s[schedules][0][times][isha][all]=20:00"
		"$s[schedules][0][times][isha][6]=0:30" "$s[schedules][1][from]="
		"$s[exceptions][0][date]=$TOMORROW" "$s[exceptions][0][prayer]=fajr" "$s[exceptions][0][iqamah]=6:00"
		"$s[exceptions][0][note]=Fajr is earlier for the program."
		"$s[jumuah][0][khutbah]=13:15" "$s[jumuah][0][iqamah]=13:45" "$s[jumuah][0][language]=en" "$s[jumuah][0][khateeb]=Imam A"
		"$s[jumuah][1][khutbah]=12:15" "$s[jumuah][1][language]=english"
		"$s[no_jumuah][0][date]=$CANCELLED" "$s[no_jumuah][0][note]=At the convention."
		"$s[special][0][date]=$SPECIAL" "$s[special][0][name]=Qiyam" "$s[special][0][times]=26:00"
	)
	last=("$s[days]=21" "$s[max_age]=3600" "$s[home_link]=1" "openiqamah_complete=1")
	[ "$1" = file ] && last+=("$s[static_file]=1")
	[ "${2:-}" = cut ] || fields+=("${last[@]}")
	args=()
	for f in "${fields[@]}"; do args+=(--data-urlencode "$f"); done
	get -o /dev/null -D "$WORK/h" "${args[@]}" "$SITE/wp-admin/options.php"
	[ "$(status "$WORK/h")" = 302 ] || fail "options.php did not take the settings"
}
save nofile
page=$(get "$SITE/wp-admin/options-general.php?page=openiqamah&settings-updated=true")
grep -q 'is not a language tag' <<<"$page" || fail "a field that can't be used is reported"
grep -q '<b>Test' <<<"$page" && fail "markup in the name reaches the page"
grep -q 'name="openiqamah_settings\[schedules\]\[0\]\[times\]\[isha\]\[6\]" value="00:30"' <<<"$page" || fail "Isha after midnight is shown as it was written"
grep -q 'name="openiqamah_settings\[latitude\]" value="40.7128"' <<<"$page" || fail "the latitude is shown with a decimal point"
pass "settings saved through the settings page, with a message for what can't be used"

get -D "$WORK/h" -o "$WORK/feed.json" "$SITE/.well-known/iqamah.json"
[ "$(status "$WORK/h")" = 200 ] || fail "the feed is not served at /.well-known/iqamah.json"
[ "$(header content-type "$WORK/h")" = application/json ] || fail "Content-Type"
[ "$(header access-control-allow-origin "$WORK/h")" = '*' ] || fail "Access-Control-Allow-Origin"
[ "$(header cache-control "$WORK/h")" = "public, max-age=3600" ] || fail "Cache-Control"
[ "$(header x-content-type-options "$WORK/h")" = nosniff ] || fail "X-Content-Type-Options"
[ "$(header access-control-expose-headers "$WORK/h")" = ETag ] || fail "Access-Control-Expose-Headers"
ETAG=$(header etag "$WORK/h")
[ -n "$ETAG" ] || fail "ETag"
validate "$WORK/feed.json" "the served feed"
[ "$(json "$WORK/feed.json" '[$f["openiqamah"], $f["masjid"]["name"], count($f["days"]), $f["days"][0]["date"]]')" = "[\"0.2\",\"Masjid Test & Co\",21,\"$TODAY\"]" ] \
	|| fail "the feed is not what the settings say: $(json "$WORK/feed.json" '$f["masjid"]')"
[ "$(json "$WORK/feed.json" "array_values(array_filter(\$f['jumuah'], function (\$j) { return isset(\$j['date']); }))")" = "[{\"date\":\"$CANCELLED\",\"khutbah\":null,\"note\":\"At the convention.\"}]" ] \
	|| fail "the Friday without Jumu'ah"
pass "the feed at /.well-known/iqamah.json, with its headers, passes the validator as 0.2"

get -D "$WORK/h" -o "$WORK/b" -H "If-None-Match: $ETAG" "$SITE/.well-known/iqamah.json"
[ "$(status "$WORK/h")" = 304 ] && [ ! -s "$WORK/b" ] || fail "If-None-Match"
get -D "$WORK/h" -o /dev/null -I "$SITE/.well-known/iqamah.json" # with -I, curl writes the headers as the output
[ "$(status "$WORK/h")" = 200 ] && [ "$(header content-length "$WORK/h")" = "$(wc -c <"$WORK/feed.json" | tr -d ' ')" ] || fail "HEAD"
# A web server that compresses the feed adds "-gzip" to its ETag, and gets that back.
for tag in "${ETAG%\"}-gzip\"" "W/${ETAG%\"}-br\"" "\"other\", $ETAG"; do
	get -D "$WORK/h" -o "$WORK/b" -H "If-None-Match: $tag" "$SITE/.well-known/iqamah.json"
	[ "$(status "$WORK/h")" = 304 ] || fail "If-None-Match: $tag"
done
get -D "$WORK/h" -o "$WORK/b" -H "If-None-Match: \"${ETAG//\"/}x\"" "$SITE/.well-known/iqamah.json"
[ "$(status "$WORK/h")" = 200 ] || fail "If-None-Match with another ETag"
get -D "$WORK/h" -o "$WORK/b" -X POST "$SITE/.well-known/iqamah.json"
[ "$(status "$WORK/h")" = 405 ] && [ "$(header allow "$WORK/h")" = "GET, HEAD, OPTIONS" ] || fail "POST"
# What a browser asks before a page on another website sends If-None-Match.
get -D "$WORK/h" -o "$WORK/b" -X OPTIONS -H "Origin: https://app.example" -H "Access-Control-Request-Method: GET" \
	-H "Access-Control-Request-Headers: if-none-match" "$SITE/.well-known/iqamah.json"
[ "$(status "$WORK/h")" = 204 ] && [ ! -s "$WORK/b" ] || fail "OPTIONS"
[ "$(header access-control-allow-origin "$WORK/h")" = '*' ] && [ "$(header access-control-allow-methods "$WORK/h")" = "GET, HEAD, OPTIONS" ] \
	&& [ "$(header access-control-allow-headers "$WORK/h")" = "If-None-Match, If-Modified-Since" ] || fail "the answer to a preflight request"
get -o "$WORK/b" "$SITE/?openiqamah=feed"
cmp -s "$WORK/b" "$WORK/feed.json" || fail "the feed at ?openiqamah=feed"
get -D "$WORK/h" -o "$WORK/b" "$SITE/sample-page/?openiqamah=feed"
[ "$(header content-type "$WORK/h")" != application/json ] || fail "the feed is served in place of a page"
pass "304 for If-None-Match, HEAD, 405 for POST, a preflight request, the same feed at ?openiqamah=feed, and nowhere else"

# What another plugin printed or set before the feed is not part of the answer.
get -D "$WORK/h" -o "$WORK/b" -H "X-Test-Noise: 1" "$SITE/.well-known/iqamah.json"
cmp -s "$WORK/b" "$WORK/feed.json" || fail "output of another plugin is sent with the feed: $(head -c 20 "$WORK/b" | od -c | head -n 2)"
[ "$(header content-length "$WORK/h")" = "$(wc -c <"$WORK/feed.json" | tr -d ' ')" ] || fail "Content-Length with another plugin's output"
[ -z "$(header set-cookie "$WORK/h")$(header pragma "$WORK/h")$(header expires "$WORK/h")" ] || fail "a session's headers are sent with the feed"
[ "$(header cache-control "$WORK/h")" = "public, max-age=3600" ] || fail "Cache-Control with another plugin's headers"
pass "the feed alone is sent: not what another plugin printed, nor a session's cookie and no-cache headers"

# A later schedule whose date has come is the schedule: the page shows it as the first one, as saving stores it.
wp_php "\$o = get_option('openiqamah_settings'); \$o['schedules'][1] = \$o['schedules'][0]; \$o['schedules'][1]['from'] = '$TODAY';
	\$o['schedules'][1]['times']['isha']['all'] = '21:00'; update_option('openiqamah_settings', \$o);"
[ "$(wp_php 'echo count(get_option("openiqamah_settings")["schedules"]);')" = 2 ] || fail "the test could not store a second schedule"
page=$(get "$SITE/wp-admin/options-general.php?page=openiqamah")
grep -q 'name="openiqamah_settings\[schedules\]\[0\]\[times\]\[isha\]\[all\]" value="21:00"' <<<"$page" || fail "the schedule in force is not the first on the page"
grep -q "name=\"openiqamah_settings\[schedules\]\[1\]\[from\]\" value=\"$TODAY\"" <<<"$page" && fail "a schedule that has started is still shown as a later one"
save nofile
[ "$(wp_php '$s = get_option("openiqamah_settings")["schedules"]; echo count($s), " ", $s[0]["times"]["isha"]["all"];')" = "1 20:00" ] || fail "saving the page with a started schedule"
pass "a schedule that has started is shown as the schedule, and saving the page changes it"

# Stored rewrite rules without the feed's, as after a network activation or an update: the next request adds it, once.
lose_rule() { wp_php "\$r = get_option('rewrite_rules'); unset(\$r[OpenIqamah\\Plugin::RULE]); update_option('rewrite_rules', \$r);"; }
lose_rule
get -D "$WORK/h" -o /dev/null "$SITE/.well-known/iqamah.json"
[ "$(status "$WORK/h")" = 200 ] || fail "the rewrite rule is not put back"
[ "$(wp_php 'echo isset(get_option("rewrite_rules")[OpenIqamah\Plugin::RULE]) ? "kept" : "";')" = kept ] || fail "the rewrite rule is not stored"
lose_rule
get -D "$WORK/h" -o /dev/null "$SITE/.well-known/iqamah.json"
[ "$(status "$WORK/h")" = 404 ] || fail "the rewrite rules are flushed more than once a day"
wp_php "delete_transient(OpenIqamah\\Plugin::RULE_FLUSHED);"
get -D "$WORK/h" -o /dev/null "$SITE/.well-known/iqamah.json"
[ "$(status "$WORK/h")" = 200 ] || fail "the rewrite rule after a day"
pass "a lost rewrite rule is put back by the next request, at most once a day"

# Import a timetable: its dates replace the schedule.
{
	echo "day,sunrise,fajr_athan,fajr_iqama,dhuhr_athan,dhuhr_iqama,asr_athan,asr_iqama,maghrib_athan,maghrib_iqama,isha_athan,isha_iqama"
	echo "$TODAY,07:05,05:30,05:55,11:55,12:30,14:30,15:00,16:30,16:35,18:00,19:30"
	echo "$TOMORROW,07:06,05:31,05:56,11:55,12:30,14:30,15:00,16:30,16:35,18:00,19:30"
	echo "not a date,1,2,3"
} >"$WORK/times.csv"
page=$(get "$SITE/wp-admin/options-general.php?page=openiqamah")
n=$(printf '%s' "$page" | nonce openiqamah_import) || fail "the page has no import form"
get -o /dev/null -D "$WORK/h" -F "_wpnonce=$n" -F action=openiqamah_import -F format=YYYY-MM-DD -F "csv=@$WORK/times.csv;type=text/csv" "$SITE/wp-admin/admin-post.php"
[ "$(status "$WORK/h")" = 302 ] || fail "the import"
page=$(get "$SITE/wp-admin/options-general.php?page=openiqamah")
grep -q "Imported 2 dates" <<<"$page" && grep -q "Line 4" <<<"$page" || fail "the import's message"
get -o "$WORK/feed.json" "$SITE/.well-known/iqamah.json"
validate "$WORK/feed.json" "the feed with imported times"
[ "$(json "$WORK/feed.json" '[$f["days"][0]["fajr"], $f["days"][1]["fajr"], $f["days"][1]["note"]]')" = '[{"adhan":"05:30","iqamah":"05:55"},{"adhan":"05:31","iqamah":"06:00"},"Fajr is earlier for the program."]' ] \
	|| fail "imported times and exceptions: $(json "$WORK/feed.json" '[$f["days"][0], $f["days"][1]]')"
UPDATED=$(json "$WORK/feed.json" '$f["updatedAt"]')
sleep 1
get -o /dev/null -F "_wpnonce=$(printf '%s' "$page" | nonce openiqamah_forget_import)" -F action=openiqamah_forget_import "$SITE/wp-admin/admin-post.php"
get -o "$WORK/feed.json" "$SITE/.well-known/iqamah.json"
[ "$(json "$WORK/feed.json" '$f["days"][0]["fajr"]')" = '{"iqamah":"06:15"}' ] || fail "forgetting the import"
[ "$(json "$WORK/feed.json" '$f["updatedAt"] > '"$UPDATED")" = true ] || fail "updatedAt goes back when the import is forgotten: $UPDATED, then $(json "$WORK/feed.json" '$f["updatedAt"]')"
validate "$WORK/feed.json" "the feed after the import is forgotten"
get -o /dev/null -F "_wpnonce=bad" -F action=openiqamah_import "$SITE/wp-admin/admin-post.php" -D "$WORK/h"
[ "$(status "$WORK/h")" = 403 ] || fail "an import without a valid nonce is refused"
pass "a CSV import replaces the schedule on its dates, is reported, and can be forgotten; a bad nonce is refused"

# A file that is not a timetable, or is read wrongly, changes nothing.
import() { # file, date format: the messages the page then shows
	n=$(get "$SITE/wp-admin/options-general.php?page=openiqamah" | nonce openiqamah_import) || fail "the page has no import form"
	get -o /dev/null -F "_wpnonce=$n" -F action=openiqamah_import -F "format=$2" -F "csv=@$1;type=text/csv" "$SITE/wp-admin/admin-post.php"
	get "$SITE/wp-admin/options-general.php?page=openiqamah"
}
printf 'day,Fajr,Dhuhr,Asr,Maghrib,Isha\n%s,05:55,12:30,15:00,16:35,19:30\n' "$TODAY" >"$WORK/other.csv"
page=$(import "$WORK/other.csv" YYYY-MM-DD)
grep -q "Nothing was imported" <<<"$page" && grep -q "there is no iqamah column" <<<"$page" || fail "a file with other columns is imported"
{
	echo "day,fajr_iqama,maghrib_iqama"
	for d in 1 2 3 4 5 6 7 8 9 10 11 12; do printf '%02d/%s,05:55,16:35\n' "$d" "$(masjid_date "first day of next month" | cut -c6-7)/$(masjid_date "first day of next month" | cut -c1-4)"; done
} >"$WORK/order.csv"
page=$(import "$WORK/order.csv" MM/DD/YYYY)
grep -q "Nothing was imported" <<<"$page" && grep -q "Choose DD/MM/YYYY and import it again" <<<"$page" || fail "dates read in the wrong order are imported"
printf 'day,fajr_iqama,maghrib_iqama\n%s,5:55,4:35\n' "$TOMORROW" >"$WORK/twelve.csv"
page=$(import "$WORK/twelve.csv" YYYY-MM-DD)
grep -q "maghrib_iqama &quot;4:35&quot; would be after midnight" <<<"$page" || fail "a 12-hour time without pm is imported as the night"
[ "$(wp_php 'echo json_encode(array_map(function ($d) { return array_keys($d); }, OpenIqamah\Plugin::imported()["days"]));')" = "{\"$TOMORROW\":[\"date\",\"fajr\"]}" ] \
	|| fail "what is imported from a file with a time that can't be meant: $(wp_php 'echo json_encode(OpenIqamah\Plugin::imported()["days"]);')"
get -o /dev/null -F "_wpnonce=$(printf '%s' "$page" | nonce openiqamah_forget_import)" -F action=openiqamah_forget_import "$SITE/wp-admin/admin-post.php"
pass "a file with other columns, dates in the other order, or 12-hour times without pm is refused, with the reason"

# The self-check fetches the feed as an app would.
link=$(grep -o 'href="[^"]*check=1[^"]*"' <<<"$page" | head -n1 | sed 's/^href="//; s/"$//; s/&#038;/\&/g; s/&amp;/\&/g')
[ -n "$link" ] || fail "the page has no self-check"
page=$(get "$link")
grep -q "It serves this plugin&#039;s feed" <<<"$page" || fail "the self-check: $(grep -o '<li>[^<]*<strong>[^<]*</strong>[^<]*</li>' <<<"$page" | head)"
pass "the self-check finds the feed at /.well-known/iqamah.json"
# The self-check on an answer made up here: with these headers ($1), and the feed as it was at another time ($2).
checked() {
	wp_php "add_filter('pre_http_request', function () {
		\$then = OpenIqamah\\Feed::build(OpenIqamah\\Plugin::settings(), OpenIqamah\\Plugin::imported(), new DateTimeImmutable('$2'), null);
		return array('headers' => $1, 'body' => OpenIqamah\\Feed::encode(\$then), 'response' => array('code' => 200, 'message' => 'OK'), 'cookies' => array(), 'filename' => null);
	});
	echo json_encode(array_map(function (\$r) { return array(\$r[0], \$r[2]); }, array_slice(OpenIqamah\\Health::check(), 1)));" 2>&1
}
ONCE="array('content-type' => 'application/json', 'access-control-allow-origin' => '*', 'cache-control' => 'public, max-age=3600', 'etag' => '\"a\"')"
TWICE="array('content-type' => array('application/json', 'application/json'), 'access-control-allow-origin' => array('*', '*'), 'cache-control' => array('public', 'max-age=3600'), 'etag' => '\"a\"')"
SERVES="It serves this plugin's feed."
[ "$(checked "$ONCE" now)" = "[[true,\"$SERVES\"],[true,\"application\\/json\"],[true,\"*\"],[true,\"public, max-age=3600\"]]" ] || fail "the self-check on a good answer: $(checked "$ONCE" now)"
# A header that a server sends twice comes as a list.
[ "$(checked "$TWICE" now)" = "[[true,\"$SERVES\"],[false,\"application\\/json, application\\/json\"],[false,\"*, *\"],[true,\"public, max-age=3600\"]]" ] \
	|| fail "the self-check with headers sent twice: $(checked "$TWICE" now)"
# Just after midnight, a cache or the feed file still has the feed that starts yesterday: that is this plugin's feed.
[ "$(checked "$ONCE" '-1 day' | cut -c1-7)" = '[[true,' ] || fail "the self-check when the feed served starts a day earlier: $(checked "$ONCE" '-1 day')"
[ "$(checked "$ONCE" '-3 days' | cut -c1-8)" = '[[false,' ] || fail "the self-check when the feed served is days old: $(checked "$ONCE" '-3 days')"
pass "the self-check reads a header sent twice as one line, and knows its feed when the one served starts a day earlier"
[ "$(wp_php "require_once ABSPATH . 'wp-admin/includes/class-wp-site-health.php'; \$t = WP_Site_Health::get_tests();
	echo isset(\$t['async']['openiqamah']['has_rest'], \$t['async']['openiqamah']['async_direct_test']) && ! isset(\$t['direct']['openiqamah']) ? 'async' : '';")" = async ] \
	|| fail "the Site Health test is asynchronous"
health() { wp_php "wp_set_current_user($1); \$r = rest_do_request(new WP_REST_Request('GET', '/openiqamah/v1/site-health'));
	echo \$r->get_status(), ' ', \$r->is_error() ? '' : \$r->get_data()['test'];"; }
[ "$(health 1)" = "200 openiqamah" ] || fail "Site Health's REST route for an administrator: $(health 1)"
[ "$(health 0)" = "401 " ] || fail "Site Health's REST route for a visitor: $(health 0)"
pass "Site Health runs the self-check asynchronously, over a REST route only those who can view Site Health can call"

# The feed file, for servers that serve /.well-known/ from disk: where it goes depends only on the settings.
[ "$(wp_php 'echo OpenIqamah\Plugin::static_path();')" = "$WP/.well-known/iqamah.json" ] || fail "where the feed file goes"
[ -z "$(wp_php "add_filter('option_siteurl', function () { return '$SITE/wp'; }, 99); echo OpenIqamah\\Plugin::static_path();")" ] \
	|| fail "WordPress in a folder that ABSPATH doesn't end with: no feed file"
save file
[ -f "$WP/.well-known/iqamah.json" ] || fail "the feed file was not written"
validate "$WP/.well-known/iqamah.json" "the feed file"
wp_php "do_action('openiqamah_refresh');" # as cron runs it, from the command line
[ -z "$(find "$WORK" -name iqamah.json -not -path "$WP/.well-known/iqamah.json" -not -name '*.lock')" ] || fail "a feed file elsewhere"
get -D "$WORK/h" -o "$WORK/b" "$SITE/.well-known/iqamah.json"
cmp -s "$WORK/b" "$WP/.well-known/iqamah.json" || fail "the file is the feed"

# A form with more fields than the server reads arrives without its last ones: nothing of it is saved.
save file cut
page=$(get "$SITE/wp-admin/options-general.php?page=openiqamah&settings-updated=true")
grep -q "Nothing was saved" <<<"$page" || fail "a form cut short is not reported"
[ "$(wp_php '$o = get_option("openiqamah_settings"); echo json_encode(array($o["days"], $o["home_link"], $o["static_file"]));')" = '[21,true,true]' ] \
	|| fail "a form cut short changed the settings"
[ -f "$WP/.well-known/iqamah.json" ] || fail "a form cut short removed the feed file"
pass "a settings form cut short by the server's limit on fields saves nothing, and says so"

# The website's files moved to another folder, feed file included: the file is still the plugin's.
wp_php "\$w = get_option('openiqamah_static_file'); \$w['path'] = '$WORK/before/.well-known/iqamah.json'; update_option('openiqamah_static_file', \$w, false);"
[ -z "$(wp_php 'echo OpenIqamah\Plugin::refresh_static_file();')" ] || fail "the feed file after the website moved: $(wp_php 'echo OpenIqamah\Plugin::refresh_static_file();')"
[ "$(wp_php 'echo get_option("openiqamah_static_file")["path"];')" = "$WP/.well-known/iqamah.json" ] || fail "the moved feed file is not known as the plugin's"
# While another request writes the file, this one doesn't wait for long.
LOCK=$(wp_php 'echo OpenIqamah\Plugin::lock_file();')
[ "$LOCK" = "$WP/wp-content/uploads/openiqamah.lock" ] || fail "where the lock file is: $LOCK"
php -r '$f = fopen($argv[1], "c"); flock($f, LOCK_EX); echo "held"; sleep(60);' "$LOCK" >"$WORK/held" &
HOLDER=$!
for _ in 1 2 3 4 5 6 7 8 9 10; do [ -s "$WORK/held" ] && break; sleep 0.2; done
SECONDS=0
message=$(wp_php 'echo OpenIqamah\Plugin::refresh_static_file();')
kill "$HOLDER"
grep -q "Another request is writing the feed file" <<<"$message" && [ "$SECONDS" -lt 15 ] || fail "a held lock: \"$message\" after $SECONDS seconds"
pass "the feed file stays the plugin's when the website moves, and a request never waits long for another to write it"

save nofile
[ ! -e "$WP/.well-known/iqamah.json" ] || fail "the feed file was not removed"
echo '{"someone": "else"}' >"$WP/.well-known/iqamah.json"
save file
grep -q '{"someone": "else"}' "$WP/.well-known/iqamah.json" || fail "a file the plugin didn't write was replaced"
page=$(get "$SITE/wp-admin/options-general.php?page=openiqamah")
grep -q "did not write" <<<"$page" || fail "the page says why there is no feed file"
pass "the feed file is written, removed, and never replaces a file the plugin didn't write"

# Only an administrator's own request takes such a file: as after a database is restored from a backup, when the
# plugin no longer knows the file it wrote. A link is never taken.
n=$(printf '%s' "$page" | nonce openiqamah_replace_file) || fail "the page has no button to replace the file"
replace() { get -o /dev/null -D "$WORK/h" -F "_wpnonce=$1" -F action=openiqamah_replace_file "$SITE/wp-admin/admin-post.php"; }
replace bad
[ "$(status "$WORK/h")" = 403 ] || fail "replacing the file without a valid nonce is refused"
mv "$WP/.well-known/iqamah.json" "$WORK/elsewhere.json"
ln -s "$WORK/elsewhere.json" "$WP/.well-known/iqamah.json"
replace "$n"
[ -L "$WP/.well-known/iqamah.json" ] && grep -q '{"someone": "else"}' "$WORK/elsewhere.json" || fail "a link was replaced, or written through"
rm "$WP/.well-known/iqamah.json"
mv "$WORK/elsewhere.json" "$WP/.well-known/iqamah.json"
replace "$n"
page=$(get "$SITE/wp-admin/options-general.php?page=openiqamah")
grep -q "now holds the feed" <<<"$page" || fail "the page says the file was replaced"
grep -q "did not write" <<<"$page" && fail "the page still says the file is in the way"
validate "$WP/.well-known/iqamah.json" "the feed file that replaced another"
save nofile
[ ! -e "$WP/.well-known/iqamah.json" ] || fail "the feed file that replaced another was not removed"
pass "an administrator can have the plugin replace a file it didn't write; a link is left alone"

# The block and the shortcode.
url=$(wp_php "echo get_permalink(wp_insert_post(array('post_title' => 'Times', 'post_status' => 'publish', 'post_type' => 'page',
	'post_content' => '<!-- wp:openiqamah/times {\"days\":3} /-->' . \"\n\" . '<!-- wp:shortcode -->[openiqamah]<!-- /wp:shortcode -->')));")
page=$(get "$url")
[ "$(grep -o 'class="openiqamah-times"' <<<"$page" | wc -l)" = 2 ] || fail "the block and the shortcode render"
grep -q 'wp-block-openiqamah-times' <<<"$page" || fail "the block's wrapper"
grep -q "Khutbah 1:15" <<<"$page" || fail "the next Jumu'ah"
grep -q '<b>' <<<"$(grep -o '<caption>.*</caption>' <<<"$page")" && fail "markup in the caption"
grep -q '<caption><span dir="auto">' <<<"$page" || fail "the name is isolated from the date next to it"
pass "the block and the shortcode show the times and the next Jumu'ah"

# The home page links to the feed only when the site is https (SPEC 2.2): this one is http.
grep -q 'rel="iqamah"' <<<"$(get "$SITE/")" && fail "an http site links to its feed"
HTTPS="https://127.0.0.1:$PORT"
grep -q "<link rel=\"iqamah\" href=\"$HTTPS/?openiqamah=feed\">" <<<"$(get -H "X-Test-Https: 1" "$SITE/")" || fail "an https site's home page links to its feed"
grep -q 'rel="iqamah"' <<<"$(get -H "X-Test-Https: 1" "$url")" && fail "a page that is not the home page links to the feed"
get -o "$WORK/feed.json" -H "X-Test-Https: 1" "$SITE/.well-known/iqamah.json"
[ "$(json "$WORK/feed.json" '$f["masjid"]["website"]')" = "\"https:\\/\\/127.0.0.1:$PORT\"" ] || fail "an https site is the masjid's website in the feed"
validate "$WORK/feed.json" "the feed of an https site"
pass "the home page links to the feed when the site is https, and only then"

if [ -f "$WP/debug.log" ] && grep -E "PHP (Warning|Notice|Deprecated|Fatal error|Parse error)" "$WP/debug.log" | grep -q "plugins/openiqamah/"; then
	grep "plugins/openiqamah/" "$WP/debug.log" | head -n 10
	fail "PHP reported problems in the plugin"
fi
pass "no PHP warnings, notices or errors from the plugin"

# Deactivated, the feed's address is not the plugin's any more: WordPress answers 404 there, not the home page.
: >"$LOCK"
wp_php "deactivate_plugins('openiqamah/openiqamah.php');
	if (isset(get_option('rewrite_rules')[OpenIqamah\\Plugin::RULE])) { exit(1); }" || fail "deactivating leaves the feed's rewrite rule stored"
get -D "$WORK/h" -o "$WORK/b" "$SITE/.well-known/iqamah.json"
[ "$(status "$WORK/h")" = 404 ] || fail "the feed's address after deactivating answers $(status "$WORK/h")"
pass "deactivating removes the feed's rewrite rule"

wp_php "uninstall_plugin('openiqamah/openiqamah.php');
	foreach (array('openiqamah_settings', 'openiqamah_imported', 'openiqamah_static_file') as \$o) { if (false !== get_option(\$o)) { echo \$o; exit(1); } }
	if (wp_next_scheduled('openiqamah_refresh') || false !== get_transient('openiqamah_rewrite_flushed')) { exit(1); }" || fail "uninstalling leaves something behind"
[ ! -e "$LOCK" ] || fail "uninstalling leaves the lock file"
pass "uninstalling removes everything the plugin stored"
