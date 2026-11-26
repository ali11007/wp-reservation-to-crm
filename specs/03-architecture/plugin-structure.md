# Plugin Structure

**Status:** Approved high-level structure; detailed classes deferred to implementation planning  
**Last updated:** 2026-11-26

```text
wp-reservation-to-crm/
├── wp-reservation-to-crm.php       # Bootstrap and WordPress hooks
├── composer.json                   # PSR-4 autoloading
├── package.json                    # @wordpress/scripts and frontend dependencies
├── src/
│   ├── Admin/                      # Restricted CRM settings screen
│   ├── Booking/                    # Service definitions, validation, domain DTOs
│   ├── Captcha/                    # Challenge creation and verification
│   ├── Crm/                        # Adapter interface and future CRM implementation
│   ├── Http/                       # REST controllers and request handling
│   ├── Logging/                    # Redacted file logging and rotation
│   └── Support/                    # Configuration, localization, shared utilities
├── assets/
│   └── src/                        # React source, styles, calendar components
├── build/                          # Committed @wordpress/scripts output and asset metadata
├── vendor/                         # Committed Composer production dependencies
└── tests/
    ├── php/
    └── js/
```

## Rules

- Source code uses modular namespaced PHP and Composer PSR-4 autoloading.
- The React application uses WordPress-provided packages, Polylang language context, and is built locally with `@wordpress/scripts`.
- `build/` and `vendor/` are release artifacts uploaded to shared hosting with the plugin.
- CRM implementations depend on an internal adapter interface so the UI and WordPress REST layer do not depend on unverified CRM details.
- No frontend artifact contains CRM credentials.
