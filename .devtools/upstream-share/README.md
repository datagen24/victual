# Share of original grocy code

`measure.py` reports how many lines of a revision still come from grocy, the project
Victual was forked from. It needs Python 3, Git, and a clone with full history. No CI job
runs it.

## Run the measurement

Build Git's commit graph first. It reduces a run from minutes to seconds:

```sh
git commit-graph write --reachable --changed-paths
python3 .devtools/upstream-share/measure.py
```

Pass revisions to compare them, and `--all` to add CSS, migrations, and localization:

```sh
python3 .devtools/upstream-share/measure.py --all v0.5.5 HEAD
```

The script stops on a shallow clone, where `git blame` would attribute old lines to the
wrong commit. Run `git fetch --unshallow` to fix that.

## Method

- A line is original when `git blame -w` attributes it to `acd061e2` (2026-08-16), the last
  upstream commit in this history, or to one of its ancestors.
- Blank lines, punctuation-only lines, and lines that start a comment are excluded.
- The combined share covers the PHP backend, Blade views, frontend JavaScript, and the SQL
  under `db/`. CSS, migrations, localization, tests, tooling, and the MCP sidecar are
  excluded from it.

## Results

Measured 2027-01-02 in a clone at `6977cc94`. Reproduce the table with:

```sh
python3 .devtools/upstream-share/measure.py acd061e2 v0.1.0-MVP v0.5.5 38204fbe 6977cc94
```

`38204fbe` is the last `master` commit before 2026-12-28 UTC. The move of database logic into
source files under [ADR-0059](../../docs/adr/0059-domain-logic-lives-in-postgresql-and-the-application-host-is-a-thin-layer.md)
and [ADR-0060](../../docs/adr/0060-views-functions-and-triggers-have-one-source-file-each-applied-after-the-numbered-migrations.md)
reached `master` after it. The cells give original lines, total lines, and the share.

| Area | `acd061e2` | `v0.1.0-MVP` | `v0.5.5` | `38204fbe` | `6977cc94` |
|---|---|---|---|---|---|
| PHP backend | 6,114 of 6,114 (100%) | 4,693 of 12,752 (36.8%) | 4,289 of 19,485 (22.0%) | 4,286 of 19,776 (21.7%) | 3,917 of 26,005 (15.1%) |
| Blade views | 12,899 of 12,899 (100%) | 11,724 of 13,469 (87.0%) | 11,500 of 14,170 (81.2%) | 11,500 of 14,178 (81.1%) | 11,334 of 15,193 (74.6%) |
| Frontend JS | 9,343 of 9,343 (100%) | 5,653 of 9,211 (61.4%) | 5,573 of 10,905 (51.1%) | 5,573 of 10,905 (51.1%) | 5,489 of 11,380 (48.2%) |
| PostgreSQL source | None | 0 of 2,899 (0%) | 0 of 2,914 (0%) | 0 of 2,914 (0%) | 0 of 9,248 (0%) |
| Combined | 28,356 of 28,356 (100%) | 22,070 of 38,331 (57.6%) | 21,362 of 47,474 (45.0%) | 21,359 of 47,773 (44.7%) | 20,740 of 61,826 (33.5%) |

At `6977cc94`, 20,740 of the 28,356 lines present at the fork point remain (73.1%). The
combined share fell mainly because Victual added code.

Outside the combined share at `6977cc94`, CSS is 97.9% original, localization is 97.2%, and
migrations 0001–0255 are 99.9%.

## Limits

- Blame reports no original lines under `db/`, because the PostgreSQL port was written as new
  files. The script therefore also compares SQL text with the upstream migrations. At
  `6977cc94`, 2,448 of 7,007 lines match (34.9%). Counting them as original raises the
  combined share to about 37.5%. Some views appear in both the baseline and the schema source,
  so they count twice.
- Blame can credit code moved between files to the commit that moved it, which lowers the
  original share.
- The figures count lines. They do not measure how far the design derives from grocy and do
  not change the terms in [LICENSE.md](../../LICENSE.md).
