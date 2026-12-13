# Send live emails from your Gmail

Right now Brevo's servers send our emails with a gmail.com sender, so Gmail often puts them in spam.
With this setup Google sends them itself. It takes about 15 minutes.

## 1. Copy the script

```powershell
C:\xampp\php\php.exe C:\xampp\htdocs\kickslot\scripts\gmail-setup.php
```

This copies the Google script to your clipboard with its own secret inside. Don't share that text.

## 2. Put it in your Google account

1. Open https://script.google.com with the Gmail account that should send the emails. Click **New project**.
2. Delete what is there, paste, and press Ctrl+S.
3. Click **Deploy > New deployment**. Click the gear and choose **Web app**.
4. Set **Execute as: Me** and **Who has access: Anyone**. Click **Deploy**.
5. Click **Authorize access** and choose your account. Google warns that it hasn't verified the app, because you just wrote it. Click **Advanced**, then **Go to ... (unsafe)**, then **Allow**. It only asks to send email as you. It can't read your mail.
6. Copy the **Web app URL**. It ends in `/exec`.

"Anyone" means anyone can reach the address, but the script refuses every request without the secret.

## 3. Save the address and test

```powershell
C:\xampp\php\php.exe C:\xampp\htdocs\kickslot\scripts\gmail-setup.php PASTE_THE_URL_HERE
```

You should get a "KickSlot test email". If it fails, nothing is saved and the site keeps using Brevo.

## 4. Rebuild and upload

```powershell
C:\xampp\php\php.exe C:\xampp\htdocs\kickslot\scripts\build-deploy.php --free --db-host=YOUR_DB_HOST --db-name=YOUR_DB_NAME --db-user=YOUR_USER --url=https://YOUR_SITE
```

It should say `Email on the live site: gmail_script`. Then:

```powershell
powershell -ExecutionPolicy Bypass -File C:\xampp\htdocs\kickslot\scripts\upload-ftp.ps1 -User YOUR_USER -Site https://YOUR_SITE
```

## Good to know

- **Limit:** a free Gmail account can send to about 100 people a day this way. After that, emails fail with "Daily Gmail limit reached". Retry them in Admin > Emails.
- **No doubles:** the script remembers each email for 30 minutes, so a retry doesn't send it twice.
- **Go back to Brevo:** delete `config/gmail.php`, then do step 4 again.
- **Turn it off:** in Apps Script, click **Deploy > Manage deployments > Archive**.
- **Changed the script?** Use **Manage deployments > Edit > New version**, so the address stays the same.
