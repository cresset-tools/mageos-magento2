<?php
/**
 * Per-table schema fingerprints for the parallel harness.
 *
 * parallel-modules records the template's fingerprints once per run and
 * reset-worker compares a slot's against them, so a reset can rebuild
 * exactly the tables whose structure a test changed (indexer table swaps,
 * price-index dimension modes, ALTERs) instead of reloading the whole
 * dump. Columns and indexes only: data, AUTO_INCREMENT and index
 * cardinality are not structure. Two flat information_schema queries
 * (~0.1 s for ~370 tables); correlated per-table subqueries make MariaDB
 * open every table again and take minutes.
 *
 * @param callable(string): string $query runs SQL against the target
 *        database and returns its tab-separated, header-less output
 * @return array<string, string> table name => md5 of its structure
 */
return static function (callable $query): array {
    $parts = [];
    $columns = $query(
        "SELECT table_name, column_name, column_type, is_nullable, IFNULL(column_default, '~'),"
        . " extra, IFNULL(collation_name, '')"
        . ' FROM information_schema.columns WHERE table_schema = DATABASE()'
        . ' ORDER BY table_name, ordinal_position'
    );
    foreach (array_filter(explode("\n", $columns)) as $line) {
        $parts[strtok($line, "\t")][] = 'c' . $line;
    }
    $indexes = $query(
        "SELECT table_name, index_name, seq_in_index, column_name, non_unique, index_type, IFNULL(sub_part, '')"
        . ' FROM information_schema.statistics WHERE table_schema = DATABASE()'
        . ' ORDER BY table_name, index_name, seq_in_index'
    );
    foreach (array_filter(explode("\n", $indexes)) as $line) {
        $parts[strtok($line, "\t")][] = 'i' . $line;
    }
    return array_map(static fn (array $p): string => md5(implode("\n", $p)), $parts);
};
