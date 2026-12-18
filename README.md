# wp-reservation-to-crm

## Public booking form

Add the booking form to a page with the `[mahan_clinic_booking]` shortcode. Set its `locale` attribute to choose the language for that form:

```text
[mahan_clinic_booking locale="fa"]
[mahan_clinic_booking locale="ar"]
[mahan_clinic_booking locale="en"]
```

Supported locales are Persian (`fa`), Arabic (`ar`), and English (`en`). The selected locale is fixed for the visitor's booking flow and determines translated copy, text direction, and calendar conventions. If `locale` is omitted or unsupported, the form uses the WordPress site locale when supported, then falls back to Persian.
