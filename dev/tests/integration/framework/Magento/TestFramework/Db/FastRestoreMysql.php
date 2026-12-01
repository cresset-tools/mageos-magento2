<?php
/**
 * Copyright 2026 Mage-OS
 * All Rights Reserved.
 */
declare(strict_types=1);

namespace Magento\TestFramework\Db;

/**
 * Parallel-harness drop-in for the application's Mysql instance.
 *
 * Tests that change the schema can't use DbIsolation (DDL commits the
 * isolation transaction), so they restore the database from the install
 * dump instead: Indexer\TestCase after each class, IndexerDimensionMode
 * after each test. A dump reload recreates all ~350 tables, ~15 s apiece
 * and ~150 times a run. In a harness slot the same state comes from
 * `reset-worker --db-only`: rebuild only the tables whose structure
 * changed, reset the data of the rest — well under a second. It also
 * puts back the slot's search index prefix, which the dump lacks.
 *
 * Anything unexpected (no slot, foreign schema, reset failure) falls back
 * to the framework's dump reload, so this can only make a restore faster.
 */
class FastRestoreMysql extends Mysql
{
    /**
     * Swap the application's DB instance for this class.
     *
     * The framework constructs Db\Mysql directly, so there's no DI seam;
     * replacing the instance once after bootstrap reaches every caller,
     * which all go through Application::getDbInstance().
     *
     * @param \Magento\TestFramework\Application $application
     * @return void
     */
    public static function install(\Magento\TestFramework\Application $application): void
    {
        $original = $application->getDbInstance();
        if ($original instanceof self || !$original instanceof Mysql) {
            return;
        }
        $socket = (new \ReflectionProperty(Mysql::class, '_socket'))->getValue($original);
        $port = (new \ReflectionProperty(Mysql::class, '_port'))->getValue($original);
        $replacement = new self(
            $socket !== '' ? $socket : $original->_host . ':' . $port,
            $original->_user,
            $original->_password,
            $original->_schema,
            $original->_varPath,
            $original->_shell
        );
        (new \ReflectionProperty(\Magento\TestFramework\Application::class, '_db'))
            ->setValue($application, $replacement);
    }

    /**
     * @inheritdoc
     */
    public function restoreFromDbDump()
    {
        $slot = (int) getenv('TEST_TOKEN');
        // bootstrap-parallel.php has already pointed the env at the slot
        // database; reset-worker wants the tenant base name it derives from.
        if ($slot > 0 && preg_match('/^(.+)_t' . $slot . '$/', $this->_schema, $m)) {
            $cmd = 'BOUGIE_SERVICE_MARIADB_DATABASE=' . escapeshellarg($m[1]) . ' '
                . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 4) . '/bin/reset-worker')
                . ' ' . $slot . ' --db-only 2>&1';
            exec($cmd, $output, $rc);
            if ($rc === 0) {
                return;
            }
            fwrite(
                STDERR,
                "FastRestoreMysql: reset-worker failed (rc=$rc), falling back to the dump:\n"
                . implode("\n", $output) . "\n"
            );
        }
        parent::restoreFromDbDump();
    }
}
