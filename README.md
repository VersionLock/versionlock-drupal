# VersionLock

Reports this site's dependencies to [VersionLock](https://versionlock.com),
which tells you which of them have known vulnerabilities, are outdated or have
reached end of life. VersionLock checks Drupal security advisories and the
advisories of every Composer package.

## What it sends

- `composer.lock`. Without one, it sends the installed drupal.org projects and
  their versions.
- Drupal core, PHP, database and web server versions.

It sends nothing else. VersionLock parses the lockfile and does not keep the
file.

## When it sends

- Daily from cron, and sooner when anything above changes.
- After `drush deploy`.
- After a module is installed or uninstalled.

## Setup

1. `composer require drupal/versionlock && drush en versionlock`
2. In VersionLock, add the site and copy its token.
3. In `settings.php` (or set `VERSIONLOCK_TOKEN`):

   ```php
   $settings['versionlock']['token'] = 'vls_…';
   ```

Optional settings:

```php
$settings['versionlock']['endpoint'] = 'https://versionlock.com/api/v1';
// Relative to the project root, where composer.json is.
$settings['versionlock']['files'] = ['composer.lock'];
$settings['versionlock']['root'] = '/var/www/html';
```

## Seeing the result

- **Reports → VersionLock**: what is sent, the last result and a **Send now**
  button. It requires the *Administer VersionLock reporting* permission.
- **Reports → Status report**: open vulnerabilities by severity.
- `drush versionlock:send --wait=30` sends a snapshot and prints the result.
- `drush versionlock:status` prints the last result.
- `drush versionlock:payload` prints what would be sent.

Requires Drupal 10.3 or later and PHP 8.1 or later.
