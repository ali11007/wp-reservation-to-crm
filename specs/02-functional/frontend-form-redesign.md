# Public Booking Form Frontend Redesign

**Status:** Proposed implementation specification  
**Last updated:** 2026-12-18  
**Design reference:** [Figma booking form](https://www.figma.com/design/SFuXsmQ6nBONaDlt6udAfc/Untitled?node-id=0-1&p=f&t=ftHTduPumfmIH8Y7-0)  
**Scope:** The public `[mahan_clinic_booking]` shortcode output and its visitor-facing React UI. This document describes work to extract into implementation tasks; it does not change booking, REST, persistence, or CRM rules.

## 1. Goal

Replace the current generic public booking UI with the visual design and guided form flow shown in Figma. Preserve existing booking capabilities and safety behavior while restyling and reorganizing their presentation. Treat Figma as a minimum-state design: it shows the primary path and selected error/loading/outcome states; equivalent states for each language and responsive layout must be inferred from those examples.

## 2. Current implementation and data contract

- The shortcode is implemented in `src/PublicApi/BookingShortcode.php`; the React form and its presentation are in `assets/src/public.js`, with public styles in `assets/src/public/booking.css` and localized copy in `assets/src/public/translations.js`.
- `[mahan_clinic_booking locale="fa|ar|en"]` already accepts a locale attribute. It validates `fa`, `ar`, and `en`, otherwise falls back to the WordPress site locale and then Persian. It emits `initialLocale` and the matching `dir` on the mount element.
- The React app currently renders a language select and allows a visitor to change locale. Locale controls translations, RTL/LTR direction, calendar system/weekday convention, numeral display, terms, and CAPTCHA language.
- Initial data comes from the existing public REST API. `GET /services` provides active service records, localized names, age/gender eligibility, localized terms, and site timezone; choosing a service loads its assigned active doctors; choosing a doctor loads the 30-day local availability grid. CAPTCHA is generated on entering the verification step. These remain runtime data and must not be replaced with example copy shown in the Figma file.
- Hold lifecycle, field validation, session refresh recovery, CAPTCHA/terms requirements, safe result messaging, and REST contracts remain authoritative in `specs/02-functional/booking-ui-state-model.md`, `appointment-workflows.md`, and `functional-requirements.md`.

## 3. Shared design requirements

- Build the public form as a self-contained booking panel with a clinic header, booking-progress navigation, scrollable step body, and a persistent action footer. Follow the Figma visual language: warm off-white surfaces, deep navy header/text, teal primary/selected accents, quiet neutral borders, rounded corners, and Vazirmatn-style Persian typography where the site has that font available. Do not rely on Figma demo service names or patient data as production content.
- Make the layout responsive. Match the 640px desktop and 390px mobile examples structurally: compact clinic header and six-step progress remain legible on mobile; content uses available width; actions and footer notes reflow without horizontal page overflow; long translated labels may wrap safely.
- Determine text direction and locale-specific calendar behavior from the shortcode's fixed locale. Persian uses RTL, Jalali dates, Saturday-first calendar ordering, and Persian digit display as currently required. Arabic uses RTL and Gregorian dates with Monday-first calendar ordering. English uses LTR and Gregorian dates with Monday-first ordering. Keep all displayed times 24-hour and site-timezone based.
- Keep semantic headings, form labels, field-level errors, an accessible error summary, keyboard-operable choices, visible focus, disabled controls, and status/live-region announcements. A selected service/doctor/date/time must be programmatically conveyed, not conveyed by color alone.
- Keep the form usable at narrow widths, browser zoom, and translated text lengths. Respect reduced motion if transitions or loading animation are introduced.

## 4. Extractable implementation tasks

### REDESIGN-01 — Make shortcode locale authoritative

**Change**

- Remove the visitor-facing language label/select from the form header. Do not provide a post-mount locale change control.
- Use the already supported shortcode `locale` attribute as the language selector for the rendered form. Preserve validation and fallback behavior: supported explicit attribute → WordPress site locale when supported → Persian.
- Pass the resolved locale from the shortcode to React and use it consistently for copy, `lang`/`dir`, translated service/doctor names, terms, CAPTCHA, calendar conventions, and number formatting from initial render through completion.
- Ensure switching locale is done by changing the shortcode attribute in the embedding page, rather than by a visitor changing language mid-flow. Document the shortcode syntax and supported values in the plugin's user-facing shortcode documentation if one exists; otherwise add that documentation as part of this task.

**Acceptance criteria**

- `[mahan_clinic_booking locale="en"]` initially and throughout the flow renders English/LTR; `fa` renders Persian/RTL; `ar` renders Arabic/RTL.
- Missing or unsupported locale continues to use the established WordPress-locale/Persian fallback.
- There is no language selector or locale-switch interaction in any public booking state, including error/outcome views.
- Terms and CAPTCHA are generated in the same fixed locale as the rest of the flow.

### REDESIGN-02 — Implement the shared form shell and progress navigation

**Change**

- Replace the current text-only header with the Figma shell: clinic mark/identity and online-booking status in the header; a six-step progress indicator for Service, Doctor, Time, Patient, Verification, and Summary; a scrollable content area; and a distinct action footer.
- Keep progress labels localized and arrange their direction/order appropriately for RTL and LTR. Current and completed steps must have distinct visual and accessible states.
- Use the footer for the primary/back actions appropriate to the current step. Show the privacy note where the design includes it and keep it from competing with primary actions on mobile.
- For states without a normal step (loading, unavailable, booked, needs-review, slot-lost, retry), retain the shell only when it supports the message and recovery action clearly; do not show misleading step progress.

**Acceptance criteria**

- Every regular form state exposes the same recognizable clinic identity and progress/navigation frame.
- Progress state tracks the existing UI state model and provides a useful accessible label/current-step indication.
- Main panel and footer fit the viewport at desktop and mobile widths without clipping content or hiding actions.

### REDESIGN-03 — Restyle service and doctor selection

**Change**

- Present services and doctors as full-width selectable option cards with a radio-style selected indicator, a circular thumbnail (`44×44px` desktop, `40×40px` mobile; gray circle placeholder when no image is configured or fails to load) immediately before the title, title, and secondary metadata, following the Figma examples.
- Service metadata comes from the selected locale's service record and includes applicable gender and age eligibility in concise localized text. Do not invent eligibility when a rule is unrestricted or missing.
- Doctor cards use the selected locale's doctor name and any existing role/specialty field available in the API. If there is no role/specialty data, show only the doctor name.
- Keep choice lists dynamic, ordered as returned by the API, and preserve loading, empty-list, busy, and error states.

**Acceptance criteria**

- Selecting a service still loads only doctors assigned to that service; choosing another service clears downstream selections according to the existing state model.
- Cards work with pointer, keyboard, and assistive technology; selected, unselected, disabled, and focus states are discernible.
- Empty/loading/error conditions have localized messaging and do not leave a dead-end UI.

### REDESIGN-04 — Rework date and time selection to the Figma calendar layout

**Change**

- Replace the current generic calendar/table treatment with a calendar-and-available-times composition matching the desktop Figma screen. On mobile, stack or otherwise responsively reflow calendar and time choices while keeping the selected date and available times clear.
- Show the currently selected doctor's name in the availability heading, month navigation, localized weekday labels, selected date, and available time choices. Show the configured slot grid across today and the next 29 clinic-local dates, not a calendar limited to the visual sample month.
- Preserve the distinct available, selected, and disabled/unavailable states and any concise legend. The UI must not expose why a disabled slot is unavailable or imply that a CRM was queried.
- Keep the site-timezone note, 24-hour times, Jalali/Saturday-first Persian calendar, and Gregorian/Monday-first Arabic and English calendars. The Figma file includes Persian RTL, English LTR, and Arabic RTL date/time examples; adapt the same interaction and hierarchy to all three.

**Acceptance criteria**

- Only a server-confirmed available slot is selectable; selecting it creates the existing ten-minute server-side hold immediately.
- The visible date/time is consistent across the calendar selection, available-time list, hold banner, and summary.
- Calendar navigation cannot offer dates outside the server-provided 30-day horizon.
- No-open-times, loading, slot-lost, and hold-expired states have clear localized recovery paths.

### REDESIGN-05 — Restyle patient information and hold countdown

**Change**

- Present patient fields in a clear, compact form layout matching the Figma patient-information state: first name, last name, age, mobile, gender, and configured optional text fields, with localized labels and examples where useful.
- Preserve current validation rules, normalization, service eligibility checks, and server validation. Keep configured extra fields label-only and never expose internal field keys.
- Show the active hold countdown and expiry consequence prominently while the visitor enters details, completes verification, and reviews the summary. Keep explicit cancel/change actions available as allowed by current flow behavior.

**Acceptance criteria**

- Required/optional fields and errors are clear and tied to their inputs; validation failures focus or announce the error summary as currently required.
- Hold duration is based on server `expiresAt`; refresh restoration and expiry/reselection behavior remain unchanged.
- Sensitive data handling and existing persistence rules are unchanged; no customer details are added to browser hold storage.

### REDESIGN-06 — Restyle terms and CAPTCHA verification

**Change**

- Present localized booking terms in a readable bounded panel, followed by an explicit acceptance checkbox and an accessible arithmetic CAPTCHA prompt/answer field, following the Figma verification step.
- Preserve the existing single-use challenge, locale, answer-validation, and terms-acceptance behavior. A locale is fixed for this flow as defined in REDESIGN-01.
- Keep any refresh/retry action necessary to recover a failed or expired CAPTCHA understandable and keyboard accessible.

**Acceptance criteria**

- Terms and CAPTCHA are both required before summary; neither is sent to Didar.
- Incorrect/missing input returns a localized error and preserves safe user-entered values where current behavior permits.
- CAPTCHA is generated and submitted in the shortcode-selected locale.

### REDESIGN-07 — Restyle summary, confirmation, and non-success outcomes

**Change**

- Present the summary as distinct review rows/cards for service, doctor, date/time, and patient information, with per-section edit actions that return to the relevant step and preserve valid selections where safe.
- Keep the active hold countdown visible on summary and make the final submit action explicit.
- Design the confirmed booking, needs-review (confirmed to visitor), slot-lost, handled submission failure/retry, and booking-unavailable states using the Figma result/error visual language. Include a recovery action appropriate to each outcome.
- Avoid inventing a public booking reference or SMS confirmation unless the actual response/data contract provides it. Figma sample tracking codes and sample patient data are placeholders, not requirements.

**Acceptance criteria**

- The review reflects the exact active service, doctor, held clinic-local date/time, and entered patient details.
- Only a confirmed booking outcome says that the appointment is booked. An ambiguous/failed outcome never claims success.
- Slot loss and retry return the visitor to current availability without replaying a CRM submission automatically.
- Needs-review outcome follows the existing booking workflow contract and does not expose internal recovery details.

### REDESIGN-08 — Apply responsive and accessible visual states

**Change**

- Define shared visual tokens/component styles for cards, inputs, buttons, panels, progress states, errors, informational notes, loading placeholders, and outcomes in the public stylesheet; scope them to the shortcode root so theme CSS does not unexpectedly restyle the form.
- Add responsive rules for the 390px mobile reference and intermediate widths, including action placement, field grouping, calendar sizing, long names, and Arabic/Persian text wrapping.
- Implement clear interaction states for hover, focus-visible, selected, disabled, busy, validation error, loading, and success. Do not make essential information hover-only.
- Use provided Figma assets only where corresponding assets are made part of the project; the temporary Figma MCP asset URLs are not runtime URLs.

**Acceptance criteria**

- All controls remain reachable and understandable at mobile size and with keyboard navigation.
- RTL and LTR layouts correctly mirror directional affordances while preserving logical reading and tab order.
- Theme styles outside the booking root are not globally modified, and public form styles do not leak to unrelated page content.

## 5. Initial data and state mapping for implementation

The design's visible names, values, and appointment examples are illustrative. Populate the redesigned view from existing runtime data:

| Design area | Existing source | Rendered data |
| --- | --- | --- |
| Service options | Initial `GET /services` response | Localized service name, gender rule, minimum/maximum age |
| Doctor options | `GET /services/{serviceId}/doctors` | Localized doctor name and role/specialty only if supplied |
| Calendar/time choices | `GET /doctors/{doctorId}/slots?serviceId=...` | Site-local horizon dates, grid slots, availability, timezone |
| Hold banner | Hold response plus local countdown | Server expiry, selected date/time and doctor/service context |
| Patient form | Existing public form configuration and validation | Required patient fields and configured optional text labels |
| Terms | Localized terms in initial services response | Exact shortcode locale's plain-text terms |
| Verification | `POST /captcha` in fixed locale | Challenge and localized prompt |
| Summary/outcome | Current client state and booking response | Selected service/doctor/slot and safe outcome copy |

Map existing states onto visual variants rather than dropping them: `loading`, `unavailable`, service/doctor/slot selection, `details`, `terms_captcha`, `summary`, `submitting`, `booked`, `booked_needs_review`, `slot_lost`, and `retry`. Existing endpoint contracts and state transitions remain the source of truth.

## 6. Out of scope and invariants

- No changes to Didar integration, booking rules, REST payloads/contracts, database schema, hold or commit lease behavior, security/privacy controls, service/doctor administration, or plugin setup are part of this frontend redesign.
- Do not add a new public customer field, OTP flow, login requirement, public booking-reference generator, or CRM-derived availability.
- Preserve the approved requirements in `functional-requirements.md`, `booking-ui-state-model.md`, `appointment-workflows.md`, and `acceptance-criteria.md`; update those baseline specs only if implementation discovers a genuine requirement conflict, not merely to match visual sample text.
