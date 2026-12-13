# KOCHAT storefront

Single-page jewelry storefront (`index.html`) in French (default), Arabic (RTL) and English, with a small PHP backend (`api.php`) for accounts, the owner portal and order records.

## Files

| File | Purpose |
| --- | --- |
| `index.html` | Storefront and owner portal (Tailwind, Lucide, Chart.js from CDNs) |
| `api.php` | JSON API: `bootstrap`, `login`, `signup`, `logout`, `place_order`, and owner-only `save_product`, `replace_products`, `delete_product`, `add_worker`, `save_credits`, `delete_worker` |
| `lib.php` | Database connection, auto-created tables, sessions, rate limiting |
| `setup.php` | One-time owner account creation (delete it after use) |
| `config.sample.php` | Template for `config.php` (git-ignored) |
| `.htaccess` | Blocks web access to config and helpers on Apache hosts |

## Deploy (InfinityFree or any PHP 8 + MySQL host)

1. In the hosting control panel, create a MySQL database and note its host, name, user and password.
2. Copy `config.sample.php` to `config.php`, fill in the database details, and set `setup_key` to a long random string.
3. Upload every file in this repo plus `config.php` to `htdocs/`. Tables are created automatically on the first request.
4. Open `https://your-site/setup.php`, enter the setup key, the owner email and a **new** password (12+ characters).
5. **Delete `setup.php` from the server.**
6. Log in on the site with the owner account. On the first owner login, the current catalog is copied to the database.

## Security model

- Passwords are stored only as `password_hash()` hashes in the database; the browser never stores them.
- The logged-in user lives in an HttpOnly, SameSite=Strict PHP session cookie. Every admin action is checked server-side with `require_owner()`; hiding buttons in the page is not relied upon.
- API writes must be JSON `POST`s, which plain cross-site HTML forms cannot send.
- Login, signup, orders and setup are rate-limited per IP.
- Order totals are recomputed on the server from catalog prices.
- Customer orders are still sent by WhatsApp from the confirmation screen; `place_order` keeps a copy for the owner's order count.

## Local development

```bash
cp config.sample.php config.php   # set db_driver => 'sqlite' and sqlite_path => dirname(__DIR__) . '/kochat-data/kochat.sqlite'
mkdir -p ../kochat-data            # outside the web root: php -S does not apply .htaccess rules
php -S 127.0.0.1:8770
# open http://127.0.0.1:8770/setup.php, then http://127.0.0.1:8770/
```

Without `api.php` (e.g. opening `index.html` directly) the catalog, cart and WhatsApp checkout still work, but login, signup and the owner portal are unavailable.
