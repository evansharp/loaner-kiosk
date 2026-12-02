# loaner-kiosk
A SPA to do self-serve signout of CMA loaner Chromebooks.

## Features
- **Ultra Lightweight Single-Page Architecture:** Instant actions, simple forms, and rapid-response client-side live filtering.
- **Resilient MDM Deployment:** Partitioned scripts (`bootstrap_env.sh` and `run_at_login.sh`) optimized for macOS 10.15.7 via MDM or manual device installation.
- **Embedded Web Server Watchdog:** Background loops monitor and auto-revive the local PHP instance seamlessly in the event of failure.
- **Photo Verification:** Automatically captures high-resolution webcam photos of students upon checkout using the native browser `ImageCapture` API for secure audits.
- **Automatic State Reset:** Idle timer automatically resets the kiosk back to the asset scan step after 5 seconds of inactivity.
- **Web Audio Context Feedback:** Plays unique success, warning, and error audio cues to assist users during self-checkout.
- **Interactive Admin Dashboard:** Built-in charts (D3.js), top-user summaries, customizable activity log filters, verification photo modal viewer (1000px layout), and record management (edit/delete) in `admin.php`. Password protected, with automatic logout.
- **Usage Report Emails:** Send a report of checkout totals, the top 5 devices and users, and every user's total time checked out to any address, for all time, this school year, or since the last report. Sent from the admin page.
- **Overdue Email Notifications:** At a configurable time each day, borrowers linked to the Google directory are emailed about their own overdue devices, and administrators get an HTML summary of everything still checked out. Sent through Google's SMTP relay; configured on the admin page.
- **Google Directory Names:** The name field suggests people from chosen Google Workspace org units, and checkouts are linked to the person's Google account. Configured on the admin page.
- **Google Device Links:** Optionally link each loaner device (by asset tag) to its managed Chromebook in Google Workspace, from the Devices card on the admin page, by pasting its ID or looking it up by Asset ID. Needed for Chromebook Lockout and Reset After Check-In.
- **Chromebook Lockout:** Optionally disable linked Chromebooks in Google Workspace unless they're checked out, so a loaner only works while it's signed out. Off by default; configured on the admin page.
- **Reset After Check-In:** Optionally delete all user profiles and their data on a linked Chromebook 5 minutes after it's checked in at the kiosk, so the next borrower gets a clean device. Off by default; configured on the admin page.

---

## Requirements

### Hardware Requirements
1. **Host Machine (Kiosk Terminal):** 
   - Apple Mac, Mac mini, or iMac running macOS Catalina (10.15.7) or newer.
   - Built-in FaceTime HD camera or external USB/UVC Web Camera (required for verification photo capture).
   - High-speed USB Barcode / QR Code Scanner (configured in Keyboard Wedge emulation mode to automatically append Return/Enter keypresses).
2. **Kiosk Target Devices:** Chromebooks or general assets labeled with unique numeric/QR code asset tags.

### Software Requirements
1. **Operating System:** macOS 10.15.7 (Catalina) or newer.
2. **Browser:** Google Chrome (configured to launch in `--kiosk` fullscreen mode).
3. **Languages & Services:**
   - PHP 7.3+ (leveraging Catalina's built-in PHP engine; no third-party runtimes required).
   - SQLite 3 (pre-installed natively on macOS for localized datastore storage).
   - Git & Xcode Command Line Tools (used for code freshness and repository syncs).

---

## Architecture & MDM Deployment Guide

We break apart the kiosk lifecycle into two lightweight, robust scripts to work seamlessly with macOS MDM deployment workflows:

### 1. Initial Setup: `bootstrap_env.sh`
This script is executed **once** by the MDM agent with a long timeout to prepare a new terminal device.
- **Actions:** Verifies Xcode Command Line Tools, ensures directories are established, clones/updates the project repository inside `~/Sites`, constructs the login launcher script (`~/setup_and_launch.sh`), and registers the LaunchAgent `.plist` in the user domain.
- At each login, `~/setup_and_launch.sh` pulls the latest code and hands off to `scripts/kiosk_worker.sh` in the repo, which runs the PHP server (`router.php`, serving only `public/`), opens Chrome, revives the server if it crashes, and runs the background jobs every 5 minutes (Chromebook lock changes also run within about a second of a check-in, check-out or admin change, and Chromebook resets are checked every minute). Changes to the worker arrive with `git pull`.
- **Kiosks bootstrapped before `public/` existed** still run `php -S` from the repo root. The root `index.php` routes their requests into `public/` so they keep working, but **re-run `bootstrap_env.sh` on them** to stop serving the rest of the repo (including `private/`) and to get the background jobs.
- **Execution (MDM Run-Once Command):**
  ```bash
  sudo /bin/bash /path/to/bootstrap_env.sh
  ```

### 2. User Space Kiosk Launcher: `run_at_login.sh`
This script runs automatically when the target console user logs in to facilitate the kiosk state.
- **Actions:** Safe-boots the `com.user.bootlaunch` LaunchAgent directly within the active user session GUI context.
- **Execution (MDM Run-on-Login / LaunchAgent Hook):**
  ```bash
  /bin/bash /path/to/run_at_login.sh
  ```

---

## Local Development & Manual Run
If you are running the kiosk manually on a machine:
1. Double-click or execute the bootstrap script from within the clone directory:
   ```bash
   ./bootstrap_env.sh
   ```
2. Kickstart the background process:
   ```bash
   ./run_at_login.sh
   ```
3. Set the admin password (prompts twice; at least 8 characters):
   ```bash
   php bin/set_admin_password.php
   ```
4. Open your browser and navigate to:
   - **Kiosk Interface:** `http://localhost:8080`
   - **Admin Analytics Panel:** `http://localhost:8080/admin.php`

Without the scripts, run `php -S localhost:8080 router.php` from the repo root (the router serves only `public/`). Under Apache, the root `.htaccess` does the same.

### Admin Login
- The admin page logs out after 10 minutes without activity (returning to the kiosk), whenever the kiosk page is opened, and from **Open Kiosk View**.
- Five wrong passwords lock the login for 5 minutes. Running `bin/set_admin_password.php` again changes the password and clears the lockout.

---

## Overdue Email Notifications
Configure under **Overdue Email Notifications** at the bottom of `admin.php`: the daily notify time, the administrator recipients (comma-separated), whether to email borrowers, and the SMTP relay connection. Use **Save & Send Test Email** to check the relay settings, and the **Preview** buttons to see both emails.

Each day at the notify time:

- **Borrowers** whose checkouts are linked to the Google directory each get one email at their directory address, listing their overdue devices and asking them to return them. Replies go to the administrator recipients. Each borrower is emailed at most once a day; a failed borrower email is reported to the administrators, not retried.
- **Administrators** get a summary of every device still checked out (including typed names not in the directory), showing whether each borrower was emailed.

Both are HTML emails with a plain-text alternative. The templates are in `templates/emails/` (`layout.php` wraps `overdue_admin.php` and `overdue_borrower.php`); `src/OverdueEmails.php` prepares their data and the plain-text versions.

1. **Set up the relay** in the Google Admin console under *Apps → Google Workspace → Gmail → Routing → SMTP relay service*. Either allow the kiosk network's public IP address (then leave the username and password blank), or require SMTP authentication (then enter a Workspace account and its password or app password). Requiring TLS is supported.
2. **Typical settings:** host `smtp-relay.gmail.com`, port `587` with STARTTLS (or `465` with SSL/TLS). The From address must be in your Workspace domain. The EHLO domain defaults to the From address's domain, since Google's relay rejects `localhost`.
3. **Scheduling:** `scripts/kiosk_worker.sh` runs `bin/notify_overdue.php` every 5 minutes. It sends at most once per day, after the notify time. If the kiosk was asleep or offline, it sends when it next runs that day, and a failed send is retried on the next run. Results appear under *Last check* on the admin page and in `~/Library/Logs/php_kiosk_server.log`.
   - To check and send immediately (ignoring the schedule): `php bin/notify_overdue.php --force`

---

## Usage Report Emails
Under **Email a Usage Report** on `admin.php`, enter one or more addresses, choose a time range, and click **Send Report** (or **Preview Report** to see it first). It uses the SMTP relay set up under Overdue Email Notifications, so set that up first.

- **All time:** every record.
- **This school year:** since midnight on the most recent September 1st.
- **Since last email report:** since the last report that was sent successfully, whatever range that one used. All time until one has been sent.

The report lists the number of checkouts, total time out, number of borrowers, and devices out right now. Then it shows the top 5 devices and users by time, and every user's total time and number of checkouts, most to least. A checkout that started before the period counts only its time inside it, and devices still out count up to the moment the report is sent. As on the dashboard, records linked to the Google directory are totalled by person; typed names that aren't linked are totalled by name, so link them first (see *Linking old records* below).

---

## Google Directory Names
Configure under **Google Directory** at the bottom of `admin.php`. When it's on, students start typing their name and pick it from a list (arrow keys and Enter, or tap). The checkout records their Google account ID and email along with their name.

1. **Google Cloud:** in a project owned by the school, enable the **Admin SDK API**, create a service account, and download a JSON key for it. (If key creation is blocked, an org policy administrator must allow it for that project: `iam.disableServiceAccountKeyCreation`.)
2. **Google Admin console:** under *Account → Admin roles*, create a role with only the **Users → Read** privilege, and assign it to the service account's email address. No domain-wide delegation is needed. (Chromebook Lockout and Reset After Check-In need another privilege on this role; see *Chromebook Lockout* below.)
3. **Admin page:** upload the key, enter your **Customer ID** (*Account → Account settings* in the Admin console; Google may reject the sync with "Invalid Input" without it), list the org units to sync (one per line, e.g. `/Students`; sub-units are included), turn it on, and click **Save & Sync Now**.
4. **Typed names:** with *Also allow typed names* on, people not in the directory (guests, new students) can still type a full name. The list then offers "Use what I typed", and those checkouts aren't linked. With it off, a name must be chosen from the list. A typed name that exactly matches one person in the directory is linked automatically.
5. **Linking old records:** in a record's **Edit** dialog, search **Google Directory User** by name or email and pick the person. This links the record and replaces the typed name with their directory name, so their usage is totalled together. Tick *Also link other unlinked records named "…"* to do the same for every other unlinked record with that exact typed name (case-insensitive). **Unlink** removes the link and keeps the name.

Syncing runs every 6 hours from `scripts/kiosk_worker.sh` (failures retry after 30 minutes): `php bin/sync_directory.php --force` syncs immediately. Only active (not suspended or archived) users are suggested. People who leave the synced org units stay in the local table, marked inactive, so old records still show their name. A sync that finds nobody (usually a mistyped org unit) changes nothing.

---

## Google Device Links
The **Devices** card on `admin.php` (after Device Time Summary) lists every known device with its Google Device ID or "Not linked", and how many are linked. A device is any asset tag in the checkout records or already linked; tags that differ only by leading zeros show as one device. A new device appears after its first checkout.

Click the pencil button to link a device. The easiest way is **Find by Asset ID** (shown once a service account key is uploaded): it searches Google for the Chromebook whose **Asset ID** (the custom field in the Admin console device details) matches the device's asset tag, and fills in its Google device ID. It doesn't save: the dialog shows the serial number, model, status, org unit, user and last sync so you can check it, then click **Save Device**.

Or paste either the address of the Chromebook's page in the Google Admin console (Devices → Chrome → Devices, then open the device) or the raw Admin SDK `deviceId` (not the serial number). Leave it blank to remove the link. Pasted IDs are only checked for allowed characters, not verified with Google.

- A Google device ID can be linked to only one asset tag.
- The link belongs to the device, not to checkout records, so deleting records keeps it.
- Find by Asset ID only uses exact matches (Google's search also matches part of an Asset ID, so 10 would find 100). Matching works like kiosk scans: leading zeros are ignored, and an Asset ID that is an asset URL ending in the tag also matches (`0010` or `https://…/hardware/10` match tag 10). Only numeric tags can be looked up. If several Chromebooks have that Asset ID, or the match is already linked to another device, nothing is filled in and the dialog says why.
- Pasting an ID or address needs no service account setup. Find by Asset ID needs the service account key and Customer ID from Google Directory, and the **Manage ChromeOS Devices** privilege (the same one lockout uses; without it Google returns a 403 with that hint). Chromebook Lockout and Reset After Check-In do (see below). Reset After Check-In also needs devices to be linked.

---

## Chromebook Lockout
Configure under **Chromebook Lockout & Reset** at the bottom of `admin.php` (below Google Directory). It's off by default. When it's on, every linked Chromebook (one with a Google Device ID) is disabled in Google unless it's checked out. Checking out re-enables it; checking in disables it. Devices that aren't linked are never affected. It uses the Admin SDK `customer.devices.chromeos.batchChangeStatus` endpoint, and only disables and re-enables: it never deprovisions.

1. **Service account:** it uses the service account key and Customer ID from the Google Directory card. The name directory itself doesn't need to be on. In the Admin console, go to *Account → Admin roles* and open the custom role you made for the service account (see *Google Directory Names*). Under *Privileges → Services → Chrome Management*, tick **Manage ChromeOS Devices** (not the read-only one) and save. Chrome Management is a group of privileges, so it isn't in the list of roles. Google doesn't document which privilege these API calls need; this is the closest match, so confirm it with the one-Chromebook test below.
2. **Link devices** (see *Google Device Links*), then turn lockout on. This disables every linked Chromebook that isn't checked out, and the page asks you to confirm.
3. **Save & Apply Locks Now** applies the change and shows the result immediately (it never sends resets). **Save Settings** leaves it to the background worker.
4. **Try it with ONE linked Chromebook first.** Check that it locks, then that it can get online and unlock while disabled. Google doesn't document how long changes take, or whether a disabled Chromebook can connect to be unlocked.

**How it works:**
- Scans never wait for Google. Each check-in, check-out, or admin edit, delete or link change is saved locally, then `scripts/kiosk_worker.sh` runs `bin/sync_device_locks.php` within about a second. It also runs every 5 minutes to retry failures. Without the worker (local development), run `php bin/sync_device_locks.php`.
- It compares each Chromebook's wanted state with the last state Google confirmed, and only changes the differences. It doesn't re-check Chromebooks already in the wanted state, so changes made by hand in the Admin console aren't overridden until that Chromebook's next check-in or check-out.
- The **Lock** column on the Devices card shows *Locked*, *Not locked*, or *Waiting to lock* / *Waiting to unlock* (with Google's error). *Locked* means Google accepted the change, not that the Chromebook has received it: it must be online. Failures also show under *Last lock change* on the Lockout card and in `~/Library/Logs/php_kiosk_server.log`.

**Things to know:**
- Turning lockout off, or unlinking or changing a device's ID, unlocks any Chromebook the kiosk locked. Don't remove the service account key until those unlocks have finished.
- If a Chromebook is lost or stolen, disable it in the Admin console right away. If the kiosk had locked it, unlinking it or turning lockout off re-enables it, so once that unlock finishes, disable it in the Admin console again. Checking it out again also re-enables it if the kiosk had locked it.
- Disabling may release a Chrome license, and re-enabling may need one. With none free, unlocking fails and is retried.
- Each kiosk has its own database, so link a given Chromebook on only one kiosk. A second kiosk wouldn't know about its checkouts.

---

## Reset After Check-In
Set with its own switch on the **Chromebook Lockout & Reset** card. It's off by default, and works with or without lockout. When it's on, a linked Chromebook (see *Google Device Links*) is reset 5 minutes after it's checked in at the kiosk. It sends the Admin SDK `WIPE_USERS` command with `customer.devices.chromeos.issueCommand`, then checks the result with `customer.devices.chromeos.commands.get` (which can't send commands).

This permanently deletes all user profiles and their data on the Chromebook. It keeps its enrollment and device policy. It is not a factory reset (powerwash), which is deliberately not supported. Google's help page for remote wipes says saved networks can be deleted too, so use a Wi-Fi network pushed by device policy so the Chromebook can reconnect.

**WARNING: once sent, a reset can't be cancelled from the kiosk, and the API has no documented way to cancel it or set an expiry.** A Chromebook that's asleep or offline (for example, lid closed in a cabinet) may be reset during the *next* loan. If one may be waiting, the kiosk warns the borrower at checkout to save to Google Drive, and keeps that message up until the next scan. The warning can't prevent the reset.

**When it's sent:**
- Only check-ins at the kiosk schedule a reset. Admin edits and deletions never do, and turning the feature on doesn't affect earlier check-ins.
- Checking the device out again before the reset is sent cancels it, as does turning the feature off or changing the device's link. Before sending, it re-checks that the device is still checked in and linked to the same ID.
- `scripts/kiosk_worker.sh` runs `bin/wipe_devices.php` every minute to send due resets and check results, so a reset is normally sent 5 to 6 minutes after check-in. If the kiosk is off at the time, it's sent once the worker is running again, if the device is still checked in. Without the worker (local development), run `php bin/wipe_devices.php`.
- Definite rejections (HTTP 400, 401, 403, 404 or 429) and sign-in failures are retried after 5 minutes. If the send might have worked (for example a timeout or server error), it's marked *Result unknown* and is not retried. Expired or failed resets aren't resent; the next check-in schedules a new one.

**Setup:** it uses the same service account key, Customer ID and **Manage ChromeOS Devices** privilege as lockout (see *Chromebook Lockout*). Google doesn't document which privilege `issueCommand` needs, so the test below confirms that too.

**Try it with ONE Chromebook with no data to keep, with lockout on.** Google doesn't document whether a disabled (locked) Chromebook carries out `WIPE_USERS`, and with lockout on it is normally locked before the reset is sent. Check it in, keep it awake and online, and confirm that *Last Reset* shows *Done* and the profiles are gone. Then test one that's asleep or offline through the next checkout.

**Status:** the **Last Reset** column on the Devices card shows *Due* (with the time), *Sent (waiting for the Chromebook)*, *Done*, *Failed*, *Result unknown* or *Cancelled before sending*, with details. The latest activity is under *Last reset update* on the Lockout & Reset card and in `~/Library/Logs/php_kiosk_server.log`.

---

## Security & Verification Storage
- Only `public/` is served. Everything private lives in the gitignored `private/` folder, readable only by the kiosk's user account:
  - `private/chromebooks.sqlite`: checkouts, settings, synced directory people, device links, Chromebook lock states, Chromebook reset history, and the admin password hash.
  - `private/checkout_verification/YYYY/MM/DD/{photo_uuid}.jpg`: verification photos, shown only to logged-in admins (via `photo.php`).
  - `private/google-service-account.json`: the Google service account key (uploaded on the admin page). The directory sync requests only a read-only scope. Lockout and reset request the Chromebook management scope, and with Manage ChromeOS Devices on the key's role (needed for both), anyone with the key could use that role's powers to disable or wipe Chromebooks.
- Data from older versions in the repo root (`chromebooks.sqlite`, `checkout_verification/`) is moved into `private/` automatically.
- No remote databases or external trackers are used. The only outside services are Google's SMTP relay (overdue emails), the Google Directory API (name lookup), and the Admin SDK (looking up Chromebooks by Asset ID, disabling and re-enabling them, and wiping their user data), each only when enabled.
- SMTP relay settings, including any SMTP password, are stored in the database. Prefer IP address authentication on the relay so no password needs to be stored.
- The name autocomplete has to work without a login, so anyone at the kiosk can look up names and emails in the synced org units (at most 8 matches per search, after 2 or more characters).
