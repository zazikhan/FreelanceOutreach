# Freelance Outreach

A self-hosted, one-by-one cold email app for freelancers and small agencies. You write each email yourself, and the app sends it through Brevo. It also tracks opens and clicks, pulls replies from your Gmail inbox, reminds you to follow up and keeps your replied leads in one place.

PHP + MySQL/MariaDB, no frameworks, no build step. It runs on shared hosting or a small VPS.

## Features

- **Compose:** write personal emails one at a time, with merge tags (`{{first_name|there}}`), spintax (`{Hi|Hello}`) and an optional HTML signature.
- **Replies:** a dedicated page for people who wrote back.
  - Shows who is waiting on you.
  - Lead stages: New, Interested, Meeting, Won, Not interested.
  - Notes and reminder dates per lead.
  - Stars, filters and sorting, plus CSV export.
- **Mailbox:** a Gmail-style view with one conversation per person. It has folders, tags, stars, archive, trash, bulk actions and search.
- **Reply intake:** reads your reply mailbox (e.g. Gmail with an App Password) over IMAP and matches each reply to the email it answers.
- **Follow-ups:** scheduled, threaded "Re:" follow-ups that stop automatically when the person replies.
- **Campaigns:** multi-step sequences with preview and test send. Lead sources include the TierOneLeads API and an inbound webhook.
- **Tracking:** open and signed click tracking, each optional.
- **Pacing:** daily cap, a sending window by day and time zone, a warm-up ramp and random delays.
- **Compliance:** one-click unsubscribe (List-Unsubscribe + RFC 8058) and a footer with your postal address. There is also a global suppression list of emails and domains. Brevo webhooks for bounces, complaints and unsubscribes stop sequences automatically.
- **Security:** login with optional two-factor (TOTP) and CSRF protection on every form. The IMAP password is encrypted at rest.

## Requirements

- PHP 7.4+ with the `pdo_mysql`, `mbstring`, `openssl` and `curl` extensions.
- MySQL 5.7+ or MariaDB 10.3+.
- A [Brevo](https://www.brevo.com) account. The free plan allows 300 emails a day, and the sending domain must be verified.
- Optional: a Gmail (or other IMAP) mailbox for replies.

## Install

1. Upload the files to your web root, for example `/var/www/outreach`. The PHP user (e.g. `www-data`) must own them.
2. Create an empty database and a database user.
3. Web server setup:
   - **Apache:** the included `.htaccess` files handle routing and block `app/` and `storage/`.
   - **nginx:** send unknown paths to `/index.php?r=<path>`. Return 404 for `/app/`, `/storage/` and dotfiles, and pass only `index.php`, `cron.php` and `install.php` to PHP.
4. Open `https://your-domain/install.php` and fill in the database details and an admin login. The installer checks the required PHP extensions above (including `openssl`, which encrypts the reply-mailbox password at rest), creates the tables and writes `app/config.php` with freshly generated secret keys. It then deletes itself.
5. Add a cron job that runs every minute as the PHP user:
   ```
   * * * * * /usr/bin/php /var/www/outreach/cron.php
   ```
6. Log in and open **Settings** to fill in:
   - your Brevo API key and verified sender;
   - your postal address for the footer;
   - your time zone and sending window;
   - the reply mailbox, your signature and two-factor login.
7. In Brevo:
   - authenticate your domain (SPF, DKIM, DMARC);
   - add the webhook URL shown in Settings.

Schema upgrades run automatically (`SCHEMA_VERSION` in `app/bootstrap.php`).

## Your keys stay private

`app/config.php` (database password and app secrets) is created by the installer and is git-ignored. API keys and mailbox passwords are entered in Settings and stored in your database. None of them belong in the repository.

## Use responsibly

Cold email is regulated (CAN-SPAM, GDPR/PECR, CASL and others).

- Use a real postal address in the footer.
- Honour opt-outs (this is automatic).
- Only email relevant business contacts.
- Keep bounces and complaints low, or your sending provider may suspend you.

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md) for the local setup and how to submit a pull request.

## Credits

Developed by **Nauman Saeed**: [www.NaumanSaeed.com](https://www.NaumanSaeed.com) · info@naumansaeed.com

Released under the MIT License (see `LICENSE`). Keep the developer credit in the app footer and login screen.
