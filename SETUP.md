# Blue Sky Video Editor — Setup

Two halves, wired together by the existing push/pull pipeline:

- **App** — Expo / React Native (TypeScript), built to an APK with EAS.
- **Server** — PHP on datacommlab.com. `bsve_upload.php` receives the project;
  `bsve_worker.php` renders it with FFmpeg and emails the link.

```
app  --multipart POST-->  scripts/bsve_upload.php  -->  /var/lib/bsve/<job>/job.json   (private)
                                                              |
                                            cron --> bsve_worker.php
                                                              |
                              Claude plans the edit --> FFmpeg renders
                                                              |
                        /var/www/html/tmp/bsve/uploads/<First_Middle_Last_Suffix_ID>/<project>/<project>.mp4 (public) --> link shown in the app
```

## Storage layout — and why it is split

| Directory | Holds | Served over HTTP? |
| --- | --- | --- |
| `/var/lib/bsve/<job-id>/` | `job.json` (name, email, phone, IP), the raw uploaded clips, caption sidecars, `render.log`, the worker lock | **No** — outside the web root |
| `/var/www/html/tmp/bsve/uploads/<First_Middle_Last_Suffix_ID>/<project>/` | the finished `.mp4`, nothing else | Yes |
| `/var/lib/bsve/users/<First_Middle_Last_Suffix_ID>/projects.json` | the user's project list (title -> folder) | **No** |

The finished video needs a public URL so the user can open it from an email.
Everything else must not be public: a job id is only a timestamp plus random
bytes, so anything sitting next to the MP4 is readable by anyone who learns or
guesses that id. The worker therefore renders into the private directory and
**moves only the MP4** into the public one.

`bsve_doctor.php` enforces this: it fails if the work directory is inside the
document root, or if anything other than an MP4 appears in the publish
directory.

---

## 1. Developer machine (Windows WSL, `tshen@HOUSTON`)

```bash
cd ~/android/blue-sky-video-editor
nvm use          # v20.20.2, per .nvmrc
npm install
npx expo start   # then scan the QR code with Expo Go
```

Build the APK:

```bash
npx eas init     # once — registers the project and writes extra.eas.projectId
npx eas build --platform android --profile production
```

Push to the server:

```bash
./update.sh
```

---

## 2. Server (`tshen@datacommlab.com`)

### One-time prerequisites

```bash
# FFmpeg does the rendering; the fonts are what drawtext writes with.
# php-mbstring is optional (the code falls back without it) but recommended.
sudo apt-get update
sudo apt-get install -y ffmpeg fonts-dejavu-core php-cli php-mbstring php-curl composer

# Confirm the paths bsve_config.php expects:
which ffmpeg ffprobe                                       # /usr/bin/...
ls /usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf
```

If any path differs, override the constant in `bsve_config.php`.

### The Anthropic API key

The key is what lets Claude plan the edit. It **never** goes in the repo. Put it
in a file outside the web root:

```bash
sudo mkdir -p /etc/bsve
sudo tee /etc/bsve/config.php >/dev/null <<'PHP'
<?php
return [
    'anthropic_api_key' => 'sk-ant-...',
];
PHP
sudo chown root:www-data /etc/bsve/config.php
sudo chmod 640 /etc/bsve/config.php
```

Only the worker reads it. If the key is missing, renders still succeed — the
worker falls back to the user's own choices and skips the AI planning step.

### Deploy

```bash
cd ~/android/blue-sky-video-editor
./deploy.sh
```

`deploy.sh` copies the PHP into `/var/www/html/scripts/`, creates the private
work directory `/var/lib/bsve/` and the public publish directory
`/var/www/html/tmp/bsve/uploads/`, runs `composer install`, and warns about anything
missing.

### PHP upload limits

Video files are large. In `/etc/php/8.x/apache2/php.ini`:

```ini
upload_max_filesize = 500M
post_max_size = 2G
max_file_uploads = 40
max_input_time = 600
max_execution_time = 300
memory_limit = 256M
```

Then `sudo systemctl restart apache2`.

Why these matter:

- **`post_max_size`** caps the **whole request**, not each file. The app sends
  every clip plus the sound track in one multipart POST, so this is the real
  ceiling on project size. Raising it to 2G is safe: PHP streams uploads to a
  temp file, so it does not need a matching `memory_limit`.
- **`max_input_time`** limits how long PHP will spend *receiving* the request.
  The common 60s default is not enough for a phone uploading a few hundred MB
  over cellular, and the failure looks like a generic upload error.

`bsve_doctor.php` checks all four and reads them from the **web SAPI's**
php.ini — the CLI's values are different and are not the ones that matter here.

### The render worker (cron)

The worker is a CLI script. It locks itself, so overlapping cron runs are safe.
Add this **once**; it persists across reboots and deploys (`deploy.sh` does not
touch the crontab).

The job runs as `www-data`, which cannot create a file in root-owned
`/var/log` — so create the log first, or the cron output redirect fails
silently:

```bash
sudo touch /var/log/bsve.log
sudo chown www-data:www-data /var/log/bsve.log
```

Then:

```bash
sudo crontab -u www-data -e
```

```cron
* * * * * /usr/bin/php /var/www/html/scripts/bsve_worker.php >> /var/log/bsve.log 2>&1
```

Verify with `sudo crontab -u www-data -l`. After a minute, `/var/log/bsve.log`
should exist and be empty — the worker ran, found nothing queued, and exited.

---

## Preflight check

`bsve_doctor.php` verifies everything the pipeline needs and prints a fix for
whatever is missing — PHP extensions, FFmpeg, the font, API key permissions,
the SDK and its HTTP client, the jobs directory, Apache's upload limits,
mail(), and the worker cron.

```bash
sudo php /var/www/html/scripts/bsve_doctor.php          # free checks only
sudo php /var/www/html/scripts/bsve_doctor.php --api    # also makes ONE real Claude call
```

Run it as root so it can read the `www-data` crontab and check the permissions
on `/etc/bsve/config.php`. Use `--api` before a live test to confirm the server
has outbound HTTPS to api.anthropic.com — if it doesn't, renders silently fall
back to non-AI plans. It exits non-zero if anything is a hard failure.

---

## 3. Testing a render by hand

```bash
# Show the FFmpeg command a job would run, without rendering:
php /var/www/html/scripts/bsve_worker.php --job=<job-id> --dry-run

# Force one job through, even if it already ran:
php /var/www/html/scripts/bsve_worker.php --job=<job-id>
```

Every job writes `/var/lib/bsve/<job-id>/render.log` — the Claude plan,
the validated plan, the exact FFmpeg command, and FFmpeg's own output.

---

## How the AI planning works

`bsve_request_plan()` sends Claude the project (titles, captions, requested
transition, and each clip's measured duration) and asks for a **render plan** as
JSON, constrained by a schema. Claude decides caption wording and placement,
transition timing, cover and ending copy, and audio fades.

The plan is never trusted. `bsve_validate_plan()` runs every field through a
whitelist or a clamp:

- transition style must be one of the known FFmpeg `xfade` names
- transition duration is forced below half the shortest clip
- caption positions must be one of `top` / `bottom` / `left` / `right`
- any clip Claude drops is added back with the user's own settings
- all durations and font sizes are clamped to sane ranges

FFmpeg is then invoked as an **argv array** (no shell), and all user text reaches
`drawtext` through `textfile=` sidecar files — so a caption containing quotes,
colons or commas cannot break, or escape, the filter graph.

Cost: roughly one Opus request per render, on a small prompt. To trade quality
for cost, change `BSVE_MODEL` in `bsve_config.php` to `claude-sonnet-5`.

---

## Known limits (v1)

- **The sound track replaces the clips' own audio.** If no sound track is
  uploaded, the finished video is silent. Mixing original clip audio under the
  music is not implemented yet.
- Clips are never trimmed; each plays in full.
- Rendering is single-threaded and serial — one job at a time, by design, so a
  long render cannot starve the web server.


---

## Users, registration and projects

- Users register once (`scripts/bsve_register.php`) in the same `bluesky.customers`
  table as Blue Sky Post, under app code **1002** (`BSVE_APP_CODE`). The server
  needs `/var/www/html/includes/bluesky_db.php` (already there for Blue Sky Post).
  The app asks the server to check registration before uploading any clips.
- Names: the profile and registration page also take an optional **middle name**
  and **suffix** (Sr., Jr., I, II, III …) so customers with common names can be
  told apart. This needs three new columns on `customers`; run once, as a MySQL
  user that may ALTER (the web user can't):
  `sudo mysql bluesky < backend/customers_name_columns.sql`
  (`bsve_doctor.php` warns until it's done; registration keeps working without
  it, but the extra name parts are not saved). A new customer whose full name
  (first + middle + last + suffix, any case) already exists in the same app gets
  a two-digit number: `Tony D Shen, Sr.` → `Tony D Shen, Sr., 01`, `…, 02`.
  The number lives in `name_seq`; names are never rewritten.
- Subscriptions: one person can use several Blue Sky apps, so access is kept in
  two tables, `apps` (the catalog: 1001 Blue Sky Post, 1002 this app, 1003 bsved)
  and `app_subscriptions` (one row per customer per app: status `Active`,
  `Unsubscribed` or `Suspended`, dates, notes). Before it accepts an upload, the
  server checks that the customer's subscription to this app is **Active**; the
  app shows the server's message otherwise. Create the tables and back-fill every
  existing customer as Active, once, as a MySQL admin:
  `sudo mysql bluesky < backend/apps_and_subscriptions.sql`
  (until then nothing is checked, so the order of deploy and SQL doesn't matter).
  A customer with no subscription row counts as subscribed and gets an Active
  row. Change a status with `sudo php /var/www/html/scripts/app_subscriptions.php
  set <email> <app_id> <Active|Unsubscribed|Suspended> ["note"]` (installed by the
  bsved deploy) or `list [email]`. Rows are never deleted, so the history stays.
- Each user's videos live in `uploads/First_Middle_Last_Suffix_ID/<project>/<project>.mp4`
  (middle name and suffix left out when empty, e.g. `Tony_D_Shen_Sr_12`; the ID
  already makes it unique, so the two-digit number is not part of it).
  Folders made before this change keep their old `First_Last_ID` name.
- A project is identified by its title (case and spacing ignored). Making a
  video with the title of an existing project replaces that video and keeps its
  link; any other title creates a new project.
- Videos made before this change were published directly under `tmp/bsve/<job>/`.
  They are no longer linked from anywhere; `bsve_doctor.php` flags leftovers.

## How the app uploads

A single request holding every clip made the phone build the whole multipart
body in memory and crash with large videos. The app now uploads in steps
(`bsve_upload.php`): `start` (text only, creates the job) -> one streamed
`file` request per clip and for the sound track -> `finish` (queues the job).
Each file only has to fit PHP's `upload_max_filesize` / `post_max_size`, not
the total. Jobs left in the `uploading` state for over a day are deleted by the
worker.
