# Contributing to Plugin Hub

Thank you for your interest in contributing to Plugin Hub! This document provides guidelines and instructions for contributing.

## Code of Conduct

- Be respectful and constructive
- Welcome newcomers and help them learn
- Focus on what is best for the community
- Show empathy towards other community members

## How to Contribute

### Reporting Bugs

Before creating a bug report:
1. Check existing issues to avoid duplicates
2. Collect relevant information (versions, environment, steps to reproduce)

When creating a bug report, include:
- **Clear title**: Summarize the issue in one line
- **Description**: Detailed explanation of the problem
- **Steps to reproduce**: Numbered list of exact steps
- **Expected behavior**: What should happen
- **Actual behavior**: What actually happens
- **Environment**:
  - WordPress version
  - PHP version
  - Plugin version
  - Browser (if relevant)
  - Server environment
- **Screenshots**: If applicable
- **Error messages**: Full text from logs

### Suggesting Features

Feature requests are welcome! Include:
- **Clear use case**: Why is this needed?
- **Proposed solution**: How would it work?
- **Alternatives**: What other approaches did you consider?
- **Additional context**: Screenshots, examples, etc.

### Pull Requests

1. **Fork the repository**
   ```bash
   # Click "Fork" on GitHub, then:
   git clone https://github.com/YOUR-USERNAME/plugin-hub.git
   cd plugin-hub
   git remote add upstream https://github.com/Open-WP-Club/plugin-hub.git
   ```

2. **Create a branch**
   ```bash
   # For features
   git checkout -b feature/your-feature-name

   # For bug fixes
   git checkout -b fix/bug-description

   # For documentation
   git checkout -b docs/what-you-updated
   ```

3. **Make your changes**
   - Follow the [coding standards](.claude/coding-standards.md)
   - Add/update PHPDoc comments
   - Include inline comments for complex logic
   - Update documentation if needed

4. **Test thoroughly**
   - Test on a clean WordPress installation
   - Test with WordPress 6.5 and 7.2
   - Test with supported PHP versions (8.2+)
   - Check for PHP errors and warnings
   - Verify AJAX functionality
   - Test security (nonces, capabilities, escaping)

   Automated tests run without WordPress and must pass before you open a pull request:

   ```bash
   composer install && composer test   # PHPUnit: logic, AJAX handlers, list tables, admin page render
   npm install && npm test             # JavaScript: assets/js/script.js in jsdom
   composer phpstan                    # static analysis
   ```

   WordPress is replaced by small stubs in `tests/`. Add a stub next to the existing ones
   (`wp-api-stubs.php`, `wp-ajax-stubs.php`, `wp-fakes.php`) rather than loading WordPress.

5. **Commit your changes**
   ```bash
   # Use conventional commits format
   git commit -m "feat: add new feature"
   git commit -m "fix: resolve bug with..."
   git commit -m "docs: update documentation for..."
   git commit -m "style: fix code formatting in..."
   git commit -m "refactor: improve structure of..."
   git commit -m "test: add tests for..."
   git commit -m "chore: update dependencies"
   ```

6. **Push to your fork**
   ```bash
   git push origin your-branch-name
   ```

7. **Create Pull Request**
   - Go to the original repository
   - Click "New Pull Request"
   - Select your branch
   - Fill in the PR template

### Pull Request Guidelines

Your PR should:
- ✅ Have a clear, descriptive title
- ✅ Reference related issues (e.g., "Fixes #123")
- ✅ Include a description of changes
- ✅ Follow coding standards
- ✅ Include tests if applicable
- ✅ Update documentation if needed
- ✅ Have no merge conflicts
- ✅ Pass all checks (if automated testing is set up)

### PR Review Process

1. **Automated checks** (if configured)
   - Code standards (PHPCS)
   - Static analysis (PHPStan)
   - Automated tests

2. **Code review**
   - Maintainer reviews code
   - May request changes
   - Discussion and iteration

3. **Approval and merge**
   - Once approved, maintainer merges
   - Branch is deleted
   - Issue is closed

## Development Setup

### Requirements
- WordPress 6.5+ (tested to 7.2)
- PHP 8.2+
- Git
- Code editor
- Local development environment

### Setup Steps

1. **Clone and install**
   ```bash
   git clone https://github.com/Open-WP-Club/plugin-hub.git
   cd plugin-hub
   ```

2. **Install dev dependencies** (optional)
   ```bash
   composer install
   ```

3. **Enable debugging**
   ```php
   // In wp-config.php
   define( 'WP_DEBUG', true );
   define( 'WP_DEBUG_LOG', true );
   define( 'WP_DEBUG_DISPLAY', false );
   define( 'SCRIPT_DEBUG', true );
   ```

4. **Read the documentation**
   - [Overview](.claude/overview.md)
   - [Architecture](.claude/architecture.md)
   - [Coding Standards](.claude/coding-standards.md)
   - [Development Guide](.claude/development.md)

## Coding Standards

### PHP
- Follow [WordPress Coding Standards](https://developer.wordpress.org/coding-standards/wordpress-coding-standards/php/)
- Use PHP 8.2+ features (namespaces, type hints)
- Use K&R bracing style
- Use tabs for indentation
- Use Yoda conditions
- Add PHPDoc to all methods

Example:
```php
/**
 * Short description.
 *
 * @since  1.1.0
 * @param  string $param Description.
 * @return bool          Description.
 */
public function example_method( $param ) {
    if ( 'value' === $param ) {
        return true;
    }
    return false;
}
```

### Security
- **Always** verify nonces
- **Always** check capabilities
- **Always** sanitize input with `wp_unslash()`
- **Always** escape output
- Use `wp_send_json_*()` for AJAX responses

### Internationalization
- Use text domain: `plugin-hub`
- Use translation functions: `__()`, `_e()`, `esc_html__()`, etc.
- Add translator comments for context

```php
/* translators: %s: Plugin name */
sprintf( esc_html__( 'Installing %s', 'plugin-hub' ), $name );
```

### JavaScript
- Use jQuery (WordPress bundled)
- Properly enqueue scripts
- Use localized data for AJAX URL and nonce
- Handle errors gracefully

### CSS
- Use tabs for indentation
- Follow WordPress CSS standards
- Keep specificity low
- Comment complex rules

## Testing

### Manual Testing Checklist
- [ ] Plugin activates without errors
- [ ] Plugin deactivates cleanly
- [ ] Admin menu appears correctly
- [ ] Plugin list loads from GitHub
- [ ] Install functionality works
- [ ] Update functionality works
- [ ] Activate/deactivate works
- [ ] Delete functionality works
- [ ] Settings persist correctly
- [ ] Cache refresh works
- [ ] No PHP errors or warnings
- [ ] No JavaScript console errors
- [ ] Nonce verification works
- [ ] Capability checks work
- [ ] All output is escaped
- [ ] All input is sanitized

### Automated Tests

| Suite | Command | Needs |
|-------|---------|-------|
| PHP unit tests (PHPUnit) | `composer test` | PHP 8.2+ |
| JavaScript unit tests (jsdom) | `npm test` | Node 22.22+ |
| Static analysis | `composer phpstan` | PHP 8.2+ |
| Coding standards | `composer phpcs` | PHP 8.2+ |
| End-to-end (Playwright + wp-env) | `npm run test:e2e` | Docker, Node 22.22+ |
| End-to-end on a multisite network | `npm run test:e2e:multisite` | Docker, Node 22.22+ |
| Mutation testing (Infection) | `composer mutation` | Docker |

#### End-to-end tests

The e2e suite drives a real WordPress in a browser: it installs, activates,
updates, rolls back, pins, deactivates and deletes a plugin, checks the
automatic rollback after a failed health check, restores a backup, manages an
MU plugin, saves settings, exports and imports the configuration and runs the
`wp plugin-hub` CLI commands.

It also covers updates that do not start in Plugin Hub (WordPress' background
updater, "Update now" on the Plugins screen, Dashboard > Updates), checksum
verification of every release including tampered packages, ETag revalidation,
the Site Health checks, and runs axe-core accessibility checks (WCAG 2.2 AA) on
Plugin Hub's screens, the update dialog and the dashboard widget.

It never talks to GitHub. The fixture plugin in
`tests/e2e/plugins/plugin-hub-e2e-mocks/` answers every GitHub request (catalog,
releases, release zips, the MU plugin tree) and the post-update health check
from local fixtures, so the results are the same every time and work offline.

```bash
npm install
npm run test:e2e:install   # once: downloads Chromium for Playwright
npm run env:start          # starts WordPress on http://localhost:8890 (admin / password)
npm run test:e2e           # runs the suite; starts wp-env itself if it is not running
npm run test:e2e:ui        # the same in Playwright's interactive UI
npm run env:stop           # stops the containers
```

- The site runs the minimum supported PHP (8.2). CI also runs the newest
  (8.6); locally use `WP_ENV_PHP_VERSION=8.6 npm run env:start` (run
  `npm run env:destroy` first when switching versions).
- `npm run env:start:multisite` starts a second WordPress, a network, on
  http://localhost:8892 (`.wp-env.multisite.json`); `npm run test:e2e:multisite`
  tests network activation, network admin screens, sub-site administrators and
  shared MU plugins there. Stop it with `npm run env:stop:multisite`.
- Change the port with `WP_ENV_PORT`, and point the tests at it with `WP_BASE_URL`.
- Failed tests keep a trace, screenshot and video; open the report with
  `npx playwright show-report`.
- Never install the fixture plugin on a real site.

#### Markup snapshots

The list-table rows, the dashboard widget and the Site Health results are compared with files in `tests/fixtures/snapshots/`. After an intended markup or wording change, rewrite them with `HUB_UPDATE_SNAPSHOTS=1 vendor/bin/phpunit` and review the diff before committing.

#### Mutation testing

`composer mutation` runs [Infection](https://infection.github.io/) in a PHP 8.6
Docker container (Infection needs PHP 8.3+, and the container brings pcov, so
nothing is installed on your machine). It changes `includes/` in small ways and
reports every change no unit test noticed; the HTML report is in
`infection/infection.html`. Limit a run with
`composer mutation -- --filter=class-policy.php`. CI runs it on every push.
- `package.json` has `overrides` for `rimraf` and `express`. They pull in patched
  versions of `glob`, `minimatch` and `qs` that `@wordpress/env` does not require
  yet (dev-only; nothing of this ships with the plugin). Remove them once
  `npm audit` is clean without them.

### Code Quality Tools

Run PHP CodeSniffer:
```bash
composer phpcs
```

Auto-fix issues:
```bash
composer fix
```

Run static analysis:
```bash
composer phpstan
```

## Documentation

### Code Documentation
- Add PHPDoc to all classes, methods, and properties
- Include `@since` tags
- Document parameters and return types
- Add inline comments for complex logic

### User Documentation
- Update `readme.txt` for user-facing changes
- Update `.claude/` documentation for technical changes
- Include examples where helpful

### Commit Messages
Use conventional commits format:
```
<type>: <description>

[optional body]

[optional footer]
```

Types:
- `feat`: New feature
- `fix`: Bug fix
- `docs`: Documentation only
- `style`: Code style (formatting, missing semi-colons, etc.)
- `refactor`: Code refactoring
- `test`: Adding tests
- `chore`: Maintenance

Example:
```
feat: add support for private repositories

Add GitHub token authentication to support private repos.
Includes new settings page for token management.

Closes #45
```

## Release Process

For maintainers releasing new versions:

1. **Update version numbers**
   - `plugin-hub.php` header
   - `PLUGIN_HUB_VERSION` constant
   - `readme.txt` stable tag

2. **Update changelog**
   - `readme.txt` changelog section
   - Document all changes since last release

3. **Test thoroughly**
   - Fresh WordPress install
   - Upgrade from previous version
   - All functionality

4. **Create release**
   ```bash
   git tag -a vX.Y.Z -m "Release version X.Y.Z"
   git push origin vX.Y.Z
   ```

5. **GitHub release**
   - Create release on GitHub
   - Include changelog
   - `.github/workflows/release.yml` builds and attaches `{repository}.zip`,
     `{repository}.zip.sha256` and a signed build provenance attestation
     (`gh attestation verify {repository}.zip --repo Open-WP-Club/{repository}`).
     Other Open WP Club plugins should publish the same `.sha256` asset:
     Plugin Hub verifies every release with it, rollbacks included.

6. **Catalog sync**
   - `catalog.json` in `Open-WP-Club/.github` picks up the new version
     automatically from the GitHub release; no manual edit needed

## Quality checks

`composer install` also installs git hooks from
[openwpclub/dev-tools](https://github.com/Open-WP-Club/dev-tools): the
pre-commit hook checks the staged files (coding standard and security sniffs,
secrets, `ABSPATH` guards), the pre-push hook runs every check, PHPStan and the
tests included. Run them yourself with `composer check`, and let PHPCS fix the
formatting with `vendor/bin/owc-check --fix`. CI runs the same checks.

Findings that predate the checks are listed in `phpcs.baseline.xml` and
`phpstan-baseline.neon`; new code must be clean. When you fix one, run
`vendor/bin/owc-check --baseline` to shrink the baseline.

## Questions?

- **Documentation**: Check `.claude/` directory
- **Issues**: GitHub Issues
- **Discussion**: GitHub Discussions (if enabled)

## License

By contributing, you agree that your contributions will be licensed under the GPL-2.0+ license.

---

Thank you for contributing to Plugin Hub! 🎉
