# Hostinger Node.js production configuration

These are instructions only. No hosting, DNS or production data was changed.

## Application routing

Keep Laravel as the only sitemap/robots generator. Nuxt now forwards:

| Public URL | Laravel upstream |
| --- | --- |
| `https://thevtravel.com/sitemap.xml` | `<LARAVEL_ORIGIN>/seo/sitemap` |
| `https://thevtravel.com/robots.txt` | `<LARAVEL_ORIGIN>/seo/robots` |

The extensionless aliases use the same controllers as Laravel’s existing root endpoints. They avoid static `/robots.txt` locations in webserver configurations, including Herd’s inherited 404 behavior. Do not add static robots/sitemap files, a second generator, or additional nginx/Apache rewrites on the public Node.js site.

## hPanel settings

In the Node.js website’s Build and output settings, select the **server-side Nuxt** preset, Node **24.11 or newer within 24.x**, the frontend repository root, npm and build command `npm run build`. The Node entry file is `.output/server/index.mjs`; the server artifact is `.output`, including `.output/public`. Do not select static Vue/Vite hosting or publish only `.output/public`. Keep Hostinger’s generated routing configuration; do not replace its `.htaccess`. Let the platform assign the listening port.

Set these in the Node app’s Environment Variables, substituting the real Laravel HTTPS origin:

```dotenv
NODE_ENV=production
NUXT_PUBLIC_SITE_URL=https://thevtravel.com
NUXT_PUBLIC_API_BASE_URL=https://<ACTUAL_LARAVEL_HOST>/api/public
NUXT_PUBLIC_LOCATION_API_URL=https://<ACTUAL_LARAVEL_HOST>/api/public/locations
NUXT_CRAWLER_BACKEND_URL=https://<ACTUAL_LARAVEL_HOST>
```

`NUXT_CRAWLER_BACKEND_URL` is server-only. It must be the Laravel origin, not the frontend origin or `/api/public`; pointing it to the frontend would create a loop. These process variables must be available at runtime, not just in an uploaded `.env` file.

Laravel configuration:

```dotenv
APP_URL=https://<ACTUAL_LARAVEL_HOST>
FRONTEND_URL=https://thevtravel.com
SEO_PUBLIC_BASE_URL=https://thevtravel.com
SEO_SITEMAP_CACHE_TTL=3600
```

Use Laravel’s existing production setup for public storage and allow browser access from `https://thevtravel.com` to the public API/media. Build Laravel’s configuration cache after setting variables. The actual backend hostname is not supplied and must be substituted; no backend subdomain has been invented.

## Post-install checks

1. Both public crawler URLs must return 200. Sitemap content type: `text/xml` (or XML equivalent); robots: `text/plain`.
2. Parse the XML and verify all URLs start with `https://thevtravel.com/`, with six locale prefixes and no Arabic, admin/API, review-token or unapproved legal URLs.
3. Robots must declare `Sitemap: https://thevtravel.com/sitemap.xml`; retain public crawl access.
4. Verify canonical, reciprocal hreflang and media URLs on English and translated pages.
5. CMS model edits invalidate sitemap data; its one-hour TTL bounds other changes. No static sitemap cron job is needed.

Hostinger supports server-side Nuxt and configurable build/entry/environment settings. Its generated deployment files are managed by the platform. See [Hostinger’s Node.js instructions](https://www.hostinger.com/support/how-to-deploy-a-nodejs-website-in-hostinger/) and [Nuxt’s server deployment reference](https://github.com/nuxt/nuxt/blob/main/docs/1.getting-started/16.deployment.md).
