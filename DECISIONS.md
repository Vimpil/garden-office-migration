# Decisions

## Where the new code deliberately differs from the old

Every other difference is a defect. `ComparisonTest` compares both versions on random data and fails if it finds a difference that is not in this list, or if an entry of this list is no longer needed.

In a real takeover the customer decides these points. Those marked **€** change bills, so `bin/schema verify` and the comparison would first go to the office as a list of names and amounts.

| | Old application | New application | Reason |
|---|---|---|---|
| D1 **€** | A joining date typed as `1.5.2019` counts as the year 19, so the member gets the ten-year discount at once. | Reads the date correctly; the discount starts after ten years. | A missing zero must not change a price. |
| D2 **€** | `water, shed` with a space: the shed is never charged. | Spaces are ignored; the shed is charged. | Two members with the same contract paid different amounts. |
| D3 | Renting a plot that is taken silently replaces the tenant. | Refused with 409. | The old behavior lost data. |
| D4 | A bill for an unknown member is an empty page, and a plot can be rented to somebody who does not exist. | 404 and 409. | An empty bill looks like a real one. |
| D5 | An apostrophe in the search gives "Database error"; HTML in a name is executed by the browser. | Both are treated as text. | These are security holes (SQL injection and cross-site scripting). |
| D6 | An unreadable date (`31.02.2015`, `spring`) is shown as typed. On PHP 8, a bill stops in the middle if the date has no year at the expected position. | The date is shown empty. The discount is kept, as the old rule gave it wherever it could finish, until the office enters a real date. | Nobody should lose a discount because of a typing error from years ago. The original texts are kept. |
| D7 | Any text is stored as a date or an extra. | Refused with 400. | This is where D1, D2 and D6 came from. |
| D8 **€** | Only on PHP 8.4 and newer: some amounts with exactly half a cent are rounded down, for example 75.5 m² cost 26.42. Up to PHP 8.3 they cost 26.43. | 26.43 on every version. | `number_format()` has rounded differently since PHP 8.4, and 0.35 has no exact floating point value. The old application changes these bills when the server gets a new PHP version, without any change in its code. |

## Kept on purpose

- The discount counts calendar years, not full years.
- The total is made from exact amounts, so it can differ by a cent from the sum of the printed lines.
- `%` and `_` work as wildcards in the search.
- An unknown plot answers with status 200 and a message.

## How the direction changes

During the migration exactly one side is written, and triggers copy to the other. At the switch this has to turn round while people are working. Four ways were considered.

| Way | Why not, or why |
|---|---|
| The new code writes both sides | Then the old code, which writes only one, would still need triggers, and there would be two implementations that can disagree. |
| Copy the other direction from the application, with a queue | The old columns would be behind for a while. Then `back` could lose changes. |
| Replace the triggers of one direction by those of the other, with locked tables | **Used first, and wrong.** `DROP TRIGGER` and `CREATE TRIGGER` commit at once, also under `LOCK TABLES`. A process that dies in between leaves two sides that are no longer connected. |
| **All triggers know both directions and read one row** | Used now. Changing the direction is one `UPDATE` in one transaction, and so is going back. |

**Why the triggers read this row with a lock.** `LOCK IN SHARE MODE` lets all writers continue side by side. But the `UPDATE` of the switch has to wait until the writes under way are finished, and later writes wait for it. Without the lock, a change that began before the switch could be copied in the old direction after it.

**Price.** Every write to the two tables reads one more row, also on normal days. The triggers are longer. They disappear with `contract`.

**Only one step at a time.** Every step holds a lock with a name (`GET_LOCK`) while it runs. Otherwise a second `expand`, started a moment later, could drop and create the triggers again after the first one had already gone on. If it died there, one trigger would be missing, and no later step creates it. The lock ends with the connection, so a dead process blocks nobody.

**What happens to a forgotten old page.** After the switch, an old page could still write an old column. The change would have no effect and nobody would know. So the triggers refuse it, and the old page shows its own "Database error". Loud is better than lost.
