# WordPress Theme + Migration Toolkit

Lightweight Hello Elementor child theme scaffold with WP-CLI migration scripts for importing static HTML content into WordPress while preserving URL slugs, SEO metadata, and generating server redirect rules.

Built as a reference implementation for nonprofit organization directory sites.

## Structure

```
theme/
  style.css          Child theme stylesheet (global design tokens)
  functions.php      CPT registration, performance tweaks, SEO helpers
  theme.json         WordPress 6.x global settings (colors, typography, spacing)

migration/
  migrate-html-posts.php        WP-CLI command to import HTML files as posts
  verify-slugs.php              WP-CLI command to verify slugs post-migration
  redirect-map-generator.php    WP-CLI command to generate .htaccess / Nginx redirects
```

## Migration Commands

```bash
# Import HTML files as Resources (custom post type)
wp nd-migrate import --source=./html-export --post-type=nd_resource --dry-run

# Verify all expected slugs exist in the database
wp nd-verify slugs --expected=slugs.txt --post-type=nd_resource --check-yoast

# Generate Apache redirect rules from a CSV mapping
wp nd-redirects generate --map=redirects.csv --output=.htaccess --type=apache

# Verify redirects are working on a staging domain
wp nd-redirects verify --map=redirects.csv --domain=https://staging.example.org
```

## Theme Features

- Hello Elementor child theme with zero render-blocking additions
- Global design tokens via CSS custom properties and theme.json
- "Resources" Custom Post Type with hierarchical category taxonomy
- Yoast SEO integration (sitemap, breadcrumbs, meta fields)
- Performance: emoji removal, head cleanup, font preconnect hints
