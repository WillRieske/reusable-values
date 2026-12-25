# Reusable Values: user guide

This is the longer version of the help on the **Reusable Values** page. The two are kept in step: each
section below has the same title as a section of the page's **Help** tab.

## What this page does

Reusable Values keeps text and numbers that you use in more than one place, such as a phone number, a
delivery time or a price. You change a value here once, and every page that shows it changes too.

The page lists every value with its label, its current value, its type, when it was last changed and
by whom, and a button that copies its shortcode. You can search by label, name or value. A value tagged
**Required** is one that a plugin's code depends on. A value tagged **Problem** is not being used,
because its stored text is damaged, it is missing, or its type is not the one the code expects. The
plugin then shows the default that the code gave, if there is one.

Every change is kept in a permanent history: what changed, when, who changed it, and the reason they
gave. Nothing in the history is ever edited or deleted.

If two people open the same value and both save, the second save is refused and shows what the first
person saved. Under each field that they changed, the form shows the stored text and says: "Someone
else saved this field. Saving now replaces it."

## Adding a value

1. Choose **Add value**. The form first asks only for a name and a type. Choose a type from the list
   with the arrow keys, then choose **Show fields**. Nothing is submitted until you do.
2. The form now shows only the fields for that type: the value, any limits, a label, a description and
   an optional reason for the history. A red asterisk marks each field you must fill in. The save
   button works once they are all filled in correctly. Until then, the text beside it names the fields
   that are still needed or need correcting.
3. Choose the save button. If a field is wrong, the message sits beside it and says what is accepted,
   and an alert at the top of the form links to each problem. A screen reader announces a message
   once, when it appears or changes in the field you are typing in.

**Names** use lowercase letters, digits and hyphens, start with a letter, and have at most 64
characters. The name and the type are fixed once the value is created. To change either, add a new
value. A deleted value's name can be used again only for the same type, so its history keeps one
meaning.

**Types:**

| Type | Accepts | Limits |
|---|---|---|
| Whole number | An optional minus sign and digits. No decimals, separators or words. | Minimum, maximum |
| Number range | Two whole numbers, the first no higher than the second. Shown as `3–5`, or as `5` when both are the same. | Minimum, maximum |
| Short text | One line of plain text. | Maximum length (default 200) |
| Formatted text | Paragraphs, line breaks, bold, italic, links, lists, and other reusable values. | Maximum length (default 10,000) |
| Email | One valid email address. | None |
| Web link | One full `https://` or `http://` address. The letters of the scheme can be in any case, such as `HTTPS://`; the text is kept as typed, and a link on the page uses the scheme in lower case. | None |

The label can have up to 200 characters and the description up to 1,000, and neither can be blank. A line break counts as one character.
A blank value is refused for every type. Limits can be edited later, but not to bounds that the
current value breaks. A required value's limits, label and description are set by its code, so the
form shows them as text and explains why they cannot be edited.

Input is refused, never silently corrected, with two exceptions: spaces around a value are trimmed,
and formatted text has disallowed HTML removed. The formatted-text editor offers only bold, italic,
link, bullet list and numbered list. If anything was removed, the form shows the result, and you save
again to accept it.

## Placing a value on a page

Choose **Copy shortcode** next to the value, then paste the shortcode into the page.

- `[reusable_value name="processing-days"]` shows a value. Email and web link values show as plain text, or
  as a link with `link="yes"` and an optional `text="..."`.
- `[reusable_value name="processing-days" range_below="2"]` shows a whole number as a range that ends at it.
  With `processing-days` at 5 it shows `3–5`. When the value changes, the range moves with it.
  `range_below` takes a whole number of 1 or more. If it isn't one, if the value isn't a whole number,
  or if the lower end would be below 1 or below the value's minimum, the plain value is shown, and
  people who can manage values see a short warning.
- `[reusable_product_price id="123"]` shows a WooCommerce product's price. `show="regular"` and
  `show="sale"` show those prices.
- `[reusable_coupon_discount id="456"]` shows a coupon's discount, such as `20%` or `$20`.

An unknown name shows nothing to visitors. People who can manage values see a short warning in its
place. Formatted text may contain other `[reusable_value]` shortcodes. No other shortcode in it runs.
A save that would make a value contain itself, directly or through others, is refused, and the form
lists the values in the loop in order.

**Where it works.** It works in classic and block-editor text, headings, lists, tables and links,
WPBakery text blocks and raw HTML, product descriptions and short descriptions, and text and block
widgets.

**Where it does not work.** It doesn't work in WPBakery heading and button fields, page titles, menu
labels or written excerpts. In a WPBakery heading field the square brackets also damage the heading.
Put the text in a text block instead. The plugin doesn't switch shortcodes on in these places,
because that would run every plugin's shortcodes there.

## Restoring an earlier value

Open the **History** tab, or the history at the bottom of the value's own screen, and find the entry
that holds the value you want back. Choose **Restore this value**. A confirmation page shows the
current value and the value to restore, and asks for a reason, which is optional. If the restore
would change anything besides the value, the page lists those fields too, with the text now and the
text after the restore. Confirm, and the restore is saved as a new entry, so nothing in the history
is erased.

A value that was deleted comes back the same way. Its entries offer **Bring back** instead, and the
value returns with all its fields from that time. If someone changed the type directly in the
database, restoring puts the type back too.

Only an entry of a value's own `value` field that holds a value offers a button, and **Restore this
value** only when that value differs from the current one. The entry that records a deletion, the
entries of other fields, and product and coupon entries have no button.

A restore is refused if the value was changed after you opened the confirmation page. The page shows
the newer value. Check it, and confirm again.

### Reading and filtering the history

The **History** tab lists entries newest first, 50 at a time. Choose **Older** for the next 50. It
can be narrowed by source, item, kind of change, person and dates. The person list holds the system
and everyone with entries, also people who were deleted from the site. Dates are days in the site's
time zone. An old or new value that did not exist shows as `(none)`, and an empty text shows as
`(blank)`.

An entry whose kind of change or route this version of the plugin does not know, for example after
an older version was installed again, shows as `Unknown`. It stays in the list, in the CSV file and in
the personal data export, and it cannot be chosen as a filter. The backup file keeps the original
codes of such an entry.

The entries of one backup restore share a restore number. The link in their Change column shows only
that restore.

**Download CSV** saves every entry that matches the filters, not only the page you see. The file
starts with a byte order mark, so spreadsheets read it as UTF-8, and it has the time both in UTC and
in the site's time zone. Text that a spreadsheet could run as a formula gets an apostrophe in front.
The file contains the names of users. Store it privately.

The file is built whole before it is sent. If the history cannot be read while it is built, or the server has no room to keep the file, no file is
sent and the page says so, so you never get a CSV that stops early and looks complete. A long history
can take a while to prepare.

The tab shows only what you may see. Product and coupon entries need WooCommerce's own permission as
well, also when the address is typed by hand. A coupon is shown as `Coupon 456`, never by its code.

## Deleting a value

On the value's edit screen, **Where it is used** lists the published, draft, private and scheduled
content, and the widgets, that contain the value's shortcode, and the values that include it. The
search starts when the screen opens and fills in when it finishes, so a large site doesn't delay
editing. **Delete** stays disabled until the search is done, and stays disabled while the list is not
empty.

Delete always opens a confirmation window. It shows the label, the name and the current value, says
that the history is kept and that the value can be brought back from there, and repeats the limits of
the search below. The buttons are **Delete value** and **Cancel**. Cancel has the focus, and Escape
cancels. The server repeats the in-use and required-value checks when the deletion arrives.

For a value that plugin code depends on, Delete is disabled and the page says so.

The search covers post content and excerpts of public content types, synced patterns, block theme
templates and template parts, and text and block widgets. It cannot see shortcodes in theme settings
or encoded page-builder fields. Widgets that are not in any sidebar are listed and labeled inactive.

## WooCommerce prices and coupons

This tab appears only when WooCommerce is active, and only for people who also have WooCommerce's own
permission.

- **Products and variations:** current price, regular price, sale price, sale start and end dates,
  and status.
- **Coupons:** discount type, amount, expiration date and status.

Values are read live from WooCommerce, never from a copy. Each row links to WooCommerce's edit screen.
Coupons are labeled with their code, which only people who can manage WooCommerce can see here.
There is no editing or restoring on this tab: change prices and coupons in WooCommerce, which keeps
one place in charge of what customers pay. The History tab shows what they were.

The tab lists 100 rows at a time. Choose **Next** for the following 100, and **First page** to go
back. Search by name, or by an exact number to find one item. The characters `%` and `_` in a search
stand for themselves. The tab also says when the last check for unseen changes finished.

### The check for changes WooCommerce did not announce

A change made without WooCommerce's normal save, such as an edit directly in the database, is found
by a check that starts when you open any tab of the page. It runs in the background, 200 items at a
time, and a line at the top of the page tells you how it is going. It never tries again by itself. If
it cannot finish, the page says so, and you open the page again to retry.

If the check recorded something while you are on the History or WooCommerce tab, **Show the new
entries** reloads the page. Such an entry shows the time the previous check finished in its reason
column, because the change may have happened any time since. It never names who made the change.

Prices follow the store's currency and tax display settings, with zero cents left out: `$995`, not
`$995.00`. A variable product shows its lowest and highest prices. `show="sale"` shows nothing for a
product with no sale price, or whose sale isn't on, because customers don't pay that price. Only
published products and coupons are shown. A shortcode never shows a coupon's code. Only the
WooCommerce tab shows it, to people who can manage WooCommerce.

When WooCommerce is active, a notice on the other admin pages asks you to open the Reusable Values
page once, so that the first check of the store's prices can run. The page itself shows no such
notice, because the check is running there.

## Backups

Database backups include everything, because values and history are ordinary database tables. They
are the only way to restore the history itself. The **Backup** tab adds a file of the values that you
can download and restore from. It has two parts.

### Download a backup

Choose **Download the backup file**. The file holds every value with its type, limits, label and
description, and the whole history of values, products and coupons that you may see, and the current
WooCommerce values. It states its format version and when it was created. Coupon codes are not in it.
The file contains the names of users, so store it privately.

The file is built whole before it is sent, and a long history can take a while. If any part cannot be
read, or the server has no room to keep the file, no file is sent and the page says so, so you never keep a backup that stops half-way.

### Restore from a backup file

1. Under **Restore from a backup file**, choose a file you downloaded here, and choose **Show the
   preview**. The page says how large a file the server accepts. A file that is not a backup of this
   plugin, is damaged, is too big (32 MB is the most), or was made by a newer version of the plugin is
   refused with the reason. A file that stops before its end is refused with a message to download it
   again. A restore reads only the values, which come first in the file. A file that was edited or
   reformatted by hand has to be read whole, and is refused if the server has too little memory for it.
2. The preview lists each value in the file: **Would be added**, **Would be changed**, **The same as on
   the site**, or **Cannot be restored**, with the reason, such as a type that differs from the
   site's. A value that would be added shows its type and limits as well as its value, label and
   description. When a text is longer than the window, **Show the whole text** opens the full old and
   new text. Changes to required values start unchecked, because code depends on them, and only their
   value is restored. Values that would contain each other if all were restored start unchecked too.
   **Nothing has been changed yet.**
3. Check the values to restore, and choose **Restore the checked values**. All of them succeed
   together or none do. Choose **Cancel** to leave without changing anything. Each restored value
   shows in the History tab as a restore from a backup file, with the file's name, and the entries of
   one restore share a restore number.

Values on the site that the file lacks are left alone. The history and the WooCommerce values in the
file are for reading and are never imported.

A preview is kept for one hour and can be used once. If it has expired, choose the file and **Show the
preview** again. If any value was added, changed or deleted after the preview was made, nothing is
restored: the page shows a new preview, and you check it and restore again.

### Removing the plugin's tables on purpose

Deactivating or deleting the plugin keeps its three tables, so the history cannot be lost by accident.
To remove them on purpose, first download a backup and a database backup. This cannot be undone.

1. Deactivate and delete the plugin.
2. Drop the three tables. With WP-CLI, which adds the site's table prefix for you:

   ```bash
   wp db query "DROP TABLE IF EXISTS $(wp db prefix)reusable_values, $(wp db prefix)reusable_values_history, $(wp db prefix)reusable_values_items"
   ```

3. Delete the plugin's options, whose names start with `reusable_values_`:

   ```bash
   wp option list --search="reusable_values_*" --field=option_name | xargs -r -n1 wp option delete
   ```

4. Remove the permission the plugin gave to the administrator role. If you gave it to other roles, remove it
   from those too.

   ```bash
   wp cap remove administrator manage_reusable_values
   ```

## What the history cannot see

Another plugin's code, or anyone with database access, can change the plugin's tables directly. That
cannot be prevented, so it is detected. Each value is compared with what the history says it should be
when the Reusable Values page is opened, and before any save, deletion, restore or registration update
for the values it touches. A difference is recorded as an outside change, with the user unknown and the
time it was found. The change is not undone, because it may have been deliberate: administrators see a
notice naming the value until one of them dismisses it, and the earlier value can be restored from the
history. A value that breaks its type or limits is not used in the meantime.

This finds accidents and careless code. It doesn't stop someone who edits the history table to match,
and a change is only noticed at one of the moments above.
