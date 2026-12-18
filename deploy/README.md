# Deploying to Hostinger

This guide works for Hostinger shared/business hosting (hPanel, or the cPanel product). You need:
- **PHP 8.3**
- **MySQL**
- **SSH access** (Business plan or higher). SSH is strongly recommended; there's a no-SSH path at the end.
- A **cron job**

> Do the steps in order. Commands in `code` run **on the server over SSH** unless they say "on your computer".

---

## 1. Prepare the hosting (once)

1. **PHP version:** hPanel → *Advanced → PHP Configuration* → choose **PHP 8.3**.
   Make sure these extensions are on: `pdo_mysql, mbstring, gd, zip, intl, bcmath, fileinfo, exif`.
2. **Database:** hPanel → *Databases → MySQL Databases* → create a database and a user. Write down the name, user and password.
3. **Email account for sending:** hPanel → *Emails* → create e.g. `noreply@your-domain.com`. Its SMTP settings are host `smtp.hostinger.com`, port `465`, SSL.
4. **SSH:** hPanel → *Advanced → SSH Access* → enable it and note the host, port and username.

## 2. Build the release (on your computer)

```bash
./deploy/build-release.sh
```

This creates `deploy/releases/shaheen-<date>.zip`, which contains the production assets and PHP dependencies. It contains no `.env` and no tests.

## 3. Upload

Upload the zip to your home folder, outside `public_html` (hPanel *File Manager* or `scp`). Then unzip it:

```bash
mkdir -p ~/shaheen-app && cd ~/shaheen-app
unzip -o ~/shaheen-*.zip
```

## 4. Configure `.env`

```bash
cd ~/shaheen-app
cp .env.production.example .env
nano .env        # fill in APP_URL, DB_*, MAIL_*, SUPER_ADMIN_*
php artisan key:generate --force
```

## 5. Point the domain at `/public`

**Option A (recommended):** hPanel → *Websites → your domain → Advanced → Change website root* (or cPanel *Domains*) → set it to `shaheen-app/public`.

**Option B (if you can't change the root):** serve the app from `public_html`.

```bash
cp -r ~/shaheen-app/public/. ~/public_html/
cp ~/shaheen-app/deploy/public_html/index.php ~/public_html/index.php
```

With option B, repeat the `cp -r …public/.` step on every update, because the built assets live in `public/build`.

## 6. First-time setup

```bash
cd ~/shaheen-app
php artisan migrate --force
php artisan db:seed --force          # settings, permissions, super admin from .env
php artisan storage:link             # uploaded logos/images
php artisan optimize                 # cache config, routes, views
```

Optional: add the starter categories, sectors, airlines and baggage types.

```bash
php artisan db:seed --class=MasterDataSeeder --force
```

After seeding, **remove `SUPER_ADMIN_PASSWORD` from `.env`**, then log in and change your password under *My Profile*.

> **Using option B?** `storage:link` creates the link inside `shaheen-app/public`. Also run:
> `ln -s ~/shaheen-app/storage/app/public ~/public_html/storage`

## 7. Cron (required: sends all emails and runs nightly jobs)

hPanel → *Advanced → Cron Jobs* → **Custom**, every minute (`* * * * *`):

```
cd /home/USERNAME/shaheen-app && /usr/bin/php artisan schedule:run >> /dev/null 2>&1
```

Replace `USERNAME` with your Hostinger username. Run `pwd` in SSH to see the full path. Every minute this:
- sends queued emails (`queue:work --stop-when-empty`)
- marks departed flights each night at 00:05
- prunes activity-log rows older than 365 days, once a week

## 8. Check it works

1. Open the site and log in as the super admin.
2. **Admin → Settings:** set your WhatsApp number, contact details and admin notification emails, then press **Send test email**.
3. Register a test agent from another browser. You should get the "approval needed" email within about a minute (that's the cron at work).

---

## Updating to a new version

On your computer:

```bash
./deploy/build-release.sh
```

Upload the new zip, then on the server:

```bash
cd ~/shaheen-app
php artisan down
unzip -o ~/shaheen-<new>.zip        # keeps your .env and storage/app/public uploads
php artisan migrate --force
php artisan db:seed --class=PermissionSeeder --force   # adds any new permissions
php artisan optimize:clear && php artisan optimize
php artisan up
```

With option B (`public_html`), copy `public/.` again as in step 5.

## Automatic deploys (GitHub Actions)

Once this is set up, `git push` to `main` deploys by itself:
1. GitHub runs the tests and the code-style check (on every branch).
2. If they pass on `main`, it builds the assets and PHP dependencies, puts the site in maintenance mode, uploads the code over SSH, and runs `deploy/remote-deploy.sh` on the server: migrate, add new permissions, cache, maintenance off.

The workflow is `.github/workflows/deploy.yml`. It never touches the server's `.env`, uploads (`storage/`) or the cron. If a step fails, the site **stays in maintenance mode** and GitHub emails you; fix the cause and re-run the job, or run `php artisan up` over SSH.

### Set it up (once)

**1. Do the first-time setup by hand first:** steps 1 and 4–7 above (hosting, `.env`, domain root, seeding, cron). The pipeline only updates an app that is already set up.

**2. Make a deploy key** on your computer. Leave the passphrase empty, because GitHub can't type one:

```bash
ssh-keygen -t ed25519 -C "github-deploy-shaheen" -f ~/.ssh/shaheen_deploy
```

**3. Allow that key on Hostinger:** hPanel → *Advanced → SSH Access* → *SSH keys* → add the contents of `~/.ssh/shaheen_deploy.pub` (the **.pub** file).

**4. Get the server's fingerprint** (replace the port and host with the ones on the SSH Access page):

```bash
ssh-keyscan -p 65002 123.45.67.89
```

**5. Add the settings on GitHub:** repository → *Settings → Secrets and variables → Actions*.

| Type | Name | Value |
|---|---|---|
| Secret | `SSH_HOST` | SSH IP or host from hPanel |
| Secret | `SSH_PORT` | SSH port from hPanel (Hostinger usually uses `65002`) |
| Secret | `SSH_USER` | SSH username, e.g. `u123456789` |
| Secret | `SSH_PRIVATE_KEY` | Whole contents of `~/.ssh/shaheen_deploy` (the file **without** .pub) |
| Secret | `SSH_KNOWN_HOSTS` | All the lines `ssh-keyscan` printed in step 4 |
| Variable | `DEPLOY_PATH` | Full path of the app, e.g. `/home/u123456789/shaheen-app` (run `pwd` over SSH) |
| Variable | `PUBLIC_HTML_PATH` | **Option B only:** e.g. `/home/u123456789/public_html`. Leave it out for option A |
| Variable | `PHP_BIN` | Optional. Only if `php -v` over SSH is not 8.3, e.g. `/opt/alt/php83/usr/bin/php` |

**6. Optional: approve each deploy.** After the first run, *Settings → Environments → production → Required reviewers* adds an "Approve" button before every deploy.

### Everyday use

- Push to `main` → tests → deploy, in about 3–5 minutes. Watch it under the repository's *Actions* tab.
- Push to any other branch → tests only.
- Redeploy without a new commit: *Actions → Test and deploy → Run workflow* on `main`.
- Roll back: `git revert` the bad commit and push. Database migrations are **not** rolled back automatically.

## No SSH?

1. Upload and extract the zip with *File Manager*, and edit `.env` there.
2. Generate an app key on your computer and paste it into `.env` as `APP_KEY=base64:...`:

```bash
docker compose exec app php artisan key:generate --show
```

3. Import the database: export your local DB with phpMyAdmin (localhost:8081) and import it in hPanel → *phpMyAdmin*. Or run migrations once through a temporary cron job, `php artisan migrate --force`, then delete that cron.
4. The cron from step 7 still works without SSH.

## Troubleshooting

| Symptom | Fix |
|---|---|
| Blank page / 500 | Check `storage/logs/laravel-*.log`. Usually a wrong DB password or `APP_KEY` missing. |
| Emails not arriving | Is the cron running? Check that `jobs` has no rows stuck. Use Settings → *Send test email*. |
| Images 404 | Run `php artisan storage:link` (plus the `public_html` link for option B). |
| Styles missing | `public/build` wasn't uploaded, or with option B it wasn't copied to `public_html`. |
| "419 Page expired" | `APP_URL` must match the real https domain, and `SESSION_SECURE_COOKIE=true` needs HTTPS (enable free SSL in hPanel). |
