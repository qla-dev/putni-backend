# Putni nalozi API

Laravel 12 JSON API for the Expo app. It provides Google and Apple social
authentication with Sanctum bearer tokens and four authenticated travel-order
CRUD operations: list, create, update, and delete.

```bash
composer install
php artisan migrate
php artisan serve --host=0.0.0.0
```

Set the platform-specific `GOOGLE_WEB_CLIENT_ID`, `GOOGLE_IOS_CLIENT_ID`, and
`GOOGLE_ANDROID_CLIENT_ID` values and `APPLE_CLIENT_IDS` in `.env`.
`GOOGLE_CLIENT_IDS` may additionally contain a comma-separated allowlist.
The Android OAuth client must be registered for package `radni.qla.dev` and
the production signing-certificate SHA-1. Feature tests require a dedicated
local MySQL database named `putni_nalozi_testing`; run them with `php artisan test`.

API routes are under `/api`, including `/api/auth/google`,
`/api/auth/apple`, and `/api/travel-orders`.

## Premium travel orders

A standard order costs 1 credit and holds up to 10 receipt images. Creating
an order with `premiumReceiptImages` set to `true` costs 5 credits in total
and allows up to 50 images.

To upgrade an existing order, send `PATCH /api/travel-orders/{clientId}`
with `{"premiumReceiptImages":true}`. The backend deducts 4 additional credits
from the same personal or shared balance used for order creation. Insufficient
credits return HTTP 422 and leave the order unchanged. Repeating the upgrade
is free. A later sync with `false` cannot undo a paid upgrade.

New clients should send only the upgrade PATCH and read the updated balance
from `GET /api/auth/me`. Android 1.0.3 build 16 first calls
`POST /api/auth/credits/consume` four times. Each call prepays one credit.
The backend tracks up to four outstanding credits per user and paying account.
The next successful upgrade uses those credits and charges only the difference.
These calls carry no order ID, so an interrupted sequence leaves the prepayment
available for that user's next upgrade on the same account.

Run the migration for `premium_upgrade_prepayments` before enabling the new
backend. Existing premium orders receive the 50-image limit automatically.

## Dynamic exports

Authenticated clients discover export options with `GET /api/exports` and
download a file with
`GET /api/travel-orders/{travelOrder}/exports/{exportName}?currency=EUR`.

Export route names come from `export_formats.name`. The mobile app renders the
API response dynamically, so adding or changing an active export does not
require a frontend change.

To add an export:

1. Add or update its record in `Database\Seeders\ExportFormatSeeder`.
2. Point `handler` to an existing generator, or add a backend generator in
   `TravelOrderExportService`.
3. Run `php artisan db:seed --class=ExportFormatSeeder`.

The seeded formats are `pdf`, `pantheon`, `spica`, `option`, `skula`,
`infonet`, and `dynamics`.

---

<p align="center"><a href="https://laravel.com" target="_blank"><img src="https://raw.githubusercontent.com/laravel/art/master/logo-lockup/5%20SVG/2%20CMYK/1%20Full%20Color/laravel-logolockup-cmyk-red.svg" width="400" alt="Laravel Logo"></a></p>

<p align="center">
<a href="https://github.com/laravel/framework/actions"><img src="https://github.com/laravel/framework/workflows/tests/badge.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/dt/laravel/framework" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/v/laravel/framework" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/l/laravel/framework" alt="License"></a>
</p>

## About Laravel

Laravel is a web application framework with expressive, elegant syntax. We believe development must be an enjoyable and creative experience to be truly fulfilling. Laravel takes the pain out of development by easing common tasks used in many web projects, such as:

- [Simple, fast routing engine](https://laravel.com/docs/routing).
- [Powerful dependency injection container](https://laravel.com/docs/container).
- Multiple back-ends for [session](https://laravel.com/docs/session) and [cache](https://laravel.com/docs/cache) storage.
- Expressive, intuitive [database ORM](https://laravel.com/docs/eloquent).
- Database agnostic [schema migrations](https://laravel.com/docs/migrations).
- [Robust background job processing](https://laravel.com/docs/queues).
- [Real-time event broadcasting](https://laravel.com/docs/broadcasting).

Laravel is accessible, powerful, and provides tools required for large, robust applications.

## Learning Laravel

Laravel has the most extensive and thorough [documentation](https://laravel.com/docs) and video tutorial library of all modern web application frameworks, making it a breeze to get started with the framework.

You may also try the [Laravel Bootcamp](https://bootcamp.laravel.com), where you will be guided through building a modern Laravel application from scratch.

If you don't feel like reading, [Laracasts](https://laracasts.com) can help. Laracasts contains thousands of video tutorials on a range of topics including Laravel, modern PHP, unit testing, and JavaScript. Boost your skills by digging into our comprehensive video library.

## Laravel Sponsors

We would like to extend our thanks to the following sponsors for funding Laravel development. If you are interested in becoming a sponsor, please visit the [Laravel Partners program](https://partners.laravel.com).

### Premium Partners

- **[Vehikl](https://vehikl.com/)**
- **[Tighten Co.](https://tighten.co)**
- **[WebReinvent](https://webreinvent.com/)**
- **[Kirschbaum Development Group](https://kirschbaumdevelopment.com)**
- **[64 Robots](https://64robots.com)**
- **[Curotec](https://www.curotec.com/services/technologies/laravel/)**
- **[Cyber-Duck](https://cyber-duck.co.uk)**
- **[DevSquad](https://devsquad.com/hire-laravel-developers)**
- **[Jump24](https://jump24.co.uk)**
- **[Redberry](https://redberry.international/laravel/)**
- **[Active Logic](https://activelogic.com)**
- **[byte5](https://byte5.de)**
- **[OP.GG](https://op.gg)**

## Contributing

Thank you for considering contributing to the Laravel framework! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

If you discover a security vulnerability within Laravel, please send an e-mail to Taylor Otwell via [taylor@laravel.com](mailto:taylor@laravel.com). All security vulnerabilities will be promptly addressed.

## License

The Laravel framework is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).
