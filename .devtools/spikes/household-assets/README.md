# Household asset spike

Evidence for three Proposed records:
[ADR-0064](../../../docs/adr/0064-properties-are-records-above-location-roots.md) (properties),
[ADR-0061](../../../docs/adr/0061-assets-are-individual-records-and-quantity-belongs-to-the-purchase.md)
(assets and purchases) and
[ADR-0065](../../../docs/adr/0065-batteries-install-as-packs-into-optional-compartments.md)
(battery installation). The spike builds the constraints, triggers and functions those
records rely on against stand-in tables and probes them. It is not the production
implementation, and its tables are not Victual's schema. It does not test authorization:
rights on properties wait on plan 38 question 2 and the principal ADR-0063 proposes.

## Run

```sh
.devtools/spikes/household-assets/run.sh
```

It needs PostgreSQL 15 or later server binaries, at `PG_BIN` (default
`/usr/lib/postgresql/16/bin`), and a `psql` client. `initdb` refuses to run as root; in a
root container run it as the `postgres` user, for example
`runuser -u postgres -- bash .devtools/spikes/household-assets/run.sh`, from a copy the
`postgres` user can read. The script creates a throwaway cluster, loads
[schema.sql](schema.sql), runs [probes.sql](probes.sql), then runs
[concurrent.sh](concurrent.sh), which installs one battery from two sessions at once. A failed
probe stops the script with a non-zero exit.

## Results, 2026-12-02

PostgreSQL 16.15 (Ubuntu 16.15-0ubuntu0.24.04.1), local cluster. All 17 probes passed; the full
output is [results.txt](results.txt).

| Probe | Record and decision | Result |
|---|---|---|
| P1–P3 | ADR-0064 decision 4: root names unique within a property, unassigned roots unique among themselves | Pass |
| P4 | ADR-0064 decision 2: `property_id` refused on a non-root | Pass |
| P5 | ADR-0064 decision 3: descendants derive the root's property; paths unchanged | Pass |
| P6, P8 | ADR-0064 decision 7: first assignment and same-property reparenting use the generic path | Pass |
| P7, P9 | ADR-0064 decision 7: a change of property is refused on the generic path and performed by the move function, which records it and leaves stock alone | Pass |
| P10 | ADR-0061 decisions 2 and 3: a line of 12 at 100.00 creates 12 assets costing 100.00 in total | Pass |
| P11 | ADR-0061 consequence: a quantity above the limit writes nothing | Pass |
| P12 | ADR-0061 decision 3: disposal leaves the purchase line unchanged | Pass |
| P13 | ADR-0065 decision 3: transfer between tools needs the flag; the refusal names the current asset | Pass |
| P14 | ADR-0065 decision 10: into and out of a charger without the flag; seating records one cycle; undo leaves the installation | Pass |
| P15 | ADR-0065 decisions 5 and 6: count and form factor enforced, chemistry warns, a set counts its cells | Pass |
| P16, P17 | ADR-0065 decision 2: the partial unique index refuses a second active installation, including from a concurrent session | Pass |
