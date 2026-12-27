# Garden office migration

[![tests](https://github.com/Vimpil/garden-office-migration/actions/workflows/tests.yml/badge.svg)](https://github.com/Vimpil/garden-office-migration/actions/workflows/tests.yml)

Taking over an old PHP application without stopping it: its behavior is recorded, its pages are replaced one at a time, and its database is restructured **while the old and the new code are both in use**.

**Demonstration project.** The garden association, its application and its data are invented. The "old" application was written for this project, in the style of its time, to have something realistic to replace. Nothing here was built for a client or ran in production.

## The starting point

A garden association rents out plots. Its application from 2009 has three pages (`old/`): a list, a bill and a form. It works, and nobody wants to touch it. Dates are typed by hand and stored as text, extras are a comma list in one column, input goes directly into SQL, and there are no tests.

## The steps

**1. Record what it does, including the mistakes.** `OldBehaviorTest` sends requests to the unchanged application and compares every answer with [a recording](tests/recorded/old-application.txt). This is how the surprises came to light. One example: a member whose joining date was typed as `1.5.2019` gets a discount meant for ten years of membership.

**2. Put a switch in front.** `public/index.php` is the only entry point, and `NEW_PAGES=plots,bill` decides which pages the new code (`new/`) serves. Moving a page back is a change of configuration.

**3. Compare old and new.** `ComparisonTest` sends the same requests to both, on random data, and compares the visible text and the stored rows. Eight differences are deliberate and listed in [DECISIONS.md](DECISIONS.md); any other fails the test. For bills the test goes further: it corrects the typing errors, asks the *old* code again, and expects exactly the bill of the new code.

**4. Change the database under both.**

| Stage | What happens | Who writes | Way back |
|---|---|---|---|
| `expand` | New columns and a new table appear beside the old ones. Triggers fill them on every write. | old places | yes¹ |
| `backfill` | Existing rows are converted in small batches. | old places | yes¹ |
| `verify` | Compares both sides with a second implementation of the conversion. | | |
| `switch` | One `UPDATE` turns the direction round. The new code writes the new places, and the triggers keep the old columns correct. | new places | `back` |
| `contract` | The old columns are removed. Dates that nobody could read are kept in a table. | new places | no |

¹ The old application does not use the additions, so nothing needs to be undone.

```mermaid
flowchart LR
    B[Browser] --> I["public/index.php<br>NEW_PAGES decides"]
    I --> O["old/<br>unchanged code of 2009"]
    I --> N["new/"]
    O -- "reads and writes" --> OC[("old columns<br>'1.5.2019', 'water,shed'")]
    N -- reads --> NC[("new places<br>DATE, plot_extras")]
    N -- "writes to the side<br>that is valid now" --> OC & NC
    OC <-- "triggers copy, in the direction<br>that one row prescribes" --> NC
    M["bin/schema"] -. "changes this row" .-> D[("migration")]
    D -. "read by every write" .- OC & NC
```

**Every step may die anywhere.** If the connection breaks, run the same command again. `MigrationTest` cuts the connection before each single statement of `expand`, `switch`, `back` and `contract`, lets the office rent a plot in this half-finished state, repeats the step and compares both sides. Two steps never run at the same time: the second one is refused.

**Under load.** Four separate processes rent plots over HTTP through the old and the new code while the structure grows, and two of them continue while the direction changes 31 times. At the end, every change that was confirmed to a writer must be in the database.

## What the tests found

These problems came up while building it. They are the reason for some code that may look strange.

- **A switch that could die half way.** The first version dropped the triggers of one direction and created those of the other: 17 statements. If it died at one of 12 places in between, the old application went on working, but nobody copied its changes any more, and nothing reported it. MySQL and MariaDB cannot do this inside a transaction. Now the triggers know both directions from the beginning, and the switch is a single `UPDATE`. The reasons are in [DECISIONS.md](DECISIONS.md#how-the-direction-changes).
- **An extra that broke the old form.** With "ß,ss" in the field for extras, the old form stopped saving during the migration, because MySQL takes the two for the same word and the new table refused the "repeated" one. Extras are now compared byte by byte, as the old PHP code does.
- **Deadlocks in the old application.** `DELETE` and `INSERT` in a trigger lock gaps between rows, and two people changing neighboring plots blocked each other. The old code could not be changed, so its triggers now take turns. Without them, four neighbors who changed their plots all the time met up to 109 deadlocks in three seconds, depending on the server. With them there were none.
- **MariaDB and MySQL disagree about 31 February.** In a trigger, MariaDB stored it as `0000-00-00`, MySQL as `NULL`. `verify` noticed, because it does not use the conversion of the triggers.
- **A bill that stops halfway.** On PHP 8 the old bill page fails for some dates after printing half of the page.
- **A new PHP version changes old bills.** On PHP 8.4 the untouched old page prints 26.42 where it printed 26.43 before, because `number_format()` rounds some half cents differently. Of the 10,000 possible plot sizes up to 1,000 m², 618 cost one cent less. The new code calculates in whole numbers and gives the same amounts on every version.

## Run it

You need PHP 8.3 or newer with `mysqli`, `pdo_mysql`, `dom` and `curl`, Composer, and Docker for the database.

```bash
docker compose up -d --wait
composer install
composer test
composer analyse
```

```bash
composer sabotage
```

`composer sabotage` removes thirteen safeguards one at a time, for example the lock at the switch, and checks that the tests notice each one.

`RECORD=1 composer test` records the old application again. `SEED=… composer test` repeats a comparison with the same data.

### Walk through the migration

This takes the invented office from the old database to the new one and back. Start with an empty database:

```bash
docker compose down -v && docker compose up -d --wait
```

Load the old schema and a few rows:

```bash
docker compose exec -T database mariadb -ugarden -pgarden garden_test < schema/original.sql
docker compose exec -T database mariadb -ugarden -pgarden garden_test <<'SQL'
INSERT INTO members (name, joined) VALUES ('Ana', '24.03.2011'), ('Marko', '2.6.2025');
INSERT INTO plots (nr, area, member, since, extras) VALUES (1, 120, 1, '1.5.2019', 'water,shed'), (2, 75.5, 0, '', '');
SQL
```

The old code, the new code and the migration command read the same settings. These match `compose.yaml`:

```bash
export DB_HOST=127.0.0.1 DB_PORT=3306 DB_NAME=garden_test DB_USER=garden DB_PASSWORD=garden
```

```bash
bin/schema expand     # new columns beside the old ones; triggers keep both in step
bin/schema backfill   # fill the new places in small batches
bin/schema verify     # compare both sides
bin/schema switch     # the new places become the valid ones
bin/schema back       # and the way back
bin/schema stage      # where you are now
```

`bin/schema switch` again, then `bin/schema contract --old-code-is-retired` removes the old columns. That last step cannot be undone, and the old pages no longer work after it.

To see the pages, with the new code serving two of them:

```bash
NEW_PAGES=plots,bill php -S 127.0.0.1:8000 public/index.php
```

Open <http://127.0.0.1:8000/plots> and <http://127.0.0.1:8000/bill?member=1>. Leave out `NEW_PAGES` to see the old code serve the same pages.

Last local run, 26 December 2026: 34 tests on MariaDB 10.11 and 11.4 and on MySQL 8.0 and 8.4, with PHP 8.3, 8.4 and 8.5, though not in every combination. All 13 deliberate defects were noticed. The steps of the GitHub Actions workflow were run in containers with the program `act`, for PHP 8.3, 8.4 and 8.5. On 26 December 2026 the workflow also passed on GitHub in all six combinations of PHP 8.3, 8.4 and 8.5 with MariaDB 11.4 and MySQL 8.4.

## Limits

- Three pages and two tables. In a real application most of the work is finding out what is used and by whom. Access logs and conversations do that, not code.
- The switch needs the old code to have stopped *writing* dates and extras. It may still read. A forgotten old page that still writes them gets an error instead of losing the change silently.
- While the triggers take turns, changes to plots run one after another. That is fine for an office and would need another solution under heavy load.
- The switch waits for changes that are under way, and later changes wait for the switch. A very long transaction would delay everybody, until the switch gives up after `innodb_lock_wait_timeout` and nothing has changed.
- Every write to these tables also reads one row and locks it for reading. The costs of that were not measured.
- `verify` reads both tables into memory. For millions of rows it would have to work in batches.
- With binary logging, MySQL lets an ordinary user create triggers only if `log_bin_trust_function_creators` is on.
- The old pages are insecure on purpose. Do not put this project on a public server. The new pages have no login either.

**Worth doing next:** measure what the triggers cost for each write, let `verify` work in batches, and try the whole migration with a replica.

## Background

The methods are public knowledge: [characterization tests](https://en.wikipedia.org/wiki/Characterization_test), the [strangler fig](https://martinfowler.com/bliki/StranglerFigApplication.html) and [parallel change](https://martinfowler.com/bliki/ParallelChange.html).

[MIT license](LICENSE)

## License

[MIT](LICENSE)
