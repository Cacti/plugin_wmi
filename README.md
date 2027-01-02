# Cacti WMI Plugin for Windows Devices

The WMI Plugin queries Windows devices over WMI from the Cacti poller. It runs
asynchronously to the Cacti data collection and stores the results in cache
tables. A Linux Cacti server collects over WinRM (WS-Management) using HTTPS;
a Windows Cacti server uses PowerShell and CIM (see Transports below).

> **Version 2.0 removes the Linux `wmic` (DCOM) client.** Linux Cacti servers
> must reach every Windows device over WinRM HTTPS. Plan the WinRM setup in
> [WinRM setup for a Linux Cacti server](#winrm-setup-for-a-linux-cacti-server)
> before upgrading.

### WARNING: Development in progress

This plugin is NOT fully functional.  It should not be used on production
systems.  Use at your own risk!

## Versions and compatibility

This README describes the `develop` source branch.

| Code | Plugin version | Minimum Cacti declared in `INFO` |
| --- | --- | --- |
| [2.0.2 release](https://github.com/Cacti/plugin_wmi/releases/tag/v2.0.2) | 2.0.2 | 1.2.29 |
| [2.0.1 release](https://github.com/Cacti/plugin_wmi/releases/tag/v2.0.1) | 2.0.1 | 1.2.29 |
| [Source branch](https://github.com/Cacti/plugin_wmi/blob/develop/INFO) | 2.0.2 | 1.2.29 |

2.0.2 is the current release; 2.0 was the first published release since 1.1.
Follow the development caveats and requirements in this README before
deployment.

Install this plugin in **`<cacti-root>/plugins/wmi`**, using the directory
name `wmi` rather than `plugin_wmi`.

See [CHANGELOG.md](https://github.com/Cacti/plugin_wmi/blob/develop/CHANGELOG.md) for the version history.

## Requirements

- PHP 8.2 or newer (`php` in `INFO`).  `setup.php` refuses to install, upgrade
  or enable the plugin on an older PHP and logs why.  The CI matrix runs PHP 8.2 through 8.5, with a
  non-blocking PHP 8.6 experimental job.  Cacti's own requirement can be
  higher: the current 1.2.x branch needs PHP 8.2 and Cacti develop needs 8.3.
- Cacti 1.2.29 or later in the 1.2 series (`compat` in `INFO`), the same floor
  as the other Cacti plugins.  Every core function and hook the plugin calls
  exists in Cacti 1.2.24, except `auth_augment_roles()`, which the plugin calls
  only when it exists.  Cacti's PHP 8.2 fixes landed in 1.2.23 and 1.2.24.
  Installing, enabling, disabling and uninstalling the plugin, and
  opening its pages, were run on Cacti 1.2.31, the 1.2.x
  branch (1.2.32) and Cacti develop (1.3.0).  Nothing was run on other
  releases.  CI runs against the 1.2.x branch.
- The MariaDB or MySQL server Cacti already uses.  One of the plugin's tables,
  `wmi_processes`, uses the MEMORY engine.
- For a Linux Cacti server: the PHP `curl` and `dom` extensions (curl built
  with OpenSSL, as every distribution ships it), and for Kerberos only, PHP
  curl with GSS-API support plus the MIT Kerberos client tools (`kinit`, from
  `krb5-workstation` or `krb5-user`).  No other WMI client is needed.
- For a Windows Cacti server, PowerShell.
- Windows devices that accept WinRM: an HTTPS listener for a Linux Cacti
  server (see [WinRM setup for a Linux Cacti server](#winrm-setup-for-a-linux-cacti-server)).

## Known issues

The account-edit and Query Tool breadcrumb mappings have been corrected in this
branch. The development warning above remains in effect. Review the transport
requirements and limitations below before testing against Windows targets.

## Cacti compatibility

The Cancel buttons on the plugin's confirmation pages use the `cactiReturnTo`
class.  Cacti 1.2.31 and the current 1.2.x branch bind a click handler to that
class in `include/layout.js`.  Earlier releases, and Cacti develop, do not.  On
those, add the function below to the `applySkin()` function in
`include/layout.js` so the buttons work:

```js
$(document).off('click.cactiReturnTo', '.cactiReturnTo')
    .on('click.cactiReturnTo', '.cactiReturnTo', function(event) {
        event.preventDefault();
        cactiReturnTo($(this).attr('data-url'));
    });
```

## Installation

Copy the plugin directory into Cacti's `plugins` directory and name it `wmi`;
the plugin loads its files from `plugins/wmi`.  Then open Console >
Configuration > Plugins and Install and Enable the plugin, or run from the
Cacti directory:

```
php cli/plugin_manage.php --plugin=wmi --install --enable
```

Installing creates seven tables (see Tables), adds a `wmi_account` column to
Cacti's `host` table, registers the WMI Management realm and the plugin's
hooks, and adds two data input methods, `Get WMI Data` and `Get WMI Data
(Indexed)`.

On a Linux Cacti server, prepare WinRM HTTPS on the Windows devices and the
Cacti server before adding devices; see
[WinRM setup for a Linux Cacti server](#winrm-setup-for-a-linux-cacti-server).

## Upgrade

Replace the plugin files.  On the next page load on the main Cacti server, the
plugin sees that its version differs from the installed one, adds the tables and
columns it is missing, migrates its settings and records the new version.  It
does not wait for the Cacti database audit/upgrade.  The database user needs
permission to alter tables.  A disabled plugin is upgraded once it is enabled.
When the upgrade adds the column that ties a WMI account to a hostname, it
confirms each device's account for the hostname the device has at that time.

Upgrading to 2.0 from an earlier version on a Linux Cacti server:

- The `wmic` transport and its **WMI Client (wmic) Path** setting
  (`path_wmi`) are removed; the upgrade deletes the setting.  Uninstall the
  `wmic` package if nothing else uses it.
- Queries run over WinRM HTTPS.  Configure every Windows device first
  ([WinRM setup](#winrm-setup-for-a-linux-cacti-server)); devices that only
  answered DCOM fail with a connection error until they do.
- **Use WinRM over HTTPS** is turned on by the upgrade unless it was already
  saved.  If it was saved as off, or an account is set to **HTTP**, those
  queries fail with `WinRM from a Linux Cacti server requires HTTPS` until
  HTTPS is selected.
- `PDH` counter queries need a Windows Cacti server.  On Linux, query the
  `Win32_PerfFormattedData_*` classes with WQL instead.

Files that a newer release no longer ships (`functions.php`
and `linux_wmi.php` in the plugin root, listed under `tombstones` in
`manifest.json`) are not removed; delete them by hand.

## Disable and uninstall

Disabling the plugin keeps its tables and data.  Uninstalling it drops the
seven tables, removes the `wmi_account` column from `host`, and removes the
plugin's hooks and its realm.  It also deletes the graphs and data sources
that use the two WMI data input methods.  The two data input methods
themselves remain in Cacti.  Installing again creates a new realm, so check
the permissions of users other than admin.

## Transports

Each query runs through a transport, chosen automatically from the Cacti
server's operating system.  Code that constructs `Linux_WMI` directly can pass
an explicit transport instead.

- **WinRM over HTTPS** (Linux server).  A native WS-Management client in
  `includes/winrm.php` sends the WQL query to `https://<device>:5986/wsman`
  (or the configured port) with the WS-Enumeration Enumerate and Pull
  operations, through PHP's curl extension.  No external program runs and no
  shell is involved.  The certificate and host name of the device are always
  verified; there is no option to turn that off.  Authentication:
  - **Negotiate** (default): NTLMv2 inside TLS, bound to the device's
    certificate (Extended Protection channel binding).  Works with local and
    domain accounts.
  - **Kerberos**: the plugin runs `kinit` with the account's password into a
    private, per-query credential cache, then curl authenticates with
    SPNEGO.  Needs the device's fully qualified name.
  - **Basic**: user name and password inside TLS.  Local accounts only, and
    the device must have Basic enabled.
  Plain HTTP (port 5985) is refused: without NTLM or Kerberos message
  encryption, which this client does not implement, HTTP would expose the
  data, and with Basic the password.  `PDH` counter queries are not available
  on this transport.
- **PowerShell / CIM** (Windows server).  Runs `powershell.exe` and uses
  `Get-CimInstance`.  This transport requires the Cacti server to run
  Windows.  Microsoft's [Get-CimInstance platform requirements](https://learn.microsoft.com/en-us/powershell/module/cimcmdlets/get-ciminstance?view=powershell-7.5)
  document the CIM cmdlets as Windows-only.  Remote Windows targets need WinRM
  configured and reachable.  Use Kerberos with domain hostnames where
  available.  For connections without Kerberos, configure WinRM HTTPS or a
  narrowly scoped TrustedHosts entry ([PowerShell remoting guidance](https://learn.microsoft.com/en-us/powershell/module/microsoft.powershell.core/about/about_remote_troubleshooting?view=powershell-7.5)).
  Credentials and device-supplied values pass through the child process
  environment and a fixed script on standard input, never on the command line.

Both transports read the same settings.  The Authentication account form can
override HTTPS, port and authentication per credential account, or inherit the
Settings > Misc defaults.  Basic is rejected unless HTTPS is selected.  Leave
the port blank to use the Windows default for the selected transport (5986 for
HTTPS).

## WinRM setup for a Linux Cacti server

A Linux Cacti server reaches each Windows server or workstation over WinRM
HTTPS.  Do steps 1 to 5 on every Windows device (or roll them out with Group
Policy, see [Rolling out to many domain computers](#rolling-out-to-many-domain-computers)),
then step 6 once on the Cacti server.  Every command below runs in an
**elevated PowerShell** (Run as Administrator) on the Windows device unless
noted.  The commands were checked against Windows 11 with a non-administrative
account.

### 1. Choose or create the account

Use a dedicated account for Cacti that is **not** an administrator; step 4
grants exactly the rights it needs.

- **Local account** (workgroup computers, or one account per computer).
  Create it on each Windows device:

  ```powershell
  $password = Read-Host -AsSecureString 'Password for the Cacti WMI account'
  New-LocalUser -Name 'cacti-wmi' -Password $password `
      -PasswordNeverExpires -AccountNeverExpires `
      -Description 'Cacti WMI collector (WinRM)'
  $Account = "$env:COMPUTERNAME\cacti-wmi"
  ```

  In Cacti, enter the user name as `cacti-wmi` (or `COMPUTERNAME\cacti-wmi`)
  and use **Negotiate**, or **Basic** if you enable it in step 3.

- **Domain account** (domain-joined computers).  Create it once, for example
  with the ActiveDirectory module on a management host or a domain
  controller:

  ```powershell
  New-ADUser -Name 'svc-cacti-wmi' -SamAccountName 'svc-cacti-wmi' `
      -UserPrincipalName 'svc-cacti-wmi@example.com' `
      -AccountPassword (Read-Host -AsSecureString 'Password') `
      -Enabled $true -PasswordNeverExpires $true `
      -Description 'Cacti WMI collector (WinRM)'
  ```

  Then, on each Windows device, refer to it as:

  ```powershell
  $Account = 'EXAMPLE\svc-cacti-wmi'
  ```

  In Cacti, enter `svc-cacti-wmi@EXAMPLE.COM` for **Kerberos** (preferred), or
  `EXAMPLE\svc-cacti-wmi` for **Negotiate**.  A domain group (for example
  `EXAMPLE\Cacti WMI Readers`) works everywhere `$Account` is used below, so
  you can grant the group once and manage membership in Active Directory.

### 2. Give the device a certificate

The listener needs a certificate whose subject alternative names include the
name Cacti uses for the device (its Hostname field), with the Server
Authentication purpose.

- **With an enterprise CA** (recommended for domains): enroll a computer
  certificate containing the device's fully qualified name, for example
  through Active Directory Certificate Services autoenrollment, and trust that
  CA on the Cacti server in step 6.
- **Without a CA**: create a self-signed certificate that lists every name and
  address Cacti may use for the device, and export it for the Cacti server:

  ```powershell
  $cert = New-SelfSignedCertificate -Subject 'CN=winsrv1.example.com' `
      -TextExtension @('2.5.29.17={text}DNS=winsrv1.example.com&DNS=winsrv1&IPAddress=192.0.2.10',
                       '2.5.29.37={text}1.3.6.1.5.5.7.3.1') `
      -CertStoreLocation Cert:\LocalMachine\My -KeyExportPolicy NonExportable `
      -NotAfter (Get-Date).AddYears(5)
  Export-Certificate -Cert $cert -FilePath C:\winsrv1-winrm.cer
  ```

  Leave out the `IPAddress=` part if Cacti uses names only.  Copy
  `winsrv1-winrm.cer` to the Cacti server.

### 3. Start WinRM, create the HTTPS listener and open the firewall

```powershell
# $cert from step 2, or look an enrolled certificate up by name:
# $cert = Get-ChildItem Cert:\LocalMachine\My | Where-Object { $_.DnsNameList -contains 'winsrv1.example.com' }
Set-Service WinRM -StartupType Automatic
Start-Service WinRM

New-Item -Path WSMan:\localhost\Listener -Transport HTTPS -Address * `
    -CertificateThumbPrint $cert.Thumbprint -Force

# Allow only the Cacti server (or its subnet) to reach the listener
New-NetFirewallRule -Name 'Cacti-WinRM-HTTPS' -DisplayName 'WinRM HTTPS (Cacti)' `
    -Direction Inbound -Protocol TCP -LocalPort 5986 `
    -RemoteAddress 192.0.2.50 -Action Allow
```

Authentication settings on the device:

| Account | Cacti authentication | Device setting |
| --- | --- | --- |
| Domain | **Kerberos** (preferred) or **Negotiate** | Nothing; both are on by default. |
| Local | **Negotiate** | Nothing; on by default. |
| Local | **Basic** | `Set-Item WSMan:\localhost\Service\Auth\Basic $true` |

Leave `AllowUnencrypted` off; this client never needs it.  Extended Protection
is supported, so you may harden channel binding:
`Set-Item WSMan:\localhost\Service\Auth\CbtHardeningLevel Strict`.

Check the result with `winrm enumerate winrm/config/listener`.  The HTTP
listener on 5985 that `Enable-PSRemoting` or `winrm quickconfig` may have
created is not used by Cacti.

### 4. Grant the account access

The account needs four things.  The script below grants all of them for
`$Account` from step 1; run it on every Windows device (Group Policy can run
it as a startup script).

| Right | Why | Without it |
| --- | --- | --- |
| Member of **Remote Management Users** | Connect to WinRM | `HTTP 401` or access denied |
| **Enable Account** and **Remote Enable** on each WMI namespace queried | Read WMI over WinRM | `The WMI service returned an 'access denied' error` |
| Member of **Performance Monitor Users** | Read `Win32_PerfFormattedData_*` | The query **succeeds with no rows** |
| Read access to the **Service Control Manager** | Read `Win32_Service` | `access denied` for service queries |

```powershell
# $Account: 'COMPUTERNAME\cacti-wmi' (local) or 'EXAMPLE\svc-cacti-wmi' / 'EXAMPLE\Cacti WMI Readers' (domain)
$Namespaces = @('root/cimv2')   # add others your queries use, e.g. 'root/StandardCimv2'

$sid = (New-Object Security.Principal.NTAccount($Account)).Translate(
    [Security.Principal.SecurityIdentifier]).Value

# 1. WinRM and performance counter access
Add-LocalGroupMember -Group 'Remote Management Users'   -Member $Account -ErrorAction SilentlyContinue
Add-LocalGroupMember -Group 'Performance Monitor Users' -Member $Account -ErrorAction SilentlyContinue

# 2. WMI namespaces: Enable Account (CC) + Remote Enable (WP), inherited by subnamespaces (CI)
foreach ($ns in $Namespaces) {
    $sd   = (Invoke-CimMethod -Namespace $ns -ClassName __SystemSecurity -MethodName GetSD).SD
    $sddl = (Invoke-CimMethod -Namespace root/cimv2 -ClassName Win32_SecurityDescriptorHelper `
                -MethodName BinarySDToSDDL -Arguments @{ BinarySD = $sd }).SDDL
    if ($sddl -notmatch [regex]::Escape(";$sid)")) {
        $bin = (Invoke-CimMethod -Namespace root/cimv2 -ClassName Win32_SecurityDescriptorHelper `
                   -MethodName SDDLToBinarySD -Arguments @{ SDDL = $sddl + "(A;CI;CCWP;;;$sid)" }).BinarySD
        Invoke-CimMethod -Namespace $ns -ClassName __SystemSecurity -MethodName SetSD -Arguments @{ SD = $bin }
    }
}

# 3. Service Control Manager: connect, enumerate, query status, read control (CC LC RP RC)
$scm = (sc.exe sdshow scmanager | Where-Object { $_ -match '\S' }) -join ''
$backup = "$env:ProgramData\scmanager-before-cacti.sddl"
if (-not (Test-Path $backup)) { $scm | Set-Content $backup }   # keep the original once, for undo
if ($scm -notmatch [regex]::Escape(";$sid)")) {
    $ace = "(A;;CCLCRPRC;;;$sid)"
    $new = if ($scm -match 'S:\(') { $scm -replace 'S:\(', "${ace}S:(" } else { $scm + $ace }
    sc.exe sdset scmanager $new
}
```

`Win32_Service` then returns the services whose own permissions let the
account read them; Windows hides the rest from non-administrators.  If you need
every service, use an administrative account for that query, keeping in mind
that its password is stored in Cacti.

The graphical equivalent of step 2 is `wmimgmt.msc` > **WMI Control** >
**Properties** > **Security** > select the namespace > **Security** > add the
account > allow **Enable Account** and **Remote Enable** > **Advanced** >
apply to **This namespace and subnamespaces**.

### 5. Check from Windows (optional)

From another Windows computer, as the Cacti account:

```powershell
$cred = Get-Credential   # the Cacti account
Test-WSMan -ComputerName winsrv1.example.com -UseSSL -Authentication Negotiate -Credential $cred
Get-CimInstance -CimSession (New-CimSession -ComputerName winsrv1.example.com -Credential $cred `
    -SessionOption (New-CimSessionOption -UseSsl)) -ClassName Win32_OperatingSystem
```

### Rolling out to many domain computers

For domain-joined servers and workstations, Group Policy covers most steps:

- **WinRM service**: Computer Configuration > Policies > Windows Settings >
  Security Settings > System Services > *Windows Remote Management (WS-Management)* = Automatic.
- **Certificates**: a certificate template for computer autoenrollment
  (Server Authentication, subject alternative name = DNS name).
- **HTTPS listener (required)**: Group Policy's *Allow remote server
  management through WinRM* configures the HTTP listener on 5985 only, which
  Cacti does not use.  Create the HTTPS listener with step 3's
  `New-Item -Path WSMan:\localhost\Listener -Transport HTTPS ...` command in a
  computer startup script, after the certificate has been enrolled.
- **Firewall**: Computer Configuration > Policies > Windows Settings >
  Security Settings > Windows Defender Firewall > inbound rule for TCP 5986
  from the Cacti server.
- **Groups**: Computer Configuration > Preferences > Control Panel Settings >
  Local Users and Groups: add `EXAMPLE\Cacti WMI Readers` to *Remote
  Management Users* and *Performance Monitor Users*.
- **WMI namespace and Service Control Manager rights**: there is no Group
  Policy setting for these, so deploy step 4's script as a computer startup
  script (it skips work already done).

### Undo

```powershell
Remove-NetFirewallRule -Name 'Cacti-WinRM-HTTPS'
Get-ChildItem WSMan:\localhost\Listener | Where-Object { $_.Keys -contains 'Transport=HTTPS' } | Remove-Item -Recurse
sc.exe sdset scmanager (Get-Content "$env:ProgramData\scmanager-before-cacti.sddl")
Remove-LocalGroupMember -Group 'Remote Management Users','Performance Monitor Users' -Member $Account
# WMI namespaces: remove the account in wmimgmt.msc (step 4)
Remove-LocalUser -Name 'cacti-wmi'   # local account only
```
### 6. Prepare the Cacti server

1. Trust the device certificates.  Either add the issuing CA (or each
   self-signed certificate) to the system trust store:

   ```sh
   # RHEL, AlmaLinux, Rocky, Fedora
   cp winsrv1-winrm.cer /etc/pki/ca-trust/source/anchors/winsrv1-winrm.crt
   update-ca-trust
   # Debian, Ubuntu (the file must be PEM; convert a DER .cer first)
   openssl x509 -inform DER -in winsrv1-winrm.cer -out /usr/local/share/ca-certificates/winsrv1-winrm.crt
   update-ca-certificates
   ```

   or put the PEM certificates in one file readable by the poller and web
   server users, and set **Console > Configuration > Settings > Misc >
   WinRM CA Certificate File** to it.
2. Make sure the Device Hostname matches a name in the certificate.  An IP
   address works only when the certificate lists that address.
3. In **Settings > Misc**, keep **Use WinRM over HTTPS** checked and choose
   the default **WinRM Authentication**.  Set **WinRM Port Override** only if
   the listener does not use 5986.
4. For **Kerberos**, install the Kerberos client tools
   (`dnf install krb5-workstation` or `apt install krb5-user`), configure
   `/etc/krb5.conf` for the realm (or rely on DNS SRV records), and check that
   PHP curl has GSS-API support:

   ```sh
   php -r 'var_dump((bool) (curl_version()["features"] & CURL_VERSION_SPNEGO));'
   ```

   Enter the account as `user@REALM` (or `DOMAIN\user` when the NetBIOS
   domain name equals the realm), and use fully qualified device names.
5. Create the account under **Console > Data Collection > WMI Queries >
   Authentication**, pick it on each Device, and run a query from
   **Console > Utilities > WMI Query Tool** to confirm the setup.

From the Cacti server, `curl -sS -o /dev/null -w '%{http_code}\n' -d ''
https://winsrv1.example.com:5986/wsman` (add `--cacert <file>` when you use
the CA file setting) prints `401` when the listener is reachable and its
certificate is trusted.

### Troubleshooting

| Message | Cause and fix |
| --- | --- |
| `WinRM from a Linux Cacti server requires HTTPS` | The account or the Settings default selects HTTP.  Select HTTPS. |
| `The WinRM HTTPS certificate is not trusted or does not match the host name` | Trust the issuing CA (step 6) and make the Device Hostname match a name in the certificate. |
| `Unable to connect to WinRM over HTTPS` | No HTTPS listener, a firewall in the way (a dropping firewall shows `Connection timed out`), or the wrong port (step 3). |
| `WinRM authentication failed (HTTP 401) using Negotiate` | Wrong user name or password, the account may not use WinRM (step 4), or NTLM is restricted by policy (use Kerberos). |
| `WinRM authentication failed (HTTP 401) using Kerberos` | No ticket for the device: use the fully qualified name, check `/etc/krb5.conf` and PHP curl's GSS-API support. |
| `Kerberos login failed: ...` | The `kinit` error for the account, such as a wrong password or an unknown realm. |
| `WinRM fault: ... The WMI service returned an 'access denied' error` | The account lacks WMI namespace rights or, for `Win32_Service`, Service Control Manager access (step 4). |
| A performance query succeeds with no rows | The account is not in Performance Monitor Users (step 4). |
| `WMI account is not confirmed for this hostname` | The Device's hostname changed after a WMI manager assigned its account; a user with WMI Management must save the Device. |
| `WinRM fault: Invalid class` or `Invalid namespace` | The class or namespace does not exist on that Windows version. |
| `WinRM did not respond within 120 seconds` | The device or the query is too slow; narrow the query. |

### Windows performance counter collection

For classic performance counter WMI classes, query the
[`Win32_PerfFormattedData_*` classes](https://learn.microsoft.com/en-us/windows/win32/wmisdk/wmi-tasks--performance-monitoring)
classes for provider-formatted values (for example, `Win32_PerfFormattedData_PerfOS_Processor`).
Use a Cacti polling interval appropriate to the signal and avoid collecting
high-cardinality instance data more frequently than needed. Microsoft notes
that many raw performance counters require two timestamped samples and a
counter-specific time base; this plugin runs independent WQL queries and does
not keep PDH sample state, so it must not derive rates from raw values itself.
If collecting monotonic raw totals, configure the Cacti data source as a
`COUNTER` or `DERIVE` where appropriate so RRDtool computes a rate and handles
counter behavior. Choose `COUNTER` only when its wrap assumptions match the
counter; use `DERIVE` when negative deltas are meaningful. Neither data source
can infer Windows counter metadata from an arbitrary WMI field. Use `GAUGE` for
point-in-time and already formatted values.

For process-level counters on Windows 11 and newer, Microsoft recommends the
Process V2 counter set because its instance names include the process ID and
avoid ambiguities when processes with the same name exit and start. Process V2
is a PDH counter set and is not exposed by this plugin's current generic CIM
WQL transport; use a native PDH/PerfMon collector for that data. Microsoft's
Windows Server performance guidance also shows bounded `logman` counter logs
with 15-second sampling for troubleshooting, while System Insights uses
15-minute intervals for its retained server telemetry. Choose the sampling
interval based on the operational need and Cacti poller load.

Native PDH collection needs a Windows Cacti server; on a Linux Cacti server use
the `Win32_PerfFormattedData_*` classes above.  To collect a native PDH counter
on a Windows Cacti server, create a query with `PDH` as its namespace and
one or more counter paths, one per line, in the Query field. The Windows-hosted
PowerShell collector invokes `Get-Counter` remotely over WinRM, collects two
samples one second apart, and returns the formatted value and timestamp from
the second sample. For Windows 11 process monitoring, paths from the Process V2
counter set include the process ID in the instance name; set the query's primary
key to `Path,Instance` so the cache keeps each counter instance distinct. This mode requires
PowerShell remoting enabled on the target and is available only when Cacti runs
the collector on Windows. Do not use raw PDH counter paths with the WQL query
mode.

Suggested starting WQL inventory and counter queries include:

- `SELECT Caption,Version,BuildNumber,OSArchitecture,LastBootUpTime FROM Win32_OperatingSystem`
- `SELECT Name,PercentProcessorTime FROM Win32_PerfFormattedData_PerfOS_Processor`
- `SELECT AvailableMBytes,CommittedBytes,CommitLimit FROM Win32_PerfFormattedData_PerfOS_Memory`
- `SELECT Name,PercentDiskTime,AvgDiskQueueLength FROM Win32_PerfFormattedData_PerfDisk_LogicalDisk`

These are starting points. Confirm that a class and property exists on the
target Windows version and avoid broad process or interface queries unless the
result cardinality and output size are needed. Each transport stops a query
whose response exceeds 16 MiB.

The WMI Queries list reports the number of devices with poll history, most recent poll,
currently failing devices, and cumulative timeout count. Query failures retain
the previous cached values and record a bounded error summary. Consecutive
failure counts reset after the next successful poll.

### Windows validation matrix

Before releasing changes to a transport, run the collector against a current
Windows 11 target and a Windows Server 2025 target:

- From a Linux Cacti host: HTTPS with Negotiate (local and domain accounts),
  Kerberos and Basic; an untrusted certificate; a refused HTTP configuration;
  alternate ports; invalid credentials; a least-privilege account; empty
  results; response-size limits and timeouts.
- From a Windows Server Cacti host: WQL over HTTP/Negotiate and
  HTTPS/Kerberos, Basic over HTTPS, a rejected Basic-over-HTTP configuration,
  denied counter paths and Process V2 paths with `Path,Instance` as the
  primary key.

This is a manual lab matrix.  CI tests the Linux transport against a stand-in
WinRM HTTPS listener (`tests/support/fake_winrm_server.php`) that checks
NTLMv2 and the channel binding the way Windows does, and the NTLMv2
computation against the MS-NLMP test vectors; it does not run Windows, and
these target combinations are not claimed as tested here.

## Usage

The WMI plugin allows you to define multiple Queries, and then associate those
queries with Cacti Device Templates.  Therefore, if you have a generic Windows
Device Template, you can add those queries that are significant for a general
Windows device.  If you have a Microsoft SQL Server Device Template, you can add
WMI Queries that are specific to Windows SQL Server there.

- Console > Data Collection > WMI Queries lists and edits the queries.  The
  Authentication tab on the same page holds the Windows accounts (user name and
  password) that devices use.
- Console > Utilities > WMI Query Tool runs an ad-hoc query against a host for
  testing.
- The Device Template page lists the queries associated with the template
  (Associated WMI Queries), with a delete link and an Add button.
- The Device page has a WMI Authentication Account field.  A device is only
  polled when an account is selected.  The page also shows which of the
  template's queries exist for the device.

## Access

The plugin registers a WMI Management realm covering account management, query
definition, and the query tool.  The Template Editor role is additionally
granted the query-definition page only; credential management and the live query
tool stay behind the WMI Management realm. Only users with the WMI Management realm can pick a Device's **WMI
Authentication Account**, and the account is bound to the hostname the Device
had when they saved it.  If the hostname changes afterwards, by the Device page,
Cacti's bulk **Change Device Options** or any other route, the collector skips
the Device and logs `WMI account is not confirmed for this hostname` until a
user with WMI Management saves the Device again.  A WMI manager's bulk
**Change Device Options** that sets the account or the hostname confirms each
selected Device's account for its resulting hostname; the same bulk change by
anyone else does not.  The script-server scripts also refuse to send a
Device's account to any host other than the confirmed one.  This keeps a user who can only
edit Devices from sending stored credentials to a host of their choosing.
Accounts assigned before 2.0 are confirmed for their current hostname by the
upgrade.  The poller needs the host password
in cleartext, so account passwords are stored reversibly (base64 of a serialized
array), not encrypted at rest. No cross-version Cacti secret-storage API is
available to this plugin. Restrict database access to the Cacti service
accounts, keep database traffic on a protected network, encrypt database
backups, and protect `config.php` and its database credentials with filesystem
permissions. A database dump includes the reversible WMI credentials.

## Settings

The plugin adds seven settings to the Misc tab of Settings:

| Setting | Name | Default | Effect |
|---------|------|---------|--------|
| Enable WMI Data Collection | `wmi_enabled` | on | When off, the `poller_bottom` hook does not start the collector. |
| Concurrent Processes | `wmi_processes` | 10 | Most collector processes that run at once (1 to 10, then steps of 5 up to 50). |
| Auto Create WMI Queries | `wmi_autocreate` | on | Read by a hook that does nothing yet, so queries are not created automatically. |
| Use WinRM over HTTPS | `wmi_winrm_ssl` | on | Default for accounts that inherit server settings.  A Linux Cacti server supports HTTPS only. |
| WinRM Port Override | `wmi_winrm_port` | blank | Default port override for accounts that inherit server settings; blank uses the Windows default. |
| WinRM Authentication | `wmi_winrm_auth` | Negotiate | Default for accounts that inherit server settings: Negotiate, Kerberos or Basic (HTTPS only). |
| WinRM CA Certificate File | `wmi_winrm_cafile` | blank | PEM file of CA certificates trusted for device WinRM HTTPS certificates; blank uses the system trust store. |

Deleting a device removes its cached values and query history.  The poller
also reads `wmi_autopurge` (when `on`, it deletes cache rows of devices that no
longer exist), which has no field on the Settings page.

## Data collection

At the end of each polling cycle on the main poller, the `poller_bottom` hook
starts `poller_wmi.php -M` in the background.  The master selects devices that
are not down and not disabled, have an account, have a template query that is
enabled and due (its frequency has passed since it last started), and starts one
`poller_wmi.php --host-id=N` child per device, at most `wmi_processes` at a
time.  Children run the due queries and store the rows in `host_wmi_cache`.  A
summary goes to the `stats_wmi` setting and the Cacti log (`WMI STATS`).

Running collectors are tracked in the `wmi_processes` table.  The master exits
with `Another WMI Collector is still running` while that table has any row.  A
row left behind by a collector that was killed never expires; delete the rows
by hand when no collector is running:

```
DELETE FROM wmi_processes;
```

`poller_wmi.php` options:

| Option | Meaning |
|--------|---------|
| `-M` | Master run: poll every device that is due. |
| `--host-id=N` | Child run for one device (required without `-M`). |
| `--seed=N`, `--key=N`, `-s=N` or `--start=N` | Set by the master for its children.  Write the value after an `=`. |
| `-f`, `--force` | Accepted and passed on to children; it does not change which devices are polled. |
| `-d`, `--debug` | Accepted and passed on to children; no message uses it yet. |
| `-V`, `-v`, `--version` | Print the version. |
| `-H`, `-h`, `--help` | Print usage.  It lists only `-M`, `--host-id`, `--seed`, `-f` and `-d`. |

## Tables

| Table | Holds |
|-------|-------|
| `wmi_user_accounts` | Accounts: name, user name, password. |
| `wmi_wql_queries` | Queries: name, frequency, enabled, namespace, WQL text, primary key. |
| `host_template_wmi_query` | Queries associated with a Device Template. |
| `host_wmi_query` | When each query last started, how long it ran and when it last failed, per device. |
| `host_wmi_cache` | The collected rows. |
| `wmi_processes` | Collectors that are running (MEMORY engine). |
| `host_wmi_accounts` | Created but not used by any code. |

## Script server template

`templates/resource/script_server/exchange_messages.xml` is a sample Script
Server query for Exchange mail stores.  Nothing in the plugin copies or
imports it.  Its `arg_prepend` names a WMI query called `exchangemessages`, so
a query with that name must exist.  Its `script_path` is
`|path_cacti|/plugins/wmi/script/wmi-script.php`, which exists in the plugin.
The plugin root also has `wmi_script.php`, which loads the same script-server
entry point that runs a named saved WMI query from the script server or the
command line.  The two functions that generate such XML from a saved query,
`plugin_wmi_create_dataquery_xml()` and `plugin_wmi_create_resource_xml()`, are
not called from anywhere.

## Translations

`locales/po` holds the translation files and `locales/LC_MESSAGES` the
compiled `.mo` files.  `locales/build_gettext.sh` rebuilds the template
`locales/po/cacti.pot`, merges it into the `.po` files and compiles the `.mo`
files.  It needs GNU gettext, `realpath` and GNU `sed`.  It was written for
Cacti core, so in a plugin it prints `cat: include/cacti_version: No such file
or directory` and leaves the package version in the template empty.

## Development

CI (`.github/workflows/plugin-ci-workflow.yml`) installs Cacti from the 1.2.x
branch, installs and enables the plugin, then runs these checks from the
plugin directory:

```
php tests/bin/validate-manifest.php
php tests/bin/check-i18n-pot.php <base-ref>
```

`validate-manifest.php` fails when the top-level entries of the plugin differ
from the `expected` list in `manifest.json`, in either direction, so run it
before the tests create a `coverage` directory in the plugin.
`check-i18n-pot.php` fails when a change adds or removes a translatable string
without updating `locales/po/cacti.pot`.

The tests run with Pest from the Cacti directory, with `tests/.cacti-version`
set to `1.2.x` or `develop`:

```
<pest> --configuration=plugins/wmi/phpunit.xml --coverage-clover=plugins/wmi/coverage/clover.xml
```

`<pest>` is the Pest binary of Cacti's `tests/tools/plugin-harness` for Cacti
1.2.x, or `include/vendor/bin/pest` in a Cacti develop checkout installed with
its development dependencies.  With `WMI_E2E=1` and an installed Cacti and
database, the end-to-end suites also run the collector, the poller, the
console pages and the script-server scripts against a stand-in WinRM HTTPS
listener; set `WMI_E2E_COV=<dir>` (an existing directory) to record which
plugin lines those processes ran.  The patch coverage check then compares
against Git, so run it from the plugin directory; it fails when the lines a
change adds are not all covered by the unit report or the end-to-end dumps:

```
WMI_E2E=1 WMI_E2E_COV=$PWD/plugins/wmi/coverage/e2e <pest> --configuration=plugins/wmi/phpunit.xml --coverage-clover=plugins/wmi/coverage/clover.xml
php tests/bin/patch-coverage.php coverage/clover.xml <base-ref> 100 '' coverage/e2e
```

## Authors

The wmi plugin was developed several years ago but never finished.

## ChangeLog

See `CHANGELOG.md`.

-----------------------------------------------
Copyright (c) 2004-2026 - The Cacti Group, Inc.
