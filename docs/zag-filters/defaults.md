# Default values

A Zag filter can start pre-selected. **Filter select** (`zag-filter-select`)
and **Sort** (`zag-sort`) have a **Default value** control in their filter
group. The filter select also has **Require a selection**.

Bricks has no filter default of its own. A filter applies on page load only
when its URL parameter is present. Defaults reuse that path, so a page with a
default behaves exactly like the same page opened on `?param=value`: the query
is filtered on the server, the element renders with the value selected, and
option counts and chips agree.

## Controls

| Control | Notes |
|---|---|
| Default value | The option **value**, not its label. Taxonomy source: the term slug. WP field or custom field: the stored value. Separate several with commas on a multi-select. A single select keeps the first |
| Default value *(Sort)* | A sort option as `field_ORDER`, the same values the menu uses (`sort_option_items()`): `date_DESC`, `title_ASC`, or a custom field key such as `price_ASC` |
| Require a selection *(Filter select)* | Only shown once a default is set. The filter can never be empty: clearing it, removing its chip, or Clear all puts the default back. Its chip is hidden while it holds the default, because there is nothing to remove |

A value in the URL always wins over the default, an empty one included
(`?topic=` shows everything even if `topic` has a default).

## Behaviour

| Action | Without Require a selection | With it |
|---|---|---|
| Page load, no parameter | Default applied | Default applied |
| Page load, parameter in the URL | URL value | URL value |
| Bricks Reset (filter submit) | Back to the default | Back to the default |
| Removing the chip, Clear all, deselecting | Empty: everything shows | Default put back |
| Browser back to a state with the filter empty | Empty | Default put back (one extra request) |

## How it works

**Server (`inc/zag-filters/defaults.php`).** `Filter_Defaults` writes each
defaulted filter's parameter into `$_GET` on page loads, before Bricks reads
it. The key is the filter's URL parameter (nice name) or `brx_<element id>`
(`filter_url_key()`, shared with `Query_Filters_Bridge::recover_multi_value()`).
It runs at the earliest of three moments:

1. `template_redirect` priority 0, scanning the active header, content and
   footer templates (`Query_Filters_Bridge::active_template_elements()`, also
   what the smart search's keyword pass reads).
2. `bricks/posts/query_vars` priority 1, for a loop that builds its query
   before step 1 had templates to read.
3. `bricks/element/settings` priority 1 on each Zag filter, for one the page
   scan cannot see, such as inside a component. This one only helps loops that
   render after the filter.

**Filter requests are never touched.** There the visitor's state is in
`selectedFilters`, and a filter missing from it means "cleared". As a fallback
for the selected state, `Element_Zag_Filter_Select::get_current_value()` shows
the default when a page load arrives with no value, never on a filter request.

**Frontend (`src/zag-filters/bricks.js`).** `seedFilterInstance(root, { value,
resetValue, required })` sets the Bricks filter's `originalValue` to the
default, which is what Bricks' Reset puts back. When the seeded value is the
default, it also calls `bricksUtils.updateSelectedFilters()` without fetching:
Bricks fills that registry from the URL, so without it the next request
(another filter, pagination) would go out without the default.

`settledValue()` swaps an empty value for the default on a required filter.
Every write goes through `applyFilters()`, which calls it, so chips, Clear all
and the smart search all respect it without knowing. `driveFilters()` and the
select's `onValueChange` repaint from what the filter holds afterwards, and
`resync()` re-applies the default when something outside our code (browser
back, a native Bricks element) emptied the filter.

## Limits

- **The date picker has no default.** Its value is a date or range string,
  and a fixed date in page data goes stale. A relative default ("today",
  "next 7 days") would need its own control.
- Elements inside a component are only reached by step 3 above, so a loop
  that renders before such a filter is not filtered on first load.
- Values are not checked against the options. A slug that matches no term
  filters to nothing, the same as the URL would.
- Reset returning to the default relies on Bricks' reset restoring
  `originalValue` (the datepicker shim's `setDate()` is the same mechanism).
  Not verified against Bricks source for checkbox-type (multi-select)
  filters: check on a real page, and again after Bricks updates.

## Testing

`php tests/zag-filters/impersonation-test.php` covers parsing the setting, the
URL key, which parameters a page load adds (and that a URL value wins), and
the page load / filter request split in `get_current_value()`. The frontend
part has no automated test; check Reset, chip removal and back/forward on a
page with a defaulted filter.
