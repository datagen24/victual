BEGIN;
INSERT INTO bench_plain (v) SELECT g FROM generate_series(1, 1000) AS g;
ROLLBACK;
