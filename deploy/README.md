# Deploying to Hostinger

The portal runs at **https://portal.shaheengroupoftravels.com** on Hostinger **Premium** shared hosting (hPanel).
The public website at **https://shaheengroupoftravels.com** is a separate repo and deploy (see "The website" below).

Every push to `main` tests the code and deploys it automatically. Most days you only need "Everyday use".

---

## How it is set up (live)

| What | Where |
|---|---|
| Portal code (Laravel app) | `/home/u409280480/shaheen-portal` (outside the web root, so `.env` and code can't be downloaded) |
| Portal web root | `~/domains/shaheengroupoftravels.com/public_html/portal` is a **symlink** → `/home/u409280480/shaheen-portal/public` (hPanel created the subdomain folder inside the main site's folder) |
| Portal settings | `/home/u409280480/shaheen-portal/.env`: only on the server, never in git, never overwritten by a deploy |
| Website | `~/domains/shaheengroupoftravels.com/public_html` (everything except the `portal` link) |
| Database | MySQL `u409280480_new`, user `u409280480_shaheen_got`, host `localhost` (from the server) |
| Outgoing mail | `noreply@shaheengroupoftravels.com` via `smtp.hostinger.com:465` (SSL) |
| PHP | 8.3 at `/usr/bin/php` (default CLI and web) |
| SSH | `217.65.157.22`, port `65002`, user `u409280480`. Deploy key on the Mac: `~/.ssh/shaheen_deploy`. Checked host keys: `~/.ssh/shaheen_known_hosts` |

### GitHub repos

| Repo | Role |
|---|---|
| `serviceshaheengroupoftravels-prog/portal-shaheen-got` | **Deploys the portal.** Holds the Hostinger secrets. |
| `MuazamMughal/shaheen-got` | Mirror. Runs the tests; its deploy job fails with "Missing GitHub settings" on every push. That is expected and harmless. **Never add the Hostinger secrets here**, or two deploys would run against the same server at once. |

The local checkout's `origin` pushes to **both** repos (it fetches from MuazamMughal):

```bash
git remote -v   # origin has two (push) lines
git push        # sends main to both
```

To set this up again on another computer:

```bash
git remote set-url --add --push origin git@github.com:MuazamMughal/shaheen-got.git
git remote set-url --add --push origin https://github.com/serviceshaheengroupoftravels-prog/portal-shaheen-got.git
```

### Hostinger limits that matter

Hostinger disables these PHP functions, for the web **and** the command line: `exec`, `shell_exec`, `system`, `passthru`, `proc_open`, `popen`, `symlink`, `link`. As a result:

- **`php artisan schedule:run` does not work.** The scheduler starts each task through `proc_open`, so it logs "The Process class relies on proc_open" and does nothing. The cron jobs below run each task directly instead. `routes/console.php` still defines the schedule, which the local Docker `worker` uses.
- **`php artisan storage:link` fails** ("Call to undefined function exec()"). Use `ln -s` (the deploy script does).
- `php artisan about` fails too. It's only informational.

---

## Everyday use

- **Push to `main`** → tests and Pint → deploy, in about 2–3 minutes. Watch it under *Actions* in `portal-shaheen-got`.
- **Push to another branch** → tests only.
- **Redeploy without a new commit:** *Actions → Test and deploy → Run workflow* on `main`.
- **Roll back:** `git revert` the bad commit and push. Database migrations are **not** rolled back automatically.
- If a deploy fails after "Maintenance mode on", the site **stays in maintenance mode**. Fix the cause and re-run the job, or run `php artisan up` over SSH.

What a deploy does (`.github/workflows/deploy.yml`):
1. Installs PHP packages (`composer install --no-dev`), **then** builds the assets. The build imports Ziggy from `vendor/`, so this order matters.
2. Turns maintenance mode on, then uploads the code with `rsync --delete`. It never touches `.env`, `storage/`, `public/storage` or cached files.
3. Runs `deploy/remote-deploy.sh` on the server: `config:clear` → `migrate` → `optimize:clear` → `PermissionSeeder` → storage link (if missing) → `optimize` → `queue:restart` → `up`.
   Migrate runs before the full cache clear because the cache lives in the database (`CACHE_STORE=database`).

### Editing `.env` on the server

```bash
ssh -i ~/.ssh/shaheen_deploy -o UserKnownHostsFile=~/.ssh/shaheen_known_hosts -p 65002 u409280480@217.65.157.22 -t nano shaheen-portal/.env
```

Save with Ctrl+O, Enter; exit with Ctrl+X. Put a value in double quotes if it has spaces or `#`. **The settings are cached**, so after any edit run:

```bash
ssh -i ~/.ssh/shaheen_deploy -o UserKnownHostsFile=~/.ssh/shaheen_known_hosts -p 65002 u409280480@217.65.157.22 'cd shaheen-portal && php artisan config:cache'
```

Never paste passwords into chats, tickets or git.

---

## Cron jobs (hPanel → Advanced → Cron Jobs → Custom)

| Schedule | Command | What it does |
|---|---|---|
| `* * * * *` | `cd /home/u409280480/shaheen-portal && /usr/bin/php artisan queue:work --stop-when-empty --tries=3 --max-time=50` | Sends queued emails |
| `5 0 * * *` | `cd /home/u409280480/shaheen-portal && /usr/bin/php artisan flights:mark-departed` | Marks departed flights each night |
| `0 0 * * 1` | `cd /home/u409280480/shaheen-portal && /usr/bin/php artisan activitylog:clean --force` | Prunes activity-log rows older than 365 days, weekly |

If you add a task to the schedule in `routes/console.php`, add a matching cron job here too.

---

## GitHub settings (portal-shaheen-got → Settings → Secrets and variables → Actions)

| Type | Name | Value |
|---|---|---|
| Secret | `SSH_HOST` | `217.65.157.22` |
| Secret | `SSH_PORT` | `65002` |
| Secret | `SSH_USER` | `u409280480` |
| Secret | `SSH_PRIVATE_KEY` | Contents of `~/.ssh/shaheen_deploy` (the file **without** `.pub`). Copy it with `pbcopy < ~/.ssh/shaheen_deploy` |
| Secret | `SSH_KNOWN_HOSTS` | Contents of `~/.ssh/shaheen_known_hosts` (from `ssh-keyscan -p 65002 217.65.157.22`, checked against the fingerprints on hPanel's SSH Access page) |
| Variable | `DEPLOY_PATH` | `/home/u409280480/shaheen-portal` |
| Variable | `PUBLIC_HTML_PATH` | **Not set.** Only for a server where the web root can't point at `public/` (see "Option B" below) |
| Variable | `PHP_BIN` | **Not set.** Only if `php -v` over SSH is not 8.3 |

Optional: *Settings → Environments → production → Required reviewers* adds an "Approve" button before every deploy.

---

## Setting it up from scratch

Use this for a new server or a rebuild. The live server is already done.

1. **hPanel:**
   - PHP 8.3 (*Advanced → PHP Configuration*), with `pdo_mysql, mbstring, gd, zip, intl, bcmath, fileinfo, exif`.
   - *Advanced → SSH Access* → **Enable**, and add the public key (`~/.ssh/shaheen_deploy.pub`) under *SSH keys*.
   - *Databases*: create a database and a user.
   - *Emails*: create `noreply@…`.
   - *Domains → Subdomains*: create `portal`, then turn on SSL for it.
2. **Deploy key** (on your computer, once): `ssh-keygen -t ed25519 -C "github-deploy-shaheen" -f ~/.ssh/shaheen_deploy -N ""`.
3. **Server folders** (over SSH). Replace the empty subdomain folder with a link to the app's `public/`:
   ```bash
   mkdir -p ~/shaheen-portal/public
   cd ~/domains/shaheengroupoftravels.com/public_html
   rm portal/default.php && rmdir portal
   ln -s /home/u409280480/shaheen-portal/public portal
   ```
4. **`.env`:** copy `.env.production.example` to `~/shaheen-portal/.env` and fill it in. Generate `APP_KEY` on the server with `echo "base64:$(openssl rand -base64 32)"`, because `artisan key:generate` needs the code, which isn't uploaded yet. Run `chmod 600 .env`.
5. **GitHub settings** as in the table above, then **push or Run workflow**. This uploads the code and runs the migrations.
6. **First-time data** (over SSH, once):
   ```bash
   cd ~/shaheen-portal
   php artisan db:seed --force                                # settings, permissions, super admin from .env
   php artisan db:seed --class=MasterDataSeeder --force       # optional starter lists
   [ -L public/storage ] || ln -s "$PWD/storage/app/public" public/storage
   php artisan optimize
   ```
   Then remove the `SUPER_ADMIN_PASSWORD` value from `.env`, run `php artisan config:cache`, log in, and change the password under *My Profile*.
7. **Cron jobs** as in the table above.
8. **Check:** log in, go to *Admin → Settings*, set the WhatsApp number, contact details and admin notification emails (addresses that **exist**), and press **Send test email**.

### Option B (only if the web root can't point at `public/`)

Copy `public/` into the web root and use `deploy/public_html/index.php`, which expects the app at `../shaheen-app` relative to the web root. Edit that path to match. Set the `PUBLIC_HTML_PATH` variable so each deploy copies `public/` again. The live server doesn't need this, because the symlink does the same job.

### Without SSH or GitHub (manual release)

`./deploy/build-release.sh` builds `deploy/releases/shaheen-<date>.zip` (assets and PHP packages, no `.env`, no tests) using Docker. Upload it to the server, unzip it into the app folder, then run the commands from step 6 and `php artisan migrate --force`.

---

## The website (shaheengroupoftravels.com)

A static site in its own repo, `serviceshaheengroupoftravels-prog/shaheen-got` (local folder `/Users/mac/shaheen-website`). Its deploy uploads only into the main `public_html` without `--delete`. It removes only files it uploaded itself, and refuses any folder that contains a Laravel app or "portal". So it never touches the `portal` link, and the portal deploy never touches the website. See that repo's README.

---

## Troubleshooting

| Symptom | Fix |
|---|---|
| Blank page / 500 | Read `storage/logs/laravel-<date>.log`. Usually a wrong DB password, or `.env` edited without `php artisan config:cache`. |
| Deploy fails at "Build production assets" | `vendor/` missing: composer must run first (it does in the workflow) |
| `Table '…cache' doesn't exist` | Migrations haven't run yet. Run `php artisan migrate --force` before any `cache:clear` / `optimize:clear` |
| `Call to undefined function …exec()` | Hostinger blocks `exec`; e.g. for `storage:link` use `ln -s` instead |
| `The Process class relies on proc_open` | Something ran `schedule:run` (or `about`). Use the direct cron jobs above. |
| Emails not arriving | Is the every-minute cron there? Check that the `jobs` table isn't growing. Bounce "User doesn't exist" means the **recipient** mailbox isn't real; the sending side is fine. |
| Images 404 | `public/storage` link is missing: `ln -s "$PWD/storage/app/public" public/storage` in the app folder |
| "419 Page expired" | `APP_URL` must be `https://portal.shaheengroupoftravels.com`, and SSL must be on for the subdomain |
| Site stuck on "maintenance" | A deploy failed midway. Fix it and re-run, or `php artisan up` |
