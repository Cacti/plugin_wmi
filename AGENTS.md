# AI Coding Agent Instructions

## Priority Guidelines

When generating code for this repository:

1. **Version Compatibility**: This is a Cacti plugin (`wmi`, version 1.0) targeting Cacti 1.2.29+ and PHP 8.2+ (`compat` and `php` in `INFO`). **This plugin is explicitly marked "Development in progress" / NOT fully functional in its own README — treat existing code as a work in progress, not a stable reference.**
2. **Context Files**: Prioritize patterns and standards defined in this file (`AGENTS.md`)
3. **Codebase Patterns**: When context files don't provide specific guidance, scan the codebase for established patterns
4. **Architectural Consistency**: Maintain plugin-based architecture extending Cacti core
5. **Code Quality**: Prioritize security, maintainability, and compatibility in all generated code

## Technology Stack

### Core Technologies
- **PHP**: Compatible with Cacti 1.2.x supported versions
- **Platform**: Cacti Plugin Architecture ("WMI Information Collector")
- **Database**: MySQL/MariaDB
- **WMI**: A native WinRM (WS-Management) over HTTPS client on Linux Cacti servers (`includes/winrm.php`, PHP curl and DOM), or PowerShell/CIM on Windows Cacti servers. There is no `wmic`/DCOM transport.

### Key Dependencies
- Cacti core framework (`api_plugin_*`, `db_*`, `api_plugin_db_add_column()`)
- `script/` external collection scripts, `tests/` test suite

## Project Structure

```
wmi/                 # Repository root (install to plugins/wmi/ in Cacti)
├── script/          # Script-server collection helper scripts
├── templates/       # Data query/graph template XML
├── tests/           # Test suite
├── includes/        # functions.php (core hook callbacks/logic), database.php (schema), linux_wmi.php (client and PowerShell/CIM transport), winrm.php (WinRM HTTPS transport and NTLMv2)
├── poller_wmi.php   # Background poller entry point (CLI)
├── wmi_accounts.php # WMI credential administration
├── wmi_queries.php  # WQL query administration
├── wmi_script.php   # Ad hoc query/tool runner
├── wmi_tools.php    # Diagnostic tools UI
├── INFO             # Plugin metadata (name, version, compat)
├── README.md
└── setup.php        # Plugin install/uninstall/upgrade hooks
```

## Naming Conventions

### Function Names
- **Plugin lifecycle/hook-registration functions** MUST be prefixed `plugin_wmi_`: `plugin_wmi_install()`, `plugin_wmi_uninstall()`, `plugin_wmi_version()`.
- **All other functions** MUST be prefixed `wmi_`: `wmi_poller_bottom()`, `wmi_config_arrays()`, `wmi_api_device_save()`.
- Match the existing prefix used by the function you are editing; do not introduce a third naming scheme.

### Database Tables
Tables use **unprefixed, descriptive names** (not `plugin_wmi_`): `wmi_processes`, `wmi_user_accounts`, `wmi_wql_queries`, `host_template_wmi_query`, `host_wmi_accounts`, `host_wmi_query`, `host_wmi_cache`. Preserve this naming; several tables intentionally extend the core `host*` naming family since they attach WMI config directly to Cacti hosts/host templates.

## Code Style

### Indentation and Formatting
- **Tabs**: Use tabs (not spaces) for indentation throughout all PHP files.
- **Braces**: Opening brace on the same line for functions and control structures.
- **Spacing**: Space after control structure keywords (`if`, `foreach`, `while`).

### File Headers
ALL PHP files MUST include the standard GPL v2 license header used throughout this repository (see `setup.php`), crediting "The Cacti Group".

### JavaScript

- **Scope:** These rules apply to new JavaScript and to the code you are editing. Existing Cacti JavaScript, such as core's shared card library and the plugin dashboard scripts, still uses native DOM APIs heavily. Do not rewrite existing code only to comply. Vendored and third-party libraries are exempt and must not be modified. This includes the libraries bundled with Cacti core (jQuery, jQuery UI, and the other third-party files under `include/js/`).
- In new or edited code, use jQuery for DOM selection and manipulation, and always reference it through the `$` alias, for example `$('#id')`, `$('.class').addClass('active')`, and `$(document).on('click', '.selector', handler)`.
- In new or edited code, do not use native DOM APIs to select or manipulate elements (`document.getElementById()`, `document.querySelector()`/`querySelectorAll()`, `getElementsByClassName()`, `innerHTML`, `classList`, `element.style`, `addEventListener()`, and similar), and do not write the long-form `jQuery(...)` in place of `$`.
- **Untrusted data:** Insert untrusted or user-supplied plain text with `.text()`, and set form control values with `.val()`. Pass untrusted values to `.attr()` only for fixed, inert attributes such as `title`, `alt`, or `aria-label`, with one exception: an untrusted URL may be assigned to `href` on an `<a>` element or `src` on an `<img>` element, but only after it is validated against an allowed scheme (for example `https:` or `http:`, never `javascript:` or `data:`) and, where appropriate, an allowed origin. Never put untrusted values in event-handler attributes (`onclick`, `onerror`, and the other `on*` attributes), `style`, or `srcdoc`, because the browser interprets those values as code. Keep the URLs of scripts, stylesheets, iframes, objects, and form `action` targets under application control. Never build them from untrusted input, because an allowed `https:` scheme does not make the fetched content safe. Use `.html()` only with markup that was already escaped server-side by Cacti's helpers (for example `html_escape()`). `$(el).html(userData)` is the same XSS sink as `innerHTML`.
- **jQuery version:** Use the jQuery bundled with Cacti core. Do not add, vendor, or load from a CDN another copy of jQuery or jQuery UI. Cacti `develop` ships jQuery 4.x and Cacti 1.2.x ships jQuery 3.x, so write code that runs on both. Avoid the APIs removed in jQuery 4, such as `$.trim()`, `$.isArray()`, `$.isFunction()`, `$.isNumeric()`, `$.type()`, `$.parseJSON()`, and `$.now()`. Use native equivalents instead, such as `String.prototype.trim()`, `Array.isArray()`, `typeof`, `JSON.parse()`, and `Date.now()`.

## Security Standards

### Credential Handling
WMI accounts (`wmi_accounts.php`) store credentials used to authenticate to remote Windows hosts. Never log credential values, and never pass them in a process argument or a shell command. The WinRM transport sends them only inside TLS; `kinit` receives the password on standard input. Keep certificate and host name verification on for every WinRM request, keep WinRM HTTPS-only on Linux, and do not add an option to disable either.

### SQL Query Security
Use prepared statements for anything involving variable input:

```php
// CORRECT
db_fetch_assoc_prepared('SELECT * FROM host_wmi_query WHERE host_id = ?', array($host_id));

// WRONG - never do this with request-derived values
db_fetch_row("SELECT * FROM wmi_user_accounts WHERE host_id = $host_id");
```

### Input Validation
Use `get_filter_request_var()` / `get_nfilter_request_var()` for request input; never read `$_GET`/`$_POST` directly.

`get_filter_request_var()` (and its `gfrv()` shorthand, where available) called with only the
`$name` argument (no regex/filter as the 2nd/3rd argument) already validates the value as numeric
and returns it as a **string** -- it does not return an int, and it halts execution if the request
value is not numeric. Because of this, do NOT cast its output to `(int)` when the result is only
used for string output (e.g. `print`/`echo`, string concatenation, embedding in HTML/JS); the cast
is redundant. Only cast when the value is genuinely used in an integer/numeric context (e.g.
arithmetic, strict `===` comparisons).

## Database Operations

### Column Additions
Use `api_plugin_db_add_column()` for adding columns to core tables like `host` (see `plugin_wmi_setup_tables()`), rather than raw `ALTER TABLE`.

## Internationalization

ALL user-facing strings MUST use `__()` with the `'wmi'` text domain.

## Plugin Architecture

### Plugin Hooks
Register all plugin hooks in `plugin_wmi_install()` (`setup.php`):

```php
api_plugin_register_hook('wmi', 'config_arrays',        'wmi_config_arrays',        'setup.php');
api_plugin_register_hook('wmi', 'config_form',          'wmi_config_form',          'setup.php');
api_plugin_register_hook('wmi', 'config_settings',      'wmi_config_settings',      'setup.php');
api_plugin_register_hook('wmi', 'draw_navigation_text', 'wmi_draw_navigation_text', 'setup.php');
api_plugin_register_hook('wmi', 'api_device_save',      'wmi_api_device_save',      'setup.php');
api_plugin_register_hook('wmi', 'data_input_sql_where', 'wmi_data_input_sql_where', 'setup.php');
api_plugin_register_hook('wmi', 'poller_bottom',        'wmi_poller_bottom',        'setup.php');
api_plugin_register_hook('wmi', 'device_template_edit',   'wmi_device_template_edit',   'setup.php');
api_plugin_register_hook('wmi', 'device_template_top',    'wmi_device_template_top',    'setup.php');
api_plugin_register_hook('wmi', 'device_edit_pre_bottom', 'wmi_device_edit_pre_bottom', 'setup.php');
api_plugin_register_hook('wmi', 'api_device_new',         'wmi_api_device_new',         'setup.php');

api_plugin_register_realm('wmi', 'wmi_accounts.php,wmi_queries.php,wmi_tools.php', __('WMI Management', 'wmi'), 1);
```

### Collection Path
Collection is asynchronous relative to normal Cacti polling: results land in `host_wmi_cache`, which graphs/thresholds then read from — do not make graphing code run WMI queries synchronously on the request thread.

## Best Practices

1. Treat this plugin as pre-production; validate changes carefully and call out any known-incomplete behavior in PRs.
2. Never expose WMI credentials in logs, error messages, or client-side output.
3. Preserve the existing `host_wmi_*`/`wmi_*` table naming.
4. Wrap all user-facing strings with `__('text', 'wmi')`.

## Common Pitfalls to Avoid

```php
// WRONG - shelling out to a WMI client or turning off TLS verification
exec('wmic -U ' . $user . '%' . $pass . ' //' . $host . ' "' . $query . '"');
curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);

// CORRECT - run queries through Linux_WMI and its transport
$wmi          = new Linux_WMI($host_id);
$wmi->command = $query;
$rows         = $wmi->fetch();
```

## Version Control

Document all changes in `CHANGELOG.md`; use descriptive commit messages referencing issue/PR numbers when applicable.

## CI & Dependency Baselines

- Do not commit a `composer.json` or `composer.lock` in this plugin's own repo root — the shared CI workflow installs Pest/dev dependencies into Cacti's own Composer-managed vendor tree (checked out alongside the plugin). Use Cacti's `composer.json`, not a plugin-local one.
- For local PHPStan and PHP-CS-Fixer checks, use Cacti core's configuration and target this plugin's directory. Keep the configuration files in the core checkout.
- Prefer Cacti's `cacti_count()`/`cacti_sizeof()` wrappers over the raw `count()`/`sizeof()` builtins in new or edited code.

## Internationalization (i18n)

- Translatable strings are managed with GNU gettext via `locales/build_gettext.sh`. `locales/po/cacti.pot` is the source template; Weblate owns syncing the per-language `.po`/`.mo` files from it.
- **Never commit the per-language `.po` or compiled `.mo` files** (`locales/po/*.po`, `locales/LC_MESSAGES/*.mo`) in a plugin PR. Weblate is the sole owner of those catalogs, and regenerating them here produces spurious diffs and merge conflicts. `locales/po/cacti.pot` is the ONLY translation artifact a PR may add or modify.
- When a pull request adds or changes a string wrapped in `__()`/`__n()`/`__esc()`/`__x()`/`__xn()`/`__gettext()`, run `locales/build_gettext.sh` before pushing and stage `locales/po/cacti.pot` only. `build_gettext.sh` also rewrites the `.po`/`.mo` files as a side effect; revert those before committing (`git checkout -- locales/po/*.po locales/LC_MESSAGES`), or run only the `xgettext` step that targets `cacti.pot`.

## References

- [Cacti main repo](https://github.com/Cacti/cacti/tree/1.2.x)
- [Cacti Documentation](https://www.github.com/Cacti/documentation)
- `README.md` for feature descriptions
- `CHANGELOG.md` for version history

## Security & Quality Conventions

These conventions apply across the Cacti plugin fleet and should be followed whenever touching
existing code or adding new code, not just in dedicated cleanup passes:

- **No hardcoded third-party hosts.** Never hardcode a third-party IP address, hostname, or URL
  in plugin code (even for tooling/download helpers). Expose it as a plugin setting instead, with
  secure-by-default values (e.g. an SSL-verification setting that defaults to verify-on).
- **Prepared statements over `db_qstr()`.** Build dynamic `WHERE` clauses using the
  `$sql_where`/`$sql_params` prepared-statement pattern, not string concatenation via `db_qstr()`.
- **Use `html_escape_request_var()`.** Prefer it over the `html_escape(get_request_var(...))` call
  chain.
- **Harden `unserialize()`.** Always pass `['allowed_classes' => false]` as the second argument.
- **i18n text domain.** Every `__()`/`__esc()` call must include this plugin's text domain as the
  final argument, except when deliberately comparing against a literal, untranslated Cacti-core
  label.
- **Plugin table-creation API.** Use `api_plugin_db_table_create()` for creating new tables and
  `api_plugin_db_add_column()` for adding columns (both from Cacti core's `lib/plugins.php`)
  instead of raw `CREATE TABLE`/`ALTER TABLE ... ADD COLUMN`.
  - `api_plugin_db_add_column()` is genuinely idempotent (checks column existence, adds only if
    missing) - safe to call unconditionally from both the install and upgrade paths.
  - `api_plugin_db_table_create()` is create-only: once the table exists it's a complete no-op,
    so it will NOT retrofit new/changed keys, indexes, or other structural changes onto an
    existing table. Use it for the install path only.
  - For structural changes to a table that may already exist (new/changed keys, indexes,
    engine, etc.), there is no dedicated plugin API yet - until one exists, call Cacti core's
    `db_update_table($table, $data)` directly (`lib/database.php`) in the upgrade path. It diffs
    the schema array against the live table and issues one combined `ALTER TABLE` for all
    detected changes.
- **PHPDoc shape.** Every function gets a PHPDoc block: a one-line description, a blank comment
  line, `@param` lines, a blank comment line, then `@return`. Infer parameter/return types from
  actual usage; don't change the function's real type-hints in the same pass (let static analysis
  flag mismatches separately). Skip vendored third-party library files.

## File manifest & upgrade pruning

The plugin ships a root `manifest.json` with three arrays: `tombstones` (files/directories older versions shipped that have since moved or been removed), `expected` (the top-level files and directories that ship today, directories written with a trailing `/`), and `whitelist` (paths holding user data that must never be touched). Keep `expected` current: CI runs `tests/bin/validate-manifest.php`, which fails on any drift between `expected` and the real top-level tree (it ignores `tests/`, `phpunit.xml`, `.git*`, `.md*`, and whitelisted paths). Custom customer CSS/theme files belong in `expected`, and stylesheets live in `css/` (not `themes/`). On upgrade, `wmi_prune_files()` deletes the tombstoned paths, the dev-only `tests/` tree, and the `phpunit.xml` test config, leaves `whitelist`, `.git*`, and `.md*` alone, and logs (without removing) any top-level entry the manifest does not account for. As a safety measure it refuses any tombstone that resolves outside the plugin directory (a tampered manifest.json) and logs a warning for any file or directory it cannot remove. When you move or delete a shipped file, add its old path to `tombstones` and update `expected` in the same change.
