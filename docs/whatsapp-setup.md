# Turn on WhatsApp booking messages

The code is ready. It stays off until you add three values from Meta. Do this yourself: the keys are secret, so don't paste them in chat.

## Part 1: get the three values (about 20 minutes)

1. Open https://developers.facebook.com, log in with Facebook, and create an app. Pick the **WhatsApp** use case.
2. Open **API Setup**. Meta gives you a free test number.
3. Under **To**, add your own WhatsApp number. Meta sends a code to that phone; type it in. A test number can message up to 5 phones added this way.
4. Click **Generate access token**. Keep the page open.
5. In `config/config.php`, fill in the `whatsapp` line:
   - `token`: the access token
   - `phone_id`: the **Phone number ID** (an ID, not the phone number)
   - `account_id`: the **WhatsApp Business Account ID**

## Part 2: get the message approved (2 minutes, then wait up to 24 hours)

Meta must approve the message text once.

```powershell
C:\xampp\php\php.exe scripts\whatsapp.php template
```

Check on it later. You want `APPROVED`:

```powershell
C:\xampp\php\php.exe scripts\whatsapp.php status
```

If Meta says `REJECTED`, the reason is shown. Too many emojis is one possible reason. The text is in `src/BookingMessage.php`.

## Part 3: test it (2 minutes)

Put your own number in place of the X's:

```powershell
C:\xampp\php\php.exe scripts\whatsapp.php test 03XXXXXXXXX
```

Then book a slot on the site with an account that has your number, and tick **Send my booking details on WhatsApp**. Demo accounts (`@kickslot.test`) are never messaged, because their numbers are made up.

## Part 4: live site

1. The first token expires quickly. Make a permanent one: Business Settings > System users > Add, give it the app and the WhatsApp account, then generate a token with `whatsapp_business_messaging` and `whatsapp_business_management`.
2. In the live site's phpMyAdmin, run `add-whatsapp.sql` once (the build makes it in `deploy/`).
3. Build and upload as usual. The build copies the three values into the live config.

To message everyone, not only 5 test phones, add a real phone number in Meta and use its ID. Meta charges for each delivered template message, so check its price list first: https://developers.facebook.com/docs/whatsapp/pricing

## How it works (for the viva)

1. The player ticks the box. We save yes in `users.whatsapp_ok`, because Meta only allows messages to people who agreed.
2. When payment is confirmed, the booking values go into the `whatsapp_outbox` table.
3. The same background job that sends email (`tick.php`) sends the waiting messages to Meta's Cloud API over HTTPS.
4. If sending fails, it tries again, up to 5 times. The booking is never affected.
5. Email and WhatsApp share one template in `src/BookingMessage.php`, so they always say the same thing.
