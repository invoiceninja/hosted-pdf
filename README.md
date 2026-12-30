# Hosted PDF

This Laravel 13 service uses SnapPDF 7 and Chrome or Chromium to render supplied HTML as PDF.

## Local setup

Use PHP 8.4.1 or later in the 8.x series with ZIP, DOM, XML, GD, cURL, mbstring and the standard Laravel extensions. Install Composer 2 and a Chrome or Chromium executable.

```sh
composer install
cp -n .env.example .env
php artisan key:generate
```

Generate the application key only for a new installation. Keep the existing key when upgrading. Set `SNAPPDF_EXECUTABLE_PATH` in `.env` to the absolute path of the browser, or run `vendor/bin/snappdf download` to use SnapPDF's bundled browser installation.

Run `php artisan serve` for local development. For Octane with the Swoole extension installed, use `php artisan octane:start --server=swoole`. Set `OCTANE_SERVER` to match the installed server. The default RoadRunner configuration requires separate RoadRunner packages and a server binary.

## API

| Request | Input | Response |
| --- | --- | --- |
| POST /api | `html` string | Binary PDF |
| GET /api/version | None | Cached Invoice Ninja version |

The PDF response uses `application/pdf` with the inline filename `ninja.pdf`. Send `Accept: application/json` for JSON validation errors. URL-to-PDF rendering has been retired. Clients must send the HTML document to `POST /api`.

## Preparing invoices

Use UTF-8 HTML up to 12 MiB, subject to the web server and PHP request limits. For best results, embed company logos and other images as base64 data URIs. Private assets must be embedded by the caller.

The service handles `img src`, SVG image references, HTML backgrounds and ordinary CSS `url(...)` images. It uses the primary image rather than responsive variants. For PNG, JPEG, GIF and WebP, it checks the MIME type and dimensions, then rewrites one frame as PNG or JPEG. Missing, blocked or invalid images become transparent placeholders.

For vector logos and QR codes, use `<img src="data:image/svg+xml;base64,...">` with UTF-8 SVG and `xmlns="http://www.w3.org/2000/svg"` on the root. The renderer accepts a static subset including shapes, paths, text, transforms, local gradients and simple inline styles. Remote SVGs and SVGs containing unsupported content such as scripts, event handlers, DTDs, stylesheets, animations or external references become placeholders.

Swiss QR bills can include the central cross as a single `<image>` with a `data:image/png;base64,...` source in either `href` or `xlink:href`. The renderer checks and re-encodes the PNG and counts its pixels toward the document limit. Other embedded formats, multiple images and conflicting sources cause the entire SVG to become a placeholder.

Embedded SVGs are limited to 512 KiB decoded, 4,096 elements and 32 levels of nesting. Use unitless or `px` dimensions up to 8,192 pixels per side. For omitted or `100%` dimensions, the service estimates the size from the `viewBox` or falls back to 300 by 150 pixels. These dimensions count toward the same pixel limits as raster images.

Public HTTPS images must use a hostname on port 443. The server fetches them directly with TLS verification and Symfony's private network guard. It follows no redirects and forwards no request credentials. Repeated sources share a result only within the current document. Allow up to 3 seconds per transfer within an 8-second fetch window. Limits are 64 distinct sources, 5 MiB per raster image, 6 megapixels per image, 24 megapixels in total and 12 MiB of resulting image URIs.

Inline styling, embedded fonts and clickable payment links can remain. Scripts, remote stylesheets and external web fonts are blocked. Use installed fonts or embed fonts as `data:font/...` to preserve layout.

The browser content policy is a document-level control. For untrusted production traffic, isolate the browser from internal networks and sensitive files. SnapPDF 7 includes `--no-sandbox` by default. Run Chrome in a dedicated environment that supports sandboxing and restrict browser egress separately from the image fetcher.

## Verification

```sh
vendor/bin/phpunit
vendor/bin/phpstan analyse
composer check-platform-reqs
```

The browser test runs when `SNAPPDF_EXECUTABLE_PATH` is set. Other tests run without a browser or external services. For the optional Vite assets, use Node.js 22.12 or newer, run `npm ci`, then `npm run production`. The build writes to `public/build`.

## Deployment

Install from the lockfile with `composer install --no-dev --optimize-autoloader`. Configure the browser and PHP extensions on the worker host. Run `php artisan optimize` after setting the environment and restart long-running workers using the new PHP runtime. Run Laravel's scheduler every minute for the hourly `ninja:version` refresh.

For Redis with the bundled PHP client, set `REDIS_CLIENT=predis` and `CACHE_DRIVER=redis`. Beacon is disabled by default. Configure its key and queue workers when using asynchronous metrics.
