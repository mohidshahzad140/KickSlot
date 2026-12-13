# Deploying KickSlot to a PHP + MySQL host

These steps are written for Hostinger's Premium shared plan (hPanel). Any cPanel host with PHP 8.2, MySQL and cron works the same way, with different menu names.

## 1. Build the upload on your PC

```
C:\xampp\php\php.exe scripts\build-deploy.php
```

This creates `deploy\` (git-ignored, never commit it):

- `deploy\site\`: the files to upload.
- `deploy\kickslot.sql`: the database to import.
- `deploy\ADMIN-LOGIN.txt`: the live admin login. Keep it private.

Every seeded account gets a new random password, so `password123` does not work on the live site. Run the build again whenever you change code, then upload the changed files.

## 2. Buy hosting and a domain

1. Buy a plan with PHP 8.2+, MySQL, cron jobs and SSL. Hostinger Premium includes a free domain for a year.
2. In hPanel → **Advanced → PHP Configuration**, pick PHP **8.2**.
3. In hPanel → **Security → SSL**, turn on the free SSL. It can take up to 15 minutes.

## 3. Create the database

1. Go to hPanel → **Databases → Management**.
2. Create a database and a user, and note the database name, user and password. Hostinger adds a prefix such as `u123456789_kickslot`.
3. Open **phpMyAdmin** for that database → **Import** → choose `deploy\kickslot.sql` → **Import**.

## 4. Fill in the live config

1. Open `deploy\site\config\config.php` in a text editor.
2. Replace the `CHANGE_ME` values:
   - `name`, `user`: the database details from step 3, and `pass`: replace `PASTE_MYSQL_PASSWORD_HERE` with the database password. Keep `host` as `localhost`.
   - `app_url`: your site address, for example `https://kickslot.pk`, with no trailing slash.
3. Leave `mail` and `mock_secret` as they are.

## 5. Upload the files

1. Go to hPanel → **Files → File Manager** → `public_html`.
2. Delete the host's default `default.php` / `index.php` if there is one.
3. Upload everything inside `deploy\site\`, including the hidden `.htaccess`, so that `public_html` contains `index.html`, `api/`, `public/`, `src/` and the other folders.
   - The easiest way: zip the *contents* of `deploy\site`, upload the zip, then right-click it → **Extract**.
4. Make sure `public_html/public/img/arenas` and `public_html/data` are writable. Set the folders to permission 755, which is the default.

## 6. Turn on reminders (cron)

1. Go to hPanel → **Advanced → Cron Jobs** → **Custom**.
2. Command: `/usr/bin/php /home/<your-user>/public_html/scripts/tick.php`. hPanel shows the exact path.
3. Schedule: every minute (`* * * * *`). If the host limits that, every 5 minutes is fine.

## 7. Check it

1. Open `https://<your-domain>/`. It should go to `/public/index.html` and show the venues.
2. Open `https://<your-domain>/config/config.php`. It must show "not found". If it shows anything else, stop and fix `.htaccess`.
3. Log in with `deploy\ADMIN-LOGIN.txt` and look at the admin page.
4. Sign up as a new player with your own email, book a slot, and pay with the mock gateway.
5. Check that the confirmation email arrives.
   - **If no email arrives,** the host may block Gmail SMTP. In config set `'driver' => 'log'`. Bookings still work; emails are written to `data/mail.log` instead.

## Notes

- Payments are mock: no real money moves.
- Venue names, phones and Google ratings are real public listings. Prices are made up, and the footer says KickSlot is not affiliated with the venues. Keep that disclaimer if you share the site widely.
- The seeded owner accounts (`owner@`, `owner2@`) now have unknown random passwords. To give a friend an owner account, have them sign up, then change their role in phpMyAdmin (`users.role = 'owner'`) and set `arenas.owner_id` to their user id.
