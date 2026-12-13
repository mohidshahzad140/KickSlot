# KickSlot

**Pick a slot. Play tonight.**

KickSlot is a website for booking a sports court in Faisalabad by the hour. Players see which hours are free, pick one and pay online or leave a deposit. Venue owners run their courts from a dashboard, and an admin checks every new venue.

Live demo: **https://kickslot.page.gd** (payments are simulated, so no real money moves)

![Home page](docs/screenshots/home.jpg)

## Screenshots

| Pick your hours | On a phone |
|---|---|
| ![Hour grid with prices](docs/screenshots/slots.jpg) | <img src="docs/screenshots/phone-slots.jpg" alt="Hour grid on a phone" width="260"> |

| My bookings | Owner dashboard |
|---|---|
| ![My bookings](docs/screenshots/bookings.jpg) | ![Owner dashboard](docs/screenshots/owner.jpg) |

## Features

**Players**
- Filter 40 venues in 13 areas by sport, price, facility and day
- See every hour of a court for the next 7 days, with its price
- Have the hour held for 10 minutes while paying
- Pay online with a discount, or pay a deposit and the rest in cash
- Cancel 3 hours or more before the game for a full refund
- Review a venue after the game

**Owners**
- Add a venue with courts, prices, opening hours and photos
- Block hours, cancel bookings and mark no-shows
- See revenue, occupancy and the busiest hours

**Admin**
- Approve or reject venues
- Ban users, hide reviews, add sports and retry failed emails

Six sports: futsal, padel, indoor cricket, badminton, table tennis and snooker.

## Tech stack

| Part | Technology |
|---|---|
| Frontend | HTML5, CSS3, JavaScript, GSAP, Lenis, Leaflet with OpenStreetMap |
| Backend | PHP 8.2, no framework |
| Database | MariaDB (MySQL) through PDO |
| Email | PHPMailer, or Google Apps Script on hosts that block SMTP |
| Local server | XAMPP |

## Folder structure

```
Frontend
  public/     HTML pages, css/, js/, img/, media/

Backend
  api/        JSON endpoints called by the pages
  src/        PHP classes with the booking, payment and security rules
  lib/        PHPMailer
  config/     config.example.php (your own config.php stays private)
  sql/        Tables, sample data and migrations
  scripts/    Database reset, background job, deployment
  tests/      217 automatic tests

docs/         Screenshots and setup guides
```

The two sides meet only through JSON, so either can change without the other as long as the answers keep their shape.

## Installation (Windows and XAMPP)

1. Install [XAMPP](https://www.apachefriends.org) with PHP 8.2. Start **Apache** and **MySQL** in its control panel.
2. Put this folder at `C:\xampp\htdocs\kickslot`. Keep the folder name `kickslot`.
3. Open PowerShell in that folder and copy the settings file:
   ```powershell
   copy config\config.example.php config\config.php
   ```
4. Make a random key, then paste it into `config\config.php` as `mock_secret`:
   ```powershell
   C:\xampp\php\php.exe -r "echo bin2hex(random_bytes(32));"
   ```
5. Create the database with the venues and sample bookings. This deletes any database already called `kickslot`:
   ```powershell
   powershell -ExecutionPolicy Bypass -File scripts\reset-dev-db.ps1
   ```
6. Open http://localhost/kickslot/

### Sample accounts

These work only on your own PC. The password for each is `password123`.

| Role | Email |
|---|---|
| Player | `player@kickslot.test` |
| Owner | `owner@kickslot.test` |
| Admin | `admin@kickslot.test` |

## Settings

The app reads `config/config.php`, which Git ignores. `.env.example` lists the same settings by name, with no real values. Email, Google login and WhatsApp stay off until you fill in their values.

- [Send email from Gmail](docs/gmail-setup.md)
- [WhatsApp messages](docs/whatsapp-setup.md)
- [Put the site online](docs/DEPLOY.md)

To send reminders and queued emails, run `C:\xampp\php\php.exe scripts\tick.php`. On a server, run it every minute.

## Tests

```powershell
C:\xampp\php\php.exe tests\run.php
```

The tests use their own database, `kickslot_test`, so your data is not touched.

## How double booking is stopped

The server checks that an hour is free before it saves a booking. Two players can still pass that check at the same moment, so the database has the last word: `booking_slots` has a unique key on court, date and hour. The second insert fails, and that player is told nothing was charged.

## Known limits

- Payments use a mock gateway.
- There is no "forgot password" page yet.
- Firefox and Safari are not tested yet.

## About

Made by Mohid Shahzad, The University of Faisalabad, for the Web Technologies course.

Venue names, phone numbers and Google ratings come from public Google Maps listings. Prices, hours and bookings are sample data. KickSlot is not affiliated with any venue.

The code is under the [MIT License](LICENSE). The licence does not cover the login videos, the venue data or the libraries, which keep their own terms.
