# MJ Updater

MJ Updater is a PHP library for WordPress plugins and themes. It checks a
configured update service for new releases, exposes available updates in the
WordPress admin, and runs versioned PHP migration handlers when the installed
product version changes.

## Requirements

- PHP 7.4 or later
- WordPress

## Installation

```sh
composer require mjkhajeh/wp-updater
```

Composer's autoloader must be included by your plugin or theme.

## Configure the updater

Create a class extending `MJ\WPUpdater`, set the required product and
option values, and call `run()` while loading your plugin or theme in `init` action hook. Keep option
names unique to your product.

```php
<?php
namespace Acme\MyPlugin\Updates;

use MJ\WPUpdater;

class Update extends WPUpdater {
	public static string $TYPE = 'plugin'; // 'plugin' or 'theme'
	public static string $NAME = 'my-plugin';
	public static string $VERSION = '1.2.0';
	public static string $LAST_UPDATE_OPTION = 'my_plugin_last_updated_version';
	public static string $DIR = __DIR__;
	public static string $UPDATE_DIR = __DIR__ . '/inc/Updates';
	public static string $UPDATE_CLASS = __NAMESPACE__ . '\\V';
	public static string $UPDATE_NOTICE_OPTION = 'my_plugin_update_notice';
	public static string $UPDATE_LOCK_OPTION = 'my_plugin_update_lock';

	// Required for plugins: path to the main plugin file, relative to $DIR.
	public static string $PLUGIN_FILE = 'my-plugin.php';
}

Update::run();
```

For a theme, set `$TYPE` to `'theme'`; `$PLUGIN_FILE` is only used for plugins.
`$UPDATE_DIR` must point to a readable directory containing migration files.
The base class supplies a default update host and changelog URL template. Set
`$HOSTS` and `$CHANGELOG_URL_TEMPLATE` on your subclass to use your own service.

## Configure a custom update host and changelog

Override `$HOSTS` with one or more endpoints. The updater tries them in order
and replaces `%TYPE%`, `%NAME%`, and `%VERSION%` in each URL. Set
`$CHANGELOG_URL_TEMPLATE` to the page that provides the plugin changelog:

```php
public static array $HOSTS = [
	[
		'url' => 'https://updates.example.com/api/check?type=%TYPE%&product=%NAME%&version=%VERSION%',
		'method' => 'GET',
	],
	[
		'url' => 'https://backup-updates.example.com/check?product=%NAME%&version=%VERSION%',
		'method' => 'GET',
	],
];

public static string $CHANGELOG_URL_TEMPLATE =
	'https://example.com/plugins/%NAME%/changelog';
```

The update endpoint must return the JSON format shown below. For plugins,
WordPress requests the changelog URL when the user opens the plugin information
view; the endpoint should return an HTML page.

## Update service response

The checker substitutes `%TYPE%`, `%NAME%`, and `%VERSION%` in the configured
host URL. A successful response is JSON with `need_update` set to a true value,
a newer `version`, and a downloadable `file` URL:

```json
{
  "need_update": true,
  "version": "1.3.0",
  "file": "https://updates.example.com/my-plugin-1.3.0.zip",
  "rtl_url": "https://example.com/my-plugin/changelog",
  "icon": "https://example.com/my-plugin/icon.png"
}
```

`rtl_url` and `icon` are optional. The package URL must be HTTPS and pass
WordPress URL validation (with localhost allowed for development). Responses
that are not successful, do not request an update, contain an invalid version,
or have an invalid package URL are ignored. Hosts can use `GET` by default or
`POST` by setting their `method` to `POST`.

## Add migration handlers

Name migration files `V` followed by the version with dots replaced by
underscores. For example, `V1_3_0.php` is loaded as
`Acme\MyPlugin\Updates\V1_3_0` when `$UPDATE_CLASS` is
`Acme\MyPlugin\Updates\V`. Implement a static `update()` method:

For a normal synchronous migration, omit `$run_in_cron`:

```php
<?php
namespace Acme\MyPlugin\Updates;

class V1_2_0 {
	public static function update(): void {
		// Perform the migration for version 1.2.0.
	}
}
```

For a migration that should run through WP-Cron, set `$run_in_cron`:

```php
<?php
namespace Acme\MyPlugin\Updates;

class V1_3_0 {
	public static bool $run_in_cron = true;
	public static int $cron_delay = 60;

	public static function update(): bool {
		// Return false while the migration needs more work.
		// Return true once the migration is complete.
		return true;
	}
}
```

Set `$run_in_cron` to `true` only for migrations that should run in a
`wp_schedule_single_event()` callback. Other migration files continue to run
synchronously and are considered complete when `update()` returns without
throwing an exception. The cron callback runs only the marked migration; later
migrations are handled by the normal updater on a subsequent request. WordPress
must run WP-Cron for the marked migration to execute. A cron migration can
return `false` to indicate that it is not complete yet; the updater leaves its
version pending and retries it after `$cron_delay` seconds (60 by default).
Set `public static int $cron_delay` in the migration handler to customize the
initial delay and retry interval. Return `true` when complete. For backward
compatibility, a handler that returns nothing is treated as complete.

Handlers run in version order when their version is newer than the last
successfully recorded version and no newer than `$VERSION`. On a fresh
installation, the updater starts from version `1.0.0.0`; handlers are skipped
unless they declare `public static $run_at_install = true`. Keep each migration
safe to run only once, and increment `$VERSION` with each product release.

## Examples

See [`Example/Update.php`](Example/Update.php) for a theme updater subclass and
[`Example/V1_3_5_0.php`](Example/V1_3_5_0.php) for a migration-handler example.

## Other Documents
- [Localization](Localization.md)