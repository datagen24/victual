BEGIN;
INSERT INTO bench_traced (v) SELECT g FROM generate_series(1, 1000) AS g;
ROLLBACK;
