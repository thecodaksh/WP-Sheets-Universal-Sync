# Form Providers

A provider adapter connects one form plugin to the sync engine.
All providers extend `WPSUS_Abstract_Provider` and implement `WPSUS_Form_Provider_Interface`:

- `get_slug()` — short key used in rules and logs.
- `get_label()` — admin label.
- `is_available()` — true when the form plugin is active.
- `get_forms()` — list of `{id, title}` for the form picker.
- `register_hooks($manager)` — listen for submissions and call `$manager->handle_submission()`.
- `get_form_fields($form_id)` — list of `{key, label}` for the mapping field picker. Declared on the abstract class, not the interface, so older add-ons do not break.

Each provider builds a normalized submission with `normalize()`:

```
[
  'form_provider' => 'cf7',
  'form_id'       => '320',
  'form_title'    => 'Contact form 1',
  'submitted_at'  => '2026-12-19T09:00:00+00:00',   // UTC ISO 8601
  'page_url'      => 'https://example.test/contact-us/',
  'fields'        => [ 'your-name' => 'Jane' ],       // key => clean string
  'field_labels'  => [ 'your-name' => 'Your Name' ],  // optional key => label
  'entry_id'      => '123',                            // optional; empty when the plugin has no stored entries
]
```

`entry_id` comes from WPForms (`$entry_id`), Gravity Forms (`$entry['id']`) and Ninja Forms (submission `id` when `form_id` is present). It is empty for Contact Form 7 and Elementor Pro Forms. The engine turns it into the row key for the rule lookup column; see [03-sync-rules.md](03-sync-rules.md).

Values are cleaned with `stringify_value()`: arrays are flattened with `, `, tags are stripped, and text is trimmed. Every hook is wrapped in `try/catch (Throwable)` so a plugin error never breaks the visitor's form.

## Provider summary

| Provider | Slug | Form plugin active check | Submission hook | Form ID is | Field key is | Field label is |
| --- | --- | --- | --- | --- | --- | --- |
| Contact Form 7 | `cf7` | `WPCF7_VERSION` defined or `WPCF7_ContactForm` class | `wpcf7_mail_sent` | CF7 contact form post ID | CF7 tag name (e.g. `your-name`) | same as key (CF7 has no label field) |
| Elementor Pro Forms | `elementor` | `ELEMENTOR_PRO_VERSION` defined or `ElementorPro\Plugin` class | `elementor_pro/forms/new_record` | form custom ID (`settings.id`), else page ID, else `elementor` | field custom ID | field `field_label` (at submit: `title`) |
| WPForms | `wpforms` | `WPFORMS_VERSION` defined or `wpforms()` exists | `wpforms_process_complete` | WPForms post ID | field `name`, else `field_<id>` | form field label |
| Gravity Forms | `gravityforms` | `GFForms` or `GFFormsModel` class | `gform_after_submission` | Gravity Forms form ID | field ID as text (e.g. `1`) | field label |
| Ninja Forms | `ninjaforms` | `NF_PLUGIN_VERSION` defined or `Ninja_Forms` function/class | `ninja_forms_after_submission` | Ninja Forms form ID | field `key`, else `field_<id>` | field label |

## Contact Form 7 (`class-wpsus-provider-cf7.php`)

- **Form list:** posts of type `wpcf7_contact_form`, published, up to 200, ordered by title.
- **Submitted fields:** `WPCF7_Submission::get_posted_data()`. Internal keys starting with `_` are skipped (`_wpcf7*`). Upload arrays with `url` become the URL string.
- **Form ID and title:** `$contact_form->id()` and `$contact_form->title()`.
- **Field list:** `WPCF7_ContactForm::scan_form_tags()`. Skips tag types `submit`, `recaptcha`, `quiz`, `hidden`. Uses the tag name for both key and label.
- **Note:** Hidden and quiz fields are not offered in the dropdown. They can still be present in a submission and appear in auto-map if the form sends them.

## Elementor Pro Forms (`class-wpsus-provider-elementor.php`)

- **Form list:** scans `_elementor_data` post meta (LIKE `%widgetType%form%`, limit 300) for widgets with `widgetType = form`. JSON decode only; no PHP unserialize.
- **Form ID:** widget `settings.id` when set, else the post ID.
- **Form title:** widget `settings.form_name`, else page title, else `Elementor Form`.
- **Submitted fields:** `$record->get('fields')`. Each item is `field_id => ['title', 'value', ...]`. Array values with `url` become the URL string.
- **Labels at submit:** the item `title` is passed as `field_labels`.
- **Field list:** walks the same Elementor data, finds the widget whose effective ID matches, reads `settings.form_fields`. Skips `recaptcha`, `honeypot`, `hidden` field types. Key = `custom_id`; label = `field_label`, else `placeholder`, else key.

## WPForms (`class-wpsus-provider-wpforms.php`)

- **Form list:** posts of type `wpforms`, published, up to 200.
- **Submitted fields:** hook receives `$fields` (field entries), `$entry`, `$form_data`, `$entry_id`. Skips types `divider`, `html`, `pagebreak`, `section`, `captcha`, `entry-preview` and the `submit` field. Key = `field['name']`, else `field_<id>`.
- **Labels at submit:** `$form_data['fields'][<field_id>]['label']`.
- **Field list:** reads the form post `post_content` JSON, `fields` array. Skips the same layout/captcha types. Key = field ID, label = field `label`.

## Gravity Forms (`class-wpsus-provider-gravityforms.php`)

- **Form list:** `GFAPI::get_forms()`.
- **Submitted fields:** from `$form['fields']`. Skips types `html`, `section`, `page`, `captcha`, `spam`. Complex fields (name, address, checkboxes) are flattened: sub-input values (`field->inputs` / `rgar($entry, '1.3')`) are joined with `, ` under the main field ID.
- **Labels at submit:** `field->label`.
- **Field list:** `GFAPI::get_form($id)`, one entry per field (key = field ID, label = field label).
- **Entry ID:** `$entry['id']` is passed as `entry_id`, so the row key looks like `gravityforms-7-55`.
- **Entry edits (update row):** `gform_post_update_entry` (`$entry`, `$original_entry`) and `gform_after_update_entry` (`$form`, `$entry_id`, `$original_entry`) call `$manager->handle_update()`. Both hooks can fire for one edit; the adapter runs the update once per entry and field set in a request.
- **Entry delete (delete row):** `gform_delete_entry` (`$entry_id`) loads the entry with `GFAPI::get_entry()`, builds the submission with the entry ID, and calls `$manager->handle_delete()`.
- Update and delete hooks only touch rules with a non-empty lookup column. They never append a row on edit.

## Ninja Forms (`class-wpsus-provider-ninjaforms.php`)

- **Form list:** table `{prefix}nf3_forms`, ordered by ID, limit 200.
- **Submitted fields:** `$form_data['fields']`. Skips types `html`, `submit`, `divider`, `spacer`, `recaptcha`, `honeypot`, `note`. Key = `field['key']`, else `field_<id>`. A value array with a `value` key is unwrapped.
- **Title:** `$form_data['settings']['title']`, else post title, else `Ninja Form #<id>`.
- **Labels at submit:** `field['label']` when present.
- **Field list:** table `{prefix}nf3_fields` for the form, ordered by ID limit 300. Key = `key` column, else `field_<id>`. Label = `label`.

## Field picker AJAX merge

`wpsus_get_fields` accepts `provider` and `form_id`.

- If `form_id` is empty or `*`: collects fields of all forms of that provider (first 50 forms).
- If `form_id` has IDs `320,321`: collects fields of each listed form (first 50 IDs).
- Duplicate keys are removed; the first label wins.
- Result: `{ fields: [ { key, label }, ... ] }`.

Real check on the local site: CF7 form 320 returned 4 fields; form 321 returned 23 fields; an unknown ID returned none.
