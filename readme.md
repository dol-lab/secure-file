# Secure File
This is not your standard plug & play plugin, you need to do some manual modifications.

Wordpress does not normally restrict the access to files (it did, a very long time ago). This plugin creates a way to do it, without sacrificing too much performance.
The basic idea is to give every user a key (via. cookies) for a specific folder in the uploads directory, which is valid for a certain time. This way we don't have to load the whole WordPress environment for each file request, but just check the key (and give it to a user if she or he is allowed to access). WP saves files in a path like /uploads/BLOG_ID/YEAR/MONTH/... So you can limit by blog ids or by a year, a month, ...

ℹ WordPress handles uploads for the main_site( blog_id = 1) differently than every other blog.
Instead of putting uploads in `uploads/sites/1/year/...` it puts them directly in the uploads folder like `uploads/year/...`

ℹ To avoid loading WordPress for every file and still have the correct mime-types for files, we use [thephpleague/mime-type-detection](https://github.com/thephpleague/mime-type-detection) for checking mime-types. They are not connected to anything you have set up in WordPress.

🚨 This plugin changes the upload path of newly uploaded files in the main_site (to a subdirectory). You might want to move your old files to the new place.



## Prerequisites

* PHP >= 8.1

## Setup

You first need to direct file requests to php either via nginx of apache (depending on the server software you are using).(Check out [the config](https://github.com/dol-lab/trellis/blob/master/nginx-includes/all/secure-file.conf.j2) for [trellis](https://roots.io/trellis/)).

**Nginx** in /etc/nginx/sites-available/spaces.conf:

``` nginx
if (-e $request_filename) {
  # (?s): without it a name with a line break skips the rewrite and is served unchecked.
  rewrite (?s)^(/[_\-0-9a-z]+)?/uploads/(.+)$ /wp-config.php?sfile=$2&sfile_x_accel=1 last;
}

location @sfile {
  set $sfile_vary Cookie;
  try_files $upstream_http_x_sfile_path =404;
}
set $sfile_vary "";
add_header Vary $sfile_vary;
```

`sfile_x_accel=1` and `@sfile` let nginx send the files PHP lets through (see "nginx sends the file"). Without both, PHP sends them itself.

**Apache** in .htaccess:

``` apacheconf
RewriteRule (?s)^([_0-9a-zA-Z-]+/)?uploads/(.+) wp-config.php?sfile=$2 [B,L]
```

`(?s)` lets `.` match a line break (a name with one would otherwise skip the rule and be served unchecked), `B` escapes the name, so `&` or `#` in it stay part of `sfile`.

The above redirect files to wp-config.php, where the plugin is referenced. It needs to be the wp-config.php, otherwise WordPress loads and we loose lots of performance.

Add the following to your wp-config.php before `require_once( ABSPATH . 'wp-settings.php' );` .

``` php
define('FILE_SALT', 'add your own here!');
if ( ! empty( WP_PLUGIN_DIR ) ) {
	if ( defined( 'WP_PLUGIN_DIR' ) && file_exists( WP_PLUGIN_DIR . '/secure-file/get-file.php' ) ) {
		require_once WP_PLUGIN_DIR . '/secure-file/get-file.php';
	} else {
		die( 'The file-security plugin does not exist, yet it is referenced in wp-config.php.' );
	}
}
```

Now write a plugin and customize your access-rules (this has the full WordPress context and is only loaded, if the user does not have access).

``` php
add_filter( 'secure_file_cookie', 'my_file_security', 10, 4 );

function my_file_security( $args, $file_url, $is_logged_in, $current_user ) {
	$dir  = $args['dir'];
	$mins = $args['valid_minutes'];
	$file = $args['file']; // the requested file name, e.g. 'thesis.pdf'.
	$root = $dir[0]; // the first folder under the uploads folder.

	if ( 'sites' === $root ) { // we only check for blog access.
		$blog_id = intval( $dir[1] );
		if ( $blog_id > 0 ) { // we have a valid blog id.
			if ( ! $is_logged_in ) { // user is not logged in.
				if ( ssf_is_blog_public( $blog_id ) ) { // we are in a public blog.
					$args['message']    = 'User is not logged in but the blog is public.
						Files for this blog are accessible.';
					$args['can_access'] = true;
					$args['dir']        = array_slice( $dir, 0, 2 ); // access all files in this blog. [sites, blogid].
				} else { // don't allow access to non-public blogs for non-logged in users.
					$args['message']    = '
						You are not logged in and the blog (where this file was uploaded) is not public.
						' . ssf_make_login_link( $file_url ) . '
					';
					$args['can_access'] = false;
				}
			} else { // user is logged in.
				$args['message']    = 'User is logged in and can access all files under /sites for now.';
				$args['can_access'] = true;

				/**
				 * Allows everybody to accesss all sites.
				 * The cookie will be named pv_sites.
				 */
				$args['dir']        = array_slice( $dir, 0, 1 );
			}
		} else { // something is wrong with the blog structure.
			$args['message']    = 'Sorry. Something is odd about this file. Please contact and admin.';
			$args['can_access'] = false;
		}
	}
	return $args;
}

```

### Deciding per file instead of per folder

The cookie is the whole point of this plugin: once issued it unlocks its folder without
loading WordPress. That only works while access is a property of the folder.

When the answer depends on the single file — a per-record permission, a consent flag, an
expiry date — return `'valid_minutes' => 0`. No cookie is written and the filter runs
again on the next request, WordPress boot included. Use `$args['file']` to know which
file was asked for; `$args['dir']` never contains it.

``` php
$args['can_access']    = my_record_allows( $args['dir'], $args['file'] );
$args['valid_minutes'] = 0; // never cache this in a folder cookie.
```

## The cookie

One cookie per granted folder: `pv_` and the folder's segments joined by `_` (`pv_sites_123` unlocks `uploads/sites/123/`), path `/`, `HttpOnly`, `SameSite=Strict`. Its value is `<expiry>.<signature>`, about 35 bytes: HMAC-SHA256 over owner, cookie name and expiry, keyed by `FILE_SALT` and cut to 128 bits. Nothing in it is secret, so it is signed, not encrypted. The owner is the username and session token of the `wordpress_logged_in_*` cookie (`anon` without one), read without checking that cookie, which needs the database. So a folder cookie works only next to the login cookie it was minted with: it stops working once someone logs in again, and a stolen one is useless next to a hand-made login cookie that only names its user. A session ended elsewhere still opens the folder until the cookie expires, as the fast path cannot ask the database; logout deletes all `pv_` cookies. Changing `FILE_SALT` invalidates every cookie, each costs one WordPress boot to replace.

Only a folder whose segments are letters, digits and `-` gets a cookie. `_` joins the segments, and PHP reads `.`, space and `[` in a cookie name as `_` (or an array), so `exports/1_2` and `exports/1.2` would share a name with `exports/1/2`. A filter granting such a folder still grants the request, just without a cookie; lookups skip such folders and try their parents.

Access is decided on the resolved path: `..` and symlinks are resolved first, so the folders checked are the folders the file is served from, and anything outside the uploads directory is refused.

## What a refused request looks like

The answer follows the request. A refusal (or a missing file) is an error page, except for
image extensions (jpg, jpeg, png, gif, webp, avif, bmp): a sentence inside an `<img>` tag
is just a broken icon, so those get a picture with the padlock, the status code and the
same message, drawn as SVG per request (`SFile_Error_Image`, ~1 KB). Status stays real
(403/404), `Cache-Control: no-store` keeps a refusal from outliving its reason.

To serve your own file instead (branded, or raster for clients without SVG), define it in
`wp-config.php`. A filter is no option, refusals happen before WordPress is loaded.

``` php
define( 'SFILE_ERROR_IMAGE', WP_CONTENT_DIR . '/no-access.png' );
```

It is served as-is, without a message. If it is unreadable, the generated image is used.

## Responses

- The type comes from the extension ([thephpleague/mime-type-detection](https://github.com/thephpleague/mime-type-detection)), an unknown one is sent as `application/octet-stream`.
- HTML, XHTML, SVG and XML get `Content-Security-Policy: sandbox`. Opened directly, an uploaded file would otherwise run its scripts as the site; sandboxed it has an origin of its own and no scripts. In an `<img>` or as a download nothing changes.
- One byte range per request is served (`bytes=a-b`, `a-`, `-n`, with `If-Range`). Several ranges or an invalid one get the whole file, a range outside the file a 416. Where nginx sends the file, it answers several ranges with a multipart 206 and an invalid one with 416.

## nginx sends the file

With the nginx setup above, PHP only decides: it answers a file it lets through with `X-Accel-Redirect: @sfile` and the file's path below the document root in `X-Sfile-Path`, and nginx sends the file from `@sfile` (ranges, conditional requests, no PHP worker held for the transfer). PHP needs no configuration for this: the rewrite's `sfile_x_accel=1` says the server has `@sfile`. Without it (Apache, nginx without that location) or with uploads outside the document root, PHP sends the file itself. A client adding `sfile_x_accel` to its own URL only changes who sends its own file, as the location name is fixed.

- `@sfile` is a named location: an internal redirect to a URI would run the server's (multisite) rewrites again.
- Of PHP's headers nginx keeps only `Content-Type`, `Cache-Control` and `Set-Cookie`. `Vary: Cookie` comes from the server-level `add_header Vary $sfile_vary`, as an `add_header` inside the location would drop the server's others (nosniff, HSTS).
- PHP keeps what nginx would send wrong (`ServeFile::can_x_accel()`): types that need `Content-Security-Policy: sandbox`, refusal placeholders, and paths a header cannot carry (control characters, a trailing space).

## Caching

A served file is cached by the browser only (`private`, `Vary: Cookie`: access depends on the cookie), with `ETag` (`"<mtime>-<size>"` in hex, as nginx makes it) and `Last-Modified` for a cheap 304 once it is stale. How long it stays fresh depends on the URL:

- **Versioned** (`file.pdf?v=<anything>`): a year, `immutable`. Whoever renders the URL must change `v` when the file changes, e.g. to its modification time.
- **Bare** (`file.pdf`): an hour (`ServeFile::MAX_AGE`). URLs written into post content have no version, so a file replaced under the same name shows stale for at most that long.

Every request, a 304 included, is a PHP request (the cookie check, and WordPress whenever the cookie has expired), so revalidating on every view (`no-cache`) would cost one PHP request per file per page view. Where nginx sends the file, it makes `ETag` and `Last-Modified` the same way and answers the 304 itself, after PHP's access check. `v` is read from `REQUEST_URI`, as the rewrite to `?sfile=` drops the original query from `$_GET`.

## Tests

`tests/` covers what runs before WordPress: ranges, `If-None-Match`/`If-Modified-Since`, types, the cookie (signature, expiry, names, lookup) and path resolution (`..`, symlinks, NUL bytes). It needs neither WordPress nor a database, only PHPUnit 9:

```sh
phpunit   # from the plugin directory; phpunit.xml.dist loads tests/bootstrap.php
```

The functions under test are static and take the request values as arguments; the instance methods read `$_SERVER`/`$_COOKIE` and call them. A new check before WordPress goes into such a function, with its test.

`tests/http/` sends real requests to a running site, through the server rewrite and the filter: the cookie round trip, refusals, ranges, conditional requests, types and paths as a browser sees them. It runs only when named, on a development site, where `wp` reaches it:

```sh
phpunit --testsuite http   # SFILE_TEST_WP: the wp-cli command (default `wp`); SFILE_TEST_URL: the site's origin, if the test reaches it under another name
```

`Test_Http_Php` runs the same tests with `sfile_x_accel=0`, so PHP's own sending stays covered on a server where nginx sends the files; tests whose answer differs between the two branch on `sent_by_nginx()`. It brings its own fixtures (`tests/http/fixtures.php`, through wp-cli): files under `uploads/sfile-http-test/`, a user, and a mu-plugin granting those folders (`fixture-filter.php`, copied in for the run). Teardown removes all three; a run that died halfway is cleaned up by the next one, or by `wp eval-file tests/http/fixtures.php teardown`.

## Ideas

 * Automatically write a random salt to file on installation (via.[WP-Api](https://api.wordpress.org/secret-key/1.1/salt/))
 * Write performance tests (with [siege](http://www.joedog.org/siege-home)?).


## Questions

* Should public blogs live in a different directory? Do you receive a cookie for public ones? This would reduce key-wear to logged in users.
* What about cookie limits?  http://browsercookielimits.squawky.net/
* What do we do with other files in uploads folder?
* Have the same output for: file does not exist and not allowed?
