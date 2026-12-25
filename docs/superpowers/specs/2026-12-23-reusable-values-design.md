# Reusable Values: design

**Status:** implemented 2026-12-24 via `2026-12-24-reusable-values-plugin.md`

Written 2026-12-23. This is the design of the general plugin. Anything specific to one site belongs
in that site's own small plugin (see **Site plugins**).

## Summary

Websites repeat the same facts: a delivery time, a contact address, a returns paragraph.
When a fact changes, someone has to find every copy. They miss one, and the site contradicts
itself. Rules kept in code, such as an order limit, have a second problem: only a
programmer can change them.

This WordPress plugin gives those facts one home, an admin page called **Reusable Values**. Users
type a value once and place it on any page with a shortcode. Changing it there changes it
everywhere. Each value has a type, so words can't be saved where a number belongs. Every change is
kept permanently: who made it, when, and the old and new values. An earlier value can be restored.

On a WooCommerce site, the page also shows product prices and coupon discounts. These stay in
WooCommerce and are read-only here, but their changes appear in the same history.

The complete history is part of the plugin. It needs no add-on, subscription or outside service.

## Key terms

| Term | Meaning here |
|---|---|
| Value | One reusable fact, with a name, a type, a label and a description. |
| Name | The short identifier used in the shortcode, such as `processing-days`. It never changes. |
| Type | What a value may hold, such as a whole number. It never changes. |
| Limits | A value's own bounds, such as a minimum and maximum, or a maximum length. |
| Shortcode | A tag in square brackets that WordPress replaces with content when it shows a page. |
| Required value | A value that another plugin's code depends on. Users can edit it but not delete it. |
| History | The permanent list of changes. |
| Source | Where a value lives: this plugin, or WooCommerce. |
| Catch-up check | The comparison that runs when the page is opened, to record WooCommerce changes that weren't seen as they happened. |
| Outside change | A change to this plugin's own values made directly in the database, not through the plugin. |
| Site plugin | A small plugin for one site that registers required values and reads them. |

## Goals

1. Users can add, edit and delete values without code.
2. Input that doesn't fit a value's type and limits can't be saved, by any route.
3. Every change to a value is recorded permanently, with user, time, old value and new value.
4. WooCommerce price and coupon changes appear in the same history.
5. Values can be backed up to a file and restored from one.
6. Other plugins can read values safely, and keep working if a value is missing or damaged.
7. A non-programmer can use the page with only the help on it.

Non-goals: editing WooCommerce prices or coupons from this page, template parameters, conditional
content, running PHP or JavaScript from a value, values that differ by language, multisite-wide
values, connections to other shortcode or audit-log plugins, and scheduled jobs.

## Approaches considered

1. **A dedicated plugin with its own tables (chosen).** Typed values, permanent history and safe
   reads from code all need rules that the options below don't offer together.
2. **An existing shortcode plugin.** Four were looked at on 2026-12-23, through their listings and
   parts of their source. Only one advertised a history with user names. It appeared to be a paid
   feature, kept 20 versions, and was deleted along with the shortcode. None advertised strict
   types.
3. **An existing plugin plus a general audit log.** The log that was examined records only
   WordPress's own settings by default, and its free version keeps 30 days. A complete history would
   depend on a second product's terms.
4. **WordPress posts and their revisions.** Revisions can be limited or purged by any plugin or by
   site settings, so they can't promise a permanent history.

## Values

### Types

| Type | Accepts | Limits |
|---|---|---|
| Whole number | An optional minus sign and digits. No decimals, separators or words. | Minimum, maximum |
| Number range | Two whole numbers, the first no higher than the second. Shown as `3–5`, or as `5` when both are the same. | Minimum, maximum |
| Short text | One line of plain text. | Maximum length (default 200) |
| Formatted text | Paragraphs, line breaks, bold, italic, links, lists, and other reusable values. | Maximum length (default 10,000) |
| Email | One valid email address. | None |
| Web link | One full `https://` or `http://` address; the scheme may be in any letter case, and the stored text is never changed. | None |

- A blank value is refused for every type.
- Name and type are fixed once the value is created. To change either, create a new value.
- Limits can be edited, but not to bounds the current value breaks. A limits change is recorded in
  the history like any other. A required value's limits, label and description are set by its code
  and can't be edited on the page.
- Names use lowercase letters, digits and hyphens, start with a letter, and are at most 64
  characters. A deleted value's name can be used again only for the same type, so its history keeps
  one meaning.

### Validation

The same rules run twice:

- **In the browser,** as the person types. The message sits beside the field and says what is
  accepted ("Enter a whole number from 0 to 100"). Required fields have a red asterisk. Save stays
  disabled until every field is valid. Beside Save, the page names the fields that are still empty and
  the ones to correct.
- **On the server,** on every write: the form, restoring an earlier value, restoring a backup file,
  and the default a plugin registers. This is the check that counts, because the browser's can be
  bypassed.

Input is refused, never silently corrected, with two exceptions: spaces around a value are trimmed,
and formatted text has disallowed HTML removed. Every field of the form is trimmed by the same rule,
in the browser and on the server: space, tab, carriage return, line feed and the no-break space. The
label and the description are held to 200 and 1,000 characters, counted as Unicode code points. If anything was removed, the person sees the result
and saves again to accept it.

Files of example inputs, each marked valid or invalid, drive both the browser and server tests, so
the two sets of rules can't drift apart unnoticed: one for values, one for names, one for the limits
inputs and one for labels and descriptions.

### Editing at the same time

Each value carries a version number: the ID of its latest history entry. It is therefore never used
twice, even after the value is deleted and brought back. If someone else saved a value after the form
was opened, the save is refused and the form shows the newer value.

## Using a value

`[reusable_value name="processing-days"]` shows a value.

- Output is escaped for its type. Email and web link show as plain text, or as a link with
  `link="yes"` and optional `text="..."`.
- A whole number can be shown as a range that ends at it. With `processing-days` at 5,
  `[reusable_value name="processing-days" range_below="2"]` shows `3–5`. When the value changes, the
  range moves with it. `range_below` takes a whole number of 1 or more. If it isn't one, if the value
  isn't a whole number, or if the lower end would be below 1 or below the value's minimum, the plain
  value is shown, and people who can manage values see a short warning. This is the only arithmetic
  the shortcode does.
- An unknown name shows nothing to visitors. People who can manage values see a short warning in
  its place.
- Formatted text may contain other `[reusable_value]` shortcodes. No other shortcode in it runs. A
  save that would make a value contain itself, directly or through others, is refused. Rendering
  also stops at a repeated name, in case the stored data is damaged.

### Where a value is used

The edit screen lists the published, draft, private and scheduled content, and the widgets, that
contain the value's shortcode, and the values that include it. It reads the name inside each
shortcode it finds, so `processing-days` doesn't match `processing-days-online`. The search starts when the
screen is opened and fills in when it finishes, so a large site doesn't delay editing. Delete stays
disabled until then. A value found in use can't be deleted.

### Deleting a value

Delete always opens a confirmation popup. It shows the value's label, name and current value, says
that its history is kept and that it can be brought back from there, and repeats the limits of the
usage search below. The buttons are **Delete value** and **Cancel**; Cancel has the focus, and
Escape cancels. The server repeats the in-use and required-value checks when the deletion arrives.

For a value that is in use or required, Delete is disabled and the reason is shown beside it.

### Limits of the usage search

The search covers post content and excerpts of every public content type, synced patterns, block
theme templates and template parts, and text and block widgets. Patterns and templates are named
here because WordPress doesn't count them as public, though shortcodes in them work. It can't see
shortcodes stored elsewhere, such as theme settings or encoded page-builder fields. The edit screen
says so, and so does the delete popup.

### Where the shortcode works

It works in classic and block-editor text, headings, lists, tables and links, WPBakery text blocks
and raw HTML, product descriptions and short descriptions, and text and block widgets.

It doesn't work in WPBakery heading and button fields, page titles, menu labels or written excerpts.
In a WPBakery heading field the square brackets also damage the heading.
The help says to put the text in a text block instead. The plugin doesn't switch shortcodes on in
these places, because that would run every plugin's shortcodes there.

### Reading from code

```php
reusable_values_register( 'order-limit', array(
	'type'        => 'whole-number',
	'default'     => 10,
	'min'         => 1,
	'max'         => 100,
	'label'       => 'Order limit',
	'description' => 'The most of one item that an order may have.',
) );

$limit = reusable_values_get( 'order-limit' );
```

- Plugins register on the action `reusable_values_init`, which runs on every request during
  WordPress's `init`. Registering at any other time fails with a developer warning.
- If the value doesn't exist, the next admin request creates it with its default and records that.
  Until then, reads return the default.
- **An admin request** is an admin page opened by a logged-in person who can manage values, or a
  command-line request. A visitor's request never writes. WordPress also marks some background
  requests that anyone can start as admin (`admin-ajax.php`), so its own `is_admin()` check isn't
  enough.
- Registering a name twice in one request with different settings fails with a developer warning, and
  the first registration is used. Labels and descriptions are compared in the site's language, not
  the person's, so two people with different languages don't cause an update each.
- Registering never overwrites a stored value, even if the code's default changes. The value is a
  required value while the registering plugin is active.
- **If the code's limits, label or description change,** the code wins. Reads and saves use the new
  limits at once. The next admin request updates the stored copy and records each change as
  `RegistrationUpdate`. If the new limits rule out the stored value, reads return the
  default, as described below.
- If a value with that name exists with another type, or was deleted with another type, registration
  fails with an admin notice, and reads return the default.
- `reusable_values_get()` returns the right PHP type: an integer for a whole number, a two-item
  array for a range, and a string for the rest. It works on or after `init` at priority 5, when the
  registry opens; a call before then still answers, but fails with a developer warning, because the
  registrations are not known yet.
- If the stored value is missing or breaks its type or limits, the read returns the registered
  default and logs an error. Administrators also see a notice naming the value, because the site is
  then using a different number from the one on the page. A name that isn't registered or stored
  returns null.
- A site plugin must also work when this plugin is switched off, by checking that the functions
  exist and using its own default.
- The action `reusable_values_changed` runs once at the end of any request that recorded changes
  from either source, after they are saved, with the list of changes. A site plugin can use it to
  clear a page cache.

## History

Each entry records:

| Field | Holds |
|---|---|
| Source and item | Reusable Values, product, variation or coupon, and which one |
| Field changed | For a value: type, value, limits, label or description. For WooCommerce: a field listed under **What it shows** |
| Old and new value | The full text of both, exactly as stored. Either can be marked "none", which isn't the same as blank |
| Change type | One of the fixed types below |
| User | The user's ID, and their display name as text so it survives account deletion |
| Time | UTC, shown in the site's time zone |
| Reason | Optional, typed by the person saving |
| Restore number and file name | Only for `RestoreBackup`: shared by every entry from the same restore. The number is the ID of that restore's first entry |
| Route | How the request arrived: admin page, REST API, command line, scheduled task or code. WooCommerce's background queue counts as a scheduled task, however it was started |

Change types are stored as fixed codes and shown as plain labels:

| Code | Recorded when |
|---|---|
| `Create` | Someone adds a value |
| `Edit` | Someone changes a value, its label, description or limits |
| `Delete` | Someone deletes a value |
| `RestoreVersion` | An earlier value is restored from the history, including after a deletion |
| `RestoreBackup` | A value is added or changed by restoring a backup file |
| `Register` | A plugin's code creates a required value with its default |
| `RegistrationUpdate` | A plugin's code changes a required value's limits, label or description |
| `OutsideChange` | A value no longer matches its last history entry, so something changed it directly in the database |
| `Upgrade` | A new version of this plugin changes how a value is stored |
| `WooCommerce` | A product or coupon change is seen as it is saved |
| `WooCommerceCatchUp` | A product or coupon change is found by the catch-up check |
| `WooCommerceBaseline` | A product's or coupon's starting values are recorded for the first time |

A row whose stored change type or route this version does not know, for example after the plugin was
downgraded, is shown with the label "Unknown" in the History tab, the CSV file and the personal data
export, and is never hidden. The backup file keeps the code as it was stored, so nothing is lost.
Unknown is for display only: it is not a filter choice, and the plugin never writes it.

Each entry covers one field, so the history alone can say what every value should be:

- Adding a value by any route (`Create`, `Register`, `RestoreBackup`, or bringing back a deleted one)
  records all five fields, with "none" as the old value.
- `Delete` records all five, with "none" as the new value.
- Every other change records only the fields that changed.

The entries made by restoring a backup file share its restore number and name the file, so one
restore can be viewed as a group.

Each value also stores its own created time, created-by user, modified time and modified-by user.

- **A change and its history entry are saved together** in one database transaction. If the entry
  can't be written, the change isn't made. Writing an entry outside such a transaction is refused as a
  programming error.
- **One request at a time writes to an item.** Every check, write and recording first locks the item,
  then reads its latest entry, and holds the lock until its own entries are saved. Several items are
  locked in a fixed order, so two requests can't block each other for good. The database frees the
  lock if a request dies. If the item's row can't be created or locked, nothing is written: locking a
  row that doesn't exist protects nothing.
- **Outside changes are found and recorded,** as described below.
- **Nothing is ever pruned.** There is no button, setting or function to edit or remove entries.
  Someone with direct database access still could, and the help says so.
- **Deleting a value keeps its history,** and the value can be brought back from it.
- **Restoring** writes the old value as a new change, checked against the current type and limits.
  It never removes later entries.
- A save that changes nothing records nothing.
- Other plugins can register and read values but can't change them. Version 1 has no function for it.
- `Register` and `RegistrationUpdate` entries show "System" as the user, not the person whose page
  load happened to trigger them. So does any other entry with no logged-in user. The route is shown
  too.
- The history can be filtered by item, source, change type, user and date, and downloaded as CSV. Cells that a
  spreadsheet could run as a formula are neutralized. The file is built whole before its headers are sent,
  so a read that fails gives an error message and no file, never a cut file that looks complete. The page
  says that the file contains the names of users and should be stored privately.

### Outside changes

Another plugin's code, or anyone with database access, can change this plugin's table directly. That
can't be prevented, so it is detected. Each value, with its type, limits, label and description, is
compared with what the history says it should be:

- when the Reusable Values page is opened, for every value, before the page shows them
- before any save, deletion, restore or registration update, for the values it touches

A difference is recorded as `OutsideChange`, with the old and new values, the user unknown and the
time it was found. A value that was added or removed directly is recorded the same way. It is saved
before the write that found it goes ahead, so it stays even if that write is then refused. It gives
the value a new version number, so a form opened earlier can't overwrite it unseen.

Limits are stored in one fixed format, and are compared by meaning, so `0` and `"0"` are the same
limit. If a new version of this plugin changes how values are stored, it records an `Upgrade` entry
with each one, in the same transaction. Upgrades run before any check or write. So the plugin's own
work is never reported as an outside change.

The change isn't undone, because it may have been deliberate. Administrators see a notice naming the
value until one of them dismisses it, and the earlier value can be restored from the history. If the
type was changed directly, that restore puts the type back too. The confirmation page lists every field the restore would change,
with the text now and after. A value that breaks its type or limits isn't used in the meantime (see **Reading from code**).

This finds accidents and careless code. It doesn't stop someone who edits the history table to match,
and a change is only noticed at one of the moments above. The help says so.

## WooCommerce

This section appears only when WooCommerce is active.

### What it shows

- **Products and variations:** current price, regular price, sale price, sale start and end dates,
  and status.
- **Coupons:** discount type, amount, expiration date and status.

The current price is recorded separately because a scheduled sale changes only that: when the sale
starts or ends, the regular price, sale price and dates all stay the same. A variable or grouped
product has no price of its own, so its variations or children are recorded instead. Only the status
of the variable or grouped product itself is recorded, because WooCommerce saves it again after each
change to a variation or child. Status shows when an item is published, unpublished, trashed,
restored or deleted.
Values are read live from WooCommerce, never from a copy. Each row links to WooCommerce's edit
screen. Coupon rows are labeled with the coupon's code, which only people who can manage WooCommerce
can see here. There is no edit or restore here: the history shows the old value, and users change it
in WooCommerce, which keeps one place in charge of what customers pay.

### Shortcodes

- `[reusable_product_price id="123"]` shows the current price. `show="regular"` and `show="sale"`
  show those prices. Prices follow the store's currency and tax display settings, with zero cents
  left out: `$995`, not `$995.00`. A variable product shows its lowest and highest prices.
  `show="sale"` shows nothing for a product with no sale price, or whose sale isn't on, because
  customers don't pay that price.
- `[reusable_coupon_discount id="456"]` shows the discount, such as `20%` or `$20`. It takes the
  coupon's ID and never outputs its code.

Only published products and coupons are shown. Anything else follows the unknown-name rule above.

### Recording changes

1. WooCommerce announces each product or coupon save. WordPress announces trashing, restoring,
   deleting and every other change of status, including a scheduled publication. The plugin notes the
   item, the user and the route. For a deletion it notes the last values first, because they are gone
   by the end of the request.
2. At the end of the request it reads the item's stored values and compares them with the last ones
   in the history.
3. It records one entry for each field that differs.

**An item with no history yet** has its stored values recorded as `WooCommerceBaseline` before the
save is written, so its first change keeps the old price. The edit screen saves an item's status
through WordPress before WooCommerce saves the rest, so this happens ahead of whichever comes first.
For a scheduled publication, WordPress supplies the old status with its announcement. A newly created
item has no old values: its first saved values are its baseline. The blank placeholder WordPress
makes when someone opens the Add New screen (`auto-draft`) isn't recorded. An item that was a
placeholder when the request began counts as new until the request ends, because WordPress publishes
it before WooCommerce saves its price.

**Two people saving the same item at the same moment** can still be recorded as one change, under
either name, because each request looks only when it ends. The last price is always right. This is
accepted, because it is rare and preventing it would mean holding up WooCommerce's own saves.

Waiting until the end matters. At least one bulk-edit plugin saves a placeholder price of
999,999,999,999,999 and then saves the real price in the same request. Recording each save would
fill the history with prices that were never real.

Unlike the plugin's own values, a failure here must never block a WooCommerce save. It is logged,
and the catch-up check records the change later. That includes waiting for a lock:

- Before the save, the plugin tries once for each item and waits at most one second. If it can't get
  the lock, it keeps the old values in memory and records them at the end of the request.
- At the end of the request it waits about three seconds in all, and less than four. InnoDB waits in
  whole seconds, so a wait that starts with a part of a second of the budget left is rounded up.
- It then puts back the database connection's own waiting time, because WooCommerce uses the same
  connection.

If another request held the lock all that time, an item with no history would lose its old values, and
any item would lose the person's name. Locks are held only while entries are written, so this is
accepted.

### Catch-up check

Changes made without WooCommerce's normal save, such as a direct database edit, aren't announced.
Opening the Reusable Values page therefore compares current values with the last recorded ones, in
batches of 200 so that a large shop doesn't slow the page.

An entry found this way has the change type `WooCommerceCatchUp`, with the user unknown and the time
it was found. It also shows when the previous check finished. It never guesses who made the change.

- Each item is locked while it is compared, so two people opening the page together can't record the
  same change twice. No lock covers the whole check, so one that stops halfway doesn't block the
  next, which starts again from the beginning.
- The plugin notes the time when a save of an item begins. The check leaves an item alone for five
  minutes after that, so it can't record someone's save as "unknown" before their own request does.
  WooCommerce's own modified time isn't used, because a change to only a coupon's amount doesn't
  always update it.
- An item in the history that no longer exists in WooCommerce is recorded as deleted.

A daily scheduled check was considered and left out. Such changes are rare, and a scheduled job
would need its own monitoring. The cost is that a missed change is noticed only when someone opens
the page, and several missed changes appear as one.

The first check records starting values for every item not yet in the history. Until it finishes, a
change made without WooCommerce's normal save can't be noticed, so a notice shown after activation
asks for the page to be opened straight away.

## Backup and restore

- **Database backups** include everything, because values and history are ordinary database tables.
  This is the only way to restore the history itself.
- **Download backup** builds the file whole first (in a temporary stream, with the time limit lifted),
  and only when it is complete sends its headers and length (left out when PHP compresses the response). If any read fails, or the server has no room for the temporary file, no file is sent and the
  page says so. It saves one JSON file with every value (its name, type, value, limits, label and
  description), the full history, and the current WooCommerce values. The file states its format
  version and creation time.
- **Restore from backup** reads only the `values` part of the file, which the plugin writes first. The
  rest is for people. A file with the plugin's own marker between the values and the rest is decoded up
  to that marker, after a check that the whole file ends the way the plugin ends it, and a file that does
  not is refused as cut short. A file without the marker (edited or reformatted by hand) is decoded whole
  if enough memory is left, and refused with a message if not. It first shows a preview of what would be added or changed, and what
  can't be, with reasons. Nothing changes until the person confirms. All chosen changes succeed
  together or none do.
  - A value that would be added shows its type and limits as well as its other fields. A long text shows
    a window around the first difference, and the whole old and new text under a details element.
  - Each change has a checkbox. Changes to required values start unchecked, because code depends on
    them. The rest start checked. An unchecked value is left alone.
  - For a required value, only the value is restored, never its limits, label or description. It must
    fit the limits set by the code.
  - A value can't be restored if its type differs from the one on the site or in the history of a
    deleted value with that name, if it breaks its type or limits, or if it would end up containing
    itself. That last check looks at all the chosen changes together, as they would be afterwards.
  - If a value was added, changed or deleted after the preview was made, the restore is refused and a
    new preview is shown. This uses the version number described under **Editing at the same time**.
  - Values that aren't in the file are left alone.
  - Each restored value is recorded with the change type `RestoreBackup` and the file's name.
  - The history and WooCommerce values in the file are for reference. They are never imported.

The file contains the names of users and coupon details, so the page says to store it privately. It
identifies coupons by ID and leaves out their codes, in the history as well as the current values.

## The admin page

**Reusable Values** is a top-level menu item with the line "Text and numbers used in more than one
place. Change them here and they change everywhere."

1. **Values:** label, current value, type, last changed (when and by whom), and a button that copies
   the shortcode. Search, and Add value.
2. **WooCommerce:** the read-only rows.
3. **History:** all sources in one table.
4. **Backup:** download and restore.

The form and tables work by keyboard and screen reader. Errors are tied to their fields. A message
beside a field is announced once, when it appears or changes for the field being edited, and not on
every key press. After a refused save the error summary announces itself.

### Help

- A **Help** tab at the top right covers what the page does, adding a value, placing it on a page,
  restoring an earlier value, and backups.
- A **How reusable values work** link beside the heading opens that tab.
- Every value has a description, shown under its field.
- `docs/user-guide.md` is the longer version. The two are kept in step.

### Access

- The plugin adds one permission, `manage_reusable_values`, given to administrators when it is
  activated. A site plugin can give it to other roles.
- WooCommerce rows, and their history and backup data, also need WooCommerce's own
  `manage_woocommerce` permission.
- Every write checks the permission and a one-time form token.

## Architecture

| Part | Job | Depends on |
|---|---|---|
| Core | Types, limits, validation, detecting self-inclusion, comparing old and new values. No WordPress calls. | Nothing |
| Value store | Reads and writes values together with their history entries | Core, database |
| History | Appends and queries entries, for any source | Core, database |
| Sources | A small interface: list items, read current values, link to the edit screen | Core |
| WooCommerce source | Implements that interface and listens for saves | History, WooCommerce |
| Shortcodes | Turn stored values into safe output | Value store, sources |
| Admin | Pages, help, backup | All of the above |
| Public functions | `reusable_values_register()` and `reusable_values_get()` | Value store |

The source interface is what lets another plugin be added to the history later. Version 1 ships
only the two sources described here.

A test fails if the core calls WordPress, or if anything outside the WooCommerce source uses
WooCommerce.

### Storage

Three tables, with the site's table prefix. They are created as InnoDB explicitly, because
transactions and locks need it:

- `reusable_values`: name (unique), type, value, limits, label, description, version, created time,
  created by, modified time, modified by.
- `reusable_values_history`: the fields listed under **History**, indexed by item and by time.
- `reusable_values_items`: one row for each item in the history. It is the row that gets locked, and
  it holds the time a WooCommerce save of that item last began. It is kept when the item is deleted.

A version number in the site's options drives table upgrades. If the tables are missing or can't be
created, the page shows an error, and reads return registered defaults. A request tries to create them
once, and a failed read of the values is remembered for the rest of the request, so that a broken
database costs one failing query and one log line, not one for each shortcode. Each failed attempt to write is logged
as one line: the tag `reusable_values` and a JSON object with an `event` and its details. The events are
listed in the plugin's `Log::EVENTS` constant. A save that stops because another plugin has a
transaction open is logged as `lock_failed` with the reason `transaction_open`.

Deactivating or deleting the plugin keeps all three tables, so the history can't be lost by accident. The
user guide says how to remove them on purpose.

### Privacy

The history stores user display names. It is included in WordPress's personal data export. An
erasure request reports that the entries are kept as an audit record.

## Site plugins

A site copies a tagged release of this plugin unchanged. Changes are made here and released, never
in the copy. The site's own needs go in a separate small plugin, which can:

- register required values and read them in place of constants in code
- give the permission to more roles
- clear the site's page cache when `reusable_values_changed` runs

This plugin contains no site's name, values or rules.

## Testing

- **Unit tests** for the core, including property tests: any accepted input reads back as the same
  value, any chain of included values ends, and `range_below` never shows a range that is backward
  or starts below 1.
- **Shared validation examples** (values, names, limits, labels and descriptions) run against both the PHP and JavaScript rules.
- **Integration tests** on real WordPress, MariaDB and WooCommerce:
  - a failed history write leaves the value unchanged
  - two people saving the same value
  - a required value is created by an admin request, never by a visitor's, including a visitor's
    request to `admin-ajax.php`
  - a name registered twice with different settings keeps the first and records nothing extra
  - `reusable_values_changed` runs once per request, after the changes are saved
  - a stored value outside newly tightened limits gives the default and the notice
  - changed limits, label and description in code update the stored copy once, record it as "System",
    and leave the value alone
  - the usage search tells apart names that start the same
  - a value used only in a synced pattern, a template part or a block widget can't be deleted
  - restore, delete and bring back, after which a form opened before the deletion is still refused
  - restoring a backup file: the preview, all or nothing, and refusal when a value was added, changed
    or deleted after the preview
  - a restore leaves required values alone unless they are checked, and never changes their limits
  - a restore of two values that would contain each other is refused
  - missing tables and damaged stored values
  - a value, type, limit, label or description changed directly, even before the value's first edit,
    in the database is recorded once as `OutsideChange`, on opening the page and before a save, with
    WooCommerce on or off
  - a value added or removed directly in the database is recorded, and a removed required value is
    created again only after that
  - normal saves, restores, registration updates and table upgrades never produce an `OutsideChange`
    entry
  - two requests that find the same outside change, or the same WooCommerce change, record it once
  - the catch-up check run between someone's save and the end of their request doesn't record it
  - a placeholder price saved and replaced in one request records only the real change
  - a direct database price edit is found by the catch-up check
  - the first price or status change to an item with no history, made before the first check,
    records both the old and new values, for a product, a variation and a coupon - a scheduled
    publication is recorded, a new product has no blank first entry, and a change to a
    variation adds no price entry for its parent
  - WooCommerce saves still succeed when the history can't be written, and wait no more than about a
    second before the save when another request holds the item's lock
- **Browser tests** for blocked invalid input, the delete popup (including Cancel and Escape), the help link, and use by keyboard.
- **Security tests** for permissions, form tokens, escaping, and coupon codes never appearing in
  public output or in backups.

## Tested assumptions

Run on 2026-12-23 against a throwaway site with existing content: WordPress 7.1.2, WooCommerce 11.1,
PHP 8.4, MariaDB 10.11. Each save ran in its own process, with a recorder that worked as described
under **Recording changes**.

| Assumption | Result |
|---|---|
| Product saves are announced | Yes: the edit screen's save, quick edit, and REST single and batch updates |
| Variation saves are announced for each variation | Yes: the variations panel, bulk price change and REST |
| Coupon saves are announced | Yes: the edit screen's save and REST |
| Reading at the end of the request sees only final values | Yes: a placeholder price of 999,999,999,999,999 replaced in the same request was never seen |
| Scheduled sales are announced | Yes, but only the current price changes. The design now records it. |
| Direct database-style edits are not announced | Confirmed, so the catch-up check is needed |
| Trashing and deleting | Not announced as a WooCommerce save. The design now uses WordPress's own announcements. |
| Shortcodes work in page builders, widgets and products | Mostly: see **Where the shortcode works** |
| The usage search is fast enough | About 1 second for 5,000 posts of 20 KB, and 5 to 6 seconds for 20,000. The design now loads the list after the screen opens. |

A second run the same day used an empty site with the same versions (WordPress 7.1.2, WooCommerce
11.1.2, PHP 8.4, MariaDB 10.11) and a prototype of the recording rules. The lock and waiting rules
were also run with the rule switched off, and failed as expected.

| Assumption | Result |
|---|---|
| An item's old values can be recorded just before its first save | Yes, for products, variations and coupons: the edit screen's save, code, REST, trashing, deleting, a scheduled publication and the start of a sale |
| Which announcement comes before a save | `woocommerce_before_product_object_save` for products and variations. Coupons use `woocommerce_before_data_object_save`, which other WooCommerce data uses too, so the plugin must check that the item is a coupon. A hook named for coupons never runs, and the old amount was lost. |
| A new product has no blank first entry | Not at first: WordPress publishes the placeholder before WooCommerce saves the price. The design now treats it as new for the whole request. |
| The lock stops duplicates | Yes: 8 requests finding the same change recorded it once in each of 3 rounds, against 8 times in each round without the lock. An outside change found by 6 requests was recorded once, against 6 times. |
| Two people can't both save over the same version | Yes: of 6 saves at once, 1 was accepted and 5 refused. All 6 were accepted without the lock. |
| The lock is freed if a request is killed | Yes, at once |
| Locking several items in a fixed order avoids a deadlock | Yes. Locking them in opposite orders caused one. |
| A held lock doesn't hold up a WooCommerce save | Not at first: a save waited 7 seconds. With the limits now in the design it waited about 1 second, and the old price was still recorded. |
| The five-minute wait keeps the person's name | Yes. Without it, the catch-up check recorded the change as "unknown". A direct edit during the wait was found afterwards. |

The admin saves called WooCommerce's own save functions rather than clicking through a browser. The
browser tests cover that.

## Project

- **License:** GPL v2 or later.
- **Requirements:** PHP 8.2, WordPress 6.8. WooCommerce is optional.
- **Releases:** SemVer tags from `v0.1.0`.
- **Publishing:** the repository stays local, then private, until the owner decides to publish. A
  clean secret scan of its full history comes first.
