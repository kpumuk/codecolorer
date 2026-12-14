# CodeColorer

Mature WordPress plugin. GeSHi syntax highlighter. Supports posts, inline code, RSS, comments.

## Files

- `codecolorer.php`: loader/hooks/runtime guard
- `codecolorer-core.php`: shortcode parse, comment protect/restore, GeSHi render, wrappers
- `codecolorer-options.php`: shortcode/admin options, defaults, normalize
- `codecolorer-admin.php`: settings UI
- `tests/test_helper.php`: fake WP funcs + test helpers
- `tests/wpunit/*`: real WordPress integration tests
- `bin/install-wp-tests.sh`: official-style WordPress test suite installer
- `bin/release-wordpress-org.sh`: WordPress.org SVN release script
- `.wordpress-org/assets/`: WordPress.org plugin-directory assets

## How it works

- Main shortcode: `[cc]...[/cc]`
- Inline shortcode: `[cci]...[/cci]`
- Comments path hides shortcode on `pre_comment_content`, restores later. Easy security footgun.
- Follow WordPress plugin best practices. Sanitize early, escape late, keep broad WP/PHP compatibility.
- When touching attrs/output, use WP helpers, not raw concat:
  - sanitize: `sanitize_key`, `sanitize_html_class`, `sanitize_text_field`
  - escape: `esc_attr`, `esc_html`

## Dev

- Tooling: `mise` + Composer + `pnpm`
- Install: `mise install && mise run bootstrap`
- WP local: `mise run wp-start`
- Site: `http://localhost:8888`

## Tests

- Main: `mise run test`
- WP integration: `mise run test-wp`
- Direct unit: `vendor/bin/phpunit --configuration tests/phpunit9.xml`
- Direct WP: `vendor/bin/phpunit --configuration tests/phpunit-wp.xml`
- Old PHP check: GH Actions matrix tests every minor `7.0` to `8.5`
- WP CI check: GitHub Actions tests WordPress `6.7`, `6.8`, `6.9`, `7.0`, `7.1`, `7.2` on real WP core
- Local old PHP smoke: Docker `php:7.0-cli` + PHPUnit 6.5.14

## Notes

- Local WP env uses `wp-env`
- Package manager is `pnpm`, not `npm`
- CI is GitHub Actions, not CircleCI
- `.distignore` excludes dev files from plugin zip
- Releases are tag-driven: plain tags like `0.13.0`
- WordPress.org SVN is a deploy target, not the source of truth
- Release version touchpoints: `codecolorer.php` plugin header + `CODECOLORER_VERSION`, `readme.txt` stable tag + changelog, `README.md` release example, `js/tinymce_plugin.js` metadata, `bin/release-wordpress-org.sh` tag example/error text
