# RankKernel SEO & Schema Engine

> 100% free, lightweight SEO for WordPress, no paywalls, no upsell banners, no telemetry.

**Status: 0.3.0, approved on WordPress.org.** Install from the WordPress plugin directory, or upload the release ZIP.

## What it is

RankKernel is a modular WordPress SEO and structured-data plugin. A hard module gate keeps every optional part unloaded until you enable it: a module that is off costs zero hooks, zero queries, no bloat. Per-object SEO data lives in one meta key (`_rankkernel_meta_data`), and uninstall purge is an explicit, user-controlled choice.

## Core features

- **Metadata Engine.** SEO titles and meta descriptions, robots directives, canonical URLs, Open Graph and Twitter Card tags, sitewide templates with tokens, separator choice, per-post settings in the block editor and the classic metabox.
- **Content analysis.** Focus-keyword checks with live search-preview feedback in the editor.
- **XML sitemaps.** Index, posts, pages, taxonomies, authors and attachments, with image entries and modification dates.
- **Schema (JSON-LD).** Site identity, article and web page entities, breadcrumbs, FAQ and HowTo blocks, single-entity ownership per page.
- **Breadcrumbs.** Trail builder, `[rankkernel_breadcrumbs]` shortcode, Gutenberg block, single BreadcrumbList output.
- **Primary taxonomy.** Choose a representative category or term per post for breadcrumbs and schema.
- **Redirects.** Manual 301 rules plus automatic redirects when a published post slug changes; CSV export; spreadsheet-formula hardening.
- **404 monitor.** Records genuine missing-page traffic with retention window and row cap, ready to convert into redirects.
- **Robots and site files.** Robots.txt, llms.txt and .htaccess editors with consistency checks.- **Instant Indexing.** Optional IndexNow submissions, manual or automatic on publish and update.
- **Importer.** Settings and metadata from Yoast SEO, Rank Math and All in One SEO, plus redirect import and versioned settings transfer with on-screen review.
- **REST API (`rankkernel/v1`).** Settings, module toggles, content analysis, imports and the IndexNow log for supported integrations.

## Image SEO (optional, disabled by default)

- Image metadata inventory across the media library, including missing and deliberately empty alt text.
- Individual metadata editing and reviewed bulk suggestions from filename and title templates.
- Optional frontend automation that fills only missing alt text and titles, preserving authored and explicitly empty attributes.
- Conservative safeguards keep decorative, avatar and explicitly empty images untouched.
- Template suggestions are pattern-based, not image recognition.

## Elementor SEO (optional, disabled by default)

- Native RankKernel SEO panel inside the Elementor editor with General, Advanced, Schema and Social controls.
- Live and saved content analysis with focus keywords and search previews.
- Primary taxonomy selection and metadata save feedback with retry.
- Native breadcrumbs widget and explicit per-widget FAQ schema for accordion, toggle and tabs.
- Elementor-aware sitemap image discovery.
- Nested accordion content is excluded because answers live in containers that need frontend rendering. Elementor PRO workflows are untested.

## WooCommerce SEO (optional, disabled by default)

- Product metadata and templates with short-description fallback, product replacement variables and product-aware analysis.
- Shop metadata, product taxonomy defaults and primary-category support.
- Product and ProductGroup structured data with variant information, prices, sale schedules, stock states, identifiers, brands, reviews, images and galleries.
- Product-specific social metadata including Open Graph product tags.
- Gallery sitemap integration with caps, plus opt-in hidden and out-of-stock sitemap controls.
- Bounded variation processing: up to 25 variant nodes with truthful aggregate counts. Not every variation is always expanded into an individual schema entity.
- Product and category URL base removal, legacy identifier migration and storefront display changes are not included.

## Installation and configuration

1. Install RankKernel from the WordPress Plugins screen, or upload the `rankkernel` folder to `/wp-content/plugins/`.
2. Activate the plugin.
3. Open RankKernel in the WordPress admin menu.
4. Enable only the modules the site needs. Image SEO, Elementor and WooCommerce integrations stay disabled until enabled.
5. Configure sitewide metadata such as title and description templates.
6. Optionally enable XML sitemaps and visit `/sitemap_index.xml` to confirm availability.

Elementor and WooCommerce integrations activate only when the respective plugin is installed. Neither is a mandatory dependency. Network activation is not supported; activate RankKernel separately on each site.

## Compatibility

- Requires WordPress 6.5 or later, PHP 8.2 or later.
- Tested up to WordPress 7.2.
- Representative verified versions: WooCommerce 9.4.5 and 11.3.2, Elementor 3.21.8 and 4.4.3.
- Elementor PRO and other premium workflows are untested. Premium compatibility is not claimed.

## Development

```bash
composer install          # installs dev tooling (phpcs, phpstan, phpunit)
composer test             # PHPUnit (Brain Monkey, no database needed)
composer lint             # phpcs (WPCS + PSR-12 hybrid)
composer stan             # phpstan level 6
```

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md), issues first, `GH-<issue>` branches, owner merges. Report issues at [github.com/maulikbhalodiya/rankkernel/issues](https://github.com/maulikbhalodiya/rankkernel/issues).

## Links

- Repository: [github.com/maulikbhalodiya/rankkernel](https://github.com/maulikbhalodiya/rankkernel)
- WordPress.org: [wordpress.org/plugins/rankkernel](https://wordpress.org/plugins/rankkernel/)

## License

[GPL-2.0-or-later](LICENSE), the same license as WordPress itself.
