# Contributing to Freelance Outreach

Thanks for helping improve this app. Small, focused pull requests are welcome.

## How to contribute

1. Fork the repo and create a branch from `main`, e.g. `fix/install-openssl-check`.
2. Make one change per pull request, and explain in the PR description what it fixes and how you tested it.
3. Keep the code PHP 7.4 compatible — no frameworks, no build step.
4. Do not commit `app/config.php`, API keys, mailbox passwords, or anything under `storage/` (they are git-ignored for a reason).

## Local setup

You need PHP 7.4+ with the `pdo_mysql`, `mbstring`, `openssl` and `curl` extensions, and MySQL 5.7+ or MariaDB 10.3+.

```bash
git clone https://github.com/mewingle/FreelanceOutreach.git
cd FreelanceOutreach
# Create an empty database, e.g. `outreach`, in MySQL/MariaDB first.
php -S localhost:8000
```

Then open `http://localhost:8000/install.php` and fill in the database details and an admin login. The installer creates the tables, writes `app/config.php`, and (except on localhost) deletes itself.

No Brevo account or Gmail mailbox is needed to run the installer or browse the app — those are only needed in Settings to actually send mail and pull replies.

## Before you submit

- Run `php -l` on every PHP file you changed, e.g. `php -l install.php`.
- If you changed the installer, load `install.php` in the browser and confirm its checks list matches the extensions in the README's Requirements section.
- If you changed a page, load it and confirm it still renders without PHP errors.
