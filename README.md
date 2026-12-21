# ORION CAFE SPOT Loyalty System

One Laravel application with separate public customer and protected staff areas. Both use the same customers, stamp cycles, transactions, reward history, and database.

## Routes

- `/` is the public customer homepage.
- `/join` self-registers customers with first name, last name, and birthday only.
- `/card/{private-token}` is the customer's bookmarkable private card link. The 256-bit link token is hashed in the database and is separate from the QR token. Customers should save the link; there is no recovery path without verified contact details.
- `/wifi` shows configured WiFi instructions and credentials, if supplied.
- `/feedback` accepts unauthenticated feedback; feedback from a private card link is associated with that customer.
- `/admin/login` and `/admin/*` are the separate staff-only website. Customer pages do not show admin navigation.

The QR secret is encrypted in the database and hashed separately for staff scan lookup. The QR contains only a random token. Customer stamp changes remain unavailable on public routes. Stamp mutations use the existing authenticated, transactional admin endpoints.

## Local setup

```powershell
composer install
Copy-Item .env.example .env
php artisan key:generate
php artisan migrate
php artisan staff:create "Cafe Admin" admin@example.com --role=admin
php artisan serve
```

Use `http://127.0.0.1:8000` for the customer site and `/admin/login` for staff. The account creation command asks for a password and there is no public staff registration. The `customer:create` command has been removed; customers join at `/join`.

## Customer privacy and rewards

Duplicate name and birthday matches are blocked with a safe warning; records are never merged. If a customer loses their private card link, they must ask cafe staff for help because registration collects no verified recovery contact. Birthday is never shown on the public card or placed in the QR. Card responses are private and non-cacheable.

Five stamps unlock Free Upsize; redemption does not deduct stamps. Ten stamps unlock Free Coffee; redemption alone completes the current `stamp_cycles` row and starts a new cycle. Staff must redeem an earned Free Upsize before redeeming Free Coffee, so an unclaimed reward is not discarded. Historical stamps and redemptions remain stored.

## WiFi and feedback

Set `ORION_WIFI_SSID` and `ORION_WIFI_PASSWORD` in the environment. The web page provides instructions; mobile browsers cannot reliably join WiFi networks automatically, so the page never claims a connection succeeded.

Feedback is stored in the private `feedback` table, rate-limited, validated, and does not request contact details.

## Google Wallet

The card only shows an enabled Wallet action when all three environment settings exist: `GOOGLE_WALLET_ISSUER_ID`, `GOOGLE_WALLET_CLASS_ID`, and `GOOGLE_WALLET_SERVICE_ACCOUNT_JSON_BASE64`. The class must first exist in the Google Wallet issuer account, and the service account must be authorized by that issuer. Create and test an issuer, class, service account, and real pass before enabling it. Google Issuer accounts start in Demo Mode; only issuer admins/developers and listed test accounts can save passes until Google grants publishing access. [Issuer publishing access requirements](https://developers.google.com/wallet/retail/loyalty-cards/test-and-go-live/request-publishing-access). The Wallet save link uses a signed service-account JWT and stable object ID; staff stamp changes PATCH that same object when it exists. If the Google API is unreachable, the web card remains available and the sync is logged.

Google documents browser issuance through a signed JWT Add-to-Wallet link [here](https://developers.google.com/wallet/retail/loyalty-cards/web), and individual pass updates through the loyalty object PATCH API [here](https://developers.google.com/wallet/reference/rest/v1/loyaltyobject/patch). Google Wallet issuer registration, class setup, API authorization, and publishing approval are account prerequisites; this repo cannot grant them.

## Render and Supabase

The Docker image and `render.yaml` target PHP 8.2 and PostgreSQL. Set `DB_URL` to a TLS-enabled Supabase PostgreSQL URL, `APP_URL` to the HTTPS Render URL, and configure the one-time `ORION_BOOTSTRAP_ADMIN_*` secrets for first startup. Remove those bootstrap variables after the first admin is created. Customer/stamp data belongs in Supabase, not Render's ephemeral filesystem. Render Free can sleep and Supabase Free may pause on low activity; neither guarantees always-on service. Set WiFi or Wallet environment values only if you have their real configuration.

## Verification

```powershell
php artisan test
php artisan view:cache
php artisan view:clear
```

The camera scanner requires HTTPS on a phone outside localhost. Physical Android/iPhone camera and live Google Wallet/Supabase behavior must be verified after deployment with real device access and credentials.
