## ChangeLog

--- develop ---

* issue#91: Add the missing tables and columns, migrate the settings and record the new version on the next page load on the main server after the files of an installed plugin are replaced. Files from earlier releases are not removed by this step
* issue#91: Do not block Device saves while the WMI account binding column is missing
* issue#91: Confirm the WMI accounts assigned before the hostname binding existed only when its column is added, not on every later upgrade
* issue#88: Return the value from `script/wmi-script.php` so the script server passes it to the poller
* issue#88: List the values of the query's primary key for the `index` command, not the column named `Name`
* issue#88: Do not run disabled queries, and poll a device again as soon as it recovers from being down, keeping the Last Poll time while it is down
* issue#88: Honour the Enable WMI Data Collection setting; it had no effect before, so a site that had it off stops collecting after the upgrade
* issue#88: Keep the cached values when the database refuses new ones, and do not wait up to an hour for a collector that was killed
* issue#88: Remove the cached values and query history of deleted devices; an installed plugin registers the hook on the next request, without a manual step
* issue#88: Remove the Has Graphs checkbox, which filtered nothing, and encode the search text on the Accounts and Queries pages
* issue#79: Answer 403 instead of 500 for the script directory on Apache 2.4 without mod_access_compat
* issue#84: Discover WMI tests by directory, including empty and custom separators, optional core helpers and standalone endpoint validation
* issue#84: Add core-decoupling helpers (`includes/core_compat.php`, `includes/Wmi/WmiToolkit.php`) as groundwork; no page, poller or transport calls them yet. The WinRM endpoint scheme comes from the port or an explicit `use_ssl`, never from `verify_tls`, the transport command check requires an absolute executable path, and a `sql_save()` result of 0 is a failure

--- 2.0.2 ---

* issue#76: Log the required and running PHP versions without a formatting error when installation, activation or upgrade is refused

--- 2.0.1 ---

* issue#72: Declare the Cacti and PHP versions the plugin needs: `INFO` now says `compat = 1.2.29` (was 1.1.4, which cannot run on PHP 8.2) and `php = 8.2`, and `setup.php` refuses to install, upgrade or enable the plugin on an older PHP with a translated message in the Cacti log, as Thold does

--- 2.0 ---

* security: Stop granting the Template Editor role the WMI account management and live Query Tool pages; only query definition (`wmi_queries.php`) is added to that role, and credentials and the Query Tool stay behind the WMI Management realm (GHSA-qfvm-j32g-cxr8)
* security: Escape WMI account, query and Query Tool output, including column names and values returned by a monitored host, so device-supplied or stored data can no longer change page markup (GHSA-hrvp-26p8-fmp4)
* security: Remove the shell from data collection: the Linux collector no longer builds a `wmic` command line from the device hostname and query namespace, so those fields can no longer affect commands run on the Cacti server (GHSA-f3pm-qc7h-qc6x, issue#5)
* security: Collect from a Linux Cacti server over WinRM HTTPS only, with the certificate and host name always verified, credentials sent only inside TLS (never in a process argument, file or log), NTLMv2 bound to the TLS certificate (Extended Protection channel binding), SOAP responses with a document type declaration refused and every response bounded in size and time
* security: Restrict `decode()` unserialize with `allowed_classes` to block PHP object injection (issue#5)
* security: Let only users with the WMI Management realm attach a WMI account to a device, and bind the account to the hostname they confirmed (`host.wmi_account_host`); the collector and script-server scripts refuse an account whose device hostname has changed by any route, including Cacti's bulk Change Device Options (a WMI manager's bulk change of the account or hostname confirms the new binding), and the script-server scripts send a device's account only to its confirmed hostname, so a device editor can no longer make the poller send stored credentials to a host of their choosing
* security: Require POST, and so Cacti's CSRF token, to delete WMI accounts and queries and to link or unlink WMI queries on a Device Template
* security: End `kinit` option parsing before the account principal so a user name cannot be read as `kinit` options
* security: Bind the remaining interpolated SQL as prepared statements in `includes/functions.php`, `poller_wmi.php` and `script/wmi-script.php`
* security: Run the WMI Query Tool query action only for POST requests so credentials stay out of URLs, access logs and browser history
* security: Stop keeping the Query Tool password in the session and echoing it back into the form
* security: Add a version-safe CSP nonce (`plugin_wmi_csp_nonce()`) to every inline `<script>` tag so pages stay compatible with Cacti's Content-Security-Policy nonce enforcement, while falling back cleanly on older Cacti releases that lack the `CactiSecureHeaders` class
* security: Replace the confirmation pages' inline `onClick='cactiReturnTo()'` Cancel buttons with the CSP-safe `cactiReturnTo` class, and move the WMI Accounts and Queries filter rows selects' inline onChange handlers into the ready block, so the pages no longer trip Cacti's Content-Security-Policy script-src-attr directive
* issue#51: Rewrite the README so each statement matches the code: requirements, install, upgrade and uninstall, transports, WinRM setup on Linux, pages, settings, poller options, tables, script server template, translations and development commands; move the 1.1 and 1.0 entries from the README to this file
* issue#54: Refresh `locales/po/cacti.pot` to match current PHP source strings and remove orphan `locales/LC_MESSAGES/ka.mo`
* issue#61: Batch permission changes in plugin CI and fail the log check when the Cacti log is missing or unreadable
* issue#63: Require PHP 8.2 or later to install, enable or upgrade the WMI plugin, and use PHP 8.2 idioms throughout
* issue: Index cached WMI rows by every column of a comma separated primary key, keep composite indexes distinct, and stop overwriting multi-row results
* issue: Purge WMI cache rows the device stopped returning, keep the existing rows when a query fails, and clear stale cache values after a successful empty result
* issue: Expire stale `wmi_processes` lock rows and stop the master poller waiting indefinitely for collectors that died
* issue: Use the default of 10 concurrent WMI collectors when the setting is empty instead of waiting forever
* issue: Record the WMI query start time from the database clock so devices are not polled again every cycle when PHP and the database use different time zones
* issue: Log the reason a WMI query failed during polling, and keep a bounded error summary, consecutive failure count and timeout count per device and query
* issue: Validate the Query Tool host as an IPv4 address, an IPv6 address or an RFC 1123 host name; the old check refused IPv6, short names and longer top level labels and was never called
* issue: Reject WMI account saves with a mismatched, missing or oversized password instead of saving a partial account
* issue: Count all matching rows for the WMI Queries and Accounts pagers
* issue: Fix the form action of the remove WMI Query confirmation on the Device Template page
* issue: Fix the breadcrumb parents of the Edit WMI Account and WMI Query Tool pages so the account edit page no longer fails on Cacti develop
* issue: Point the script-server resource and its scripts at the files that exist and load Cacti from where it is
* issue: PHPStan level 8 typing pass: fix an incorrect script_path/script_function in the exported WMI query resource XML, restrictive drp_action/menu-index guards in `wmi_accounts.php` and `wmi_queries.php`, unguarded array offset accesses on database results, and `html_start_box()` argument-type mismatches
* issue: `json_encode` the JavaScript dialog titles, fix hi-IN plurals and strip he-IL bidi overrides
* issue: Replace the Query Tool's DCOM setup help with WinRM HTTPS setup guidance and current Microsoft documentation links
* issue: Cover the collector, the poller, the console pages, the Device Template hook and the script-server scripts with end-to-end tests against a real Cacti install and a stand-in WinRM HTTPS listener; enforce 100% coverage of changed lines in CI, including lines only the end-to-end runs reach
* issue: Pin the CI database image and shared test dependencies, disable persisted checkout credentials, limit workflow permissions and runtime, measure coverage with xdebug, and harmonize the CI workflow, issue/PR templates and PHP-compatibility tests with the shared Cacti plugin baseline
* feature#50: Add a native WinRM (WS-Management) transport for Linux Cacti servers: WQL over HTTPS (port 5986 by default) with Negotiate (NTLMv2), Kerberos (a ticket for the account is obtained with `kinit` into a private credential cache) or Basic authentication, per-account or server-wide transport settings, clear connection, certificate, authentication, timeout and WMI fault messages, and no external client
* feature: Remove the Linux `wmic` (DCOM) transport and its WMI Client (wmic) Path setting. A Linux Cacti server now collects only over WinRM HTTPS; HTTPS becomes the default on install and on upgrade unless it was already set
* feature: Add a WinRM CA Certificate File setting for trusting the WinRM HTTPS certificates of Windows hosts without changing the system trust store
* feature: Add a PowerShell/CIM transport for Windows Cacti servers, chosen automatically from the Cacti server operating system
* feature: Add per-account WinRM overrides (HTTPS, port, authentication), native PDH performance counter collection on Windows Cacti servers, poll health summaries on the WMI Queries page, and bounded WMI response sizes
* feature: Add Bosnian (bs-BA), Croatian (hr-HR), Serbian (sr-RS) and 15 African locales matching Cacti core

--- 1.1 ---

* issue#1: PHP and SQL backtrace when deleting stored WMI queries or credentials
* issue#2: Issues with passwords containing unescaped special chars

--- 1.0 ---

* feature: Initial Support for Cacti 1.0
