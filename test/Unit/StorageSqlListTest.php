<?php

/**
 * Copyright 2026 The Horde Project (http://www.horde.org/)
 *
 * See the enclosed file LICENSE for license information (ASL).  If you
 * did not receive this file, see http://www.horde.org/licenses/apache.
 *
 * @author     Torben Dannhauer <torben@dannhauer.de>
 * @category   Horde
 * @copyright  2026 The Horde Project
 * @license    http://www.horde.org/licenses/apache ASL
 * @package    Ingo
 * @subpackage UnitTests
 */

namespace Horde\Ingo\Test\Unit;

use Horde_Db_Adapter_Pdo_Sqlite;
use Ingo_Rule_System_Blacklist;
use Ingo_Rule_System_Whitelist;
use Ingo_Storage_Sql;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Incremental blacklist/whitelist storage in Ingo_Storage_Sql.
 *
 * Every case runs twice: against a binary list_address column (SQLite,
 * PostgreSQL) and against a COLLATE NOCASE column, which applies the same
 * rule to "=" that the case-insensitive default collations of MySQL and
 * MariaDB do. The stored rows must come out identical either way.
 *
 * @author     Torben Dannhauer <torben@dannhauer.de>
 * @category   Horde
 * @copyright  2026 The Horde Project
 * @ignore
 * @license    http://www.horde.org/licenses/apache ASL
 * @package    Ingo
 * @subpackage UnitTests
 */
#[AllowMockObjectsWithoutExpectations]
#[CoversNothing]
class StorageSqlListTest extends TestBase
{
    private const USER = 'alice@example.com';

    private Horde_Db_Adapter_Pdo_Sqlite $db;

    protected function setUp(): void
    {
        parent::setUp();

        $registry = $this->getMockBuilder('Horde_Registry')
            ->disableOriginalConstructor()
            ->getMock();
        $registry->method('getAuth')->willReturn(self::USER);
        $GLOBALS['registry'] = $registry;
    }

    public static function collationProvider(): array
    {
        return [
            'binary column' => [''],
            'case-insensitive column' => [' COLLATE NOCASE'],
        ];
    }

    #[DataProvider('collationProvider')]
    public function testCaseOnlyChangeKeepsTheAddress(string $collate): void
    {
        $storage = $this->createStorage($collate, ['Alice@example.com']);

        $this->saveBlacklist($storage, ['alice@example.com']);

        $this->assertSame(['alice@example.com'], $this->storedBlacklist());
    }

    #[DataProvider('collationProvider')]
    public function testKeepingOneOfTwoSpellings(string $collate): void
    {
        $storage = $this->createStorage(
            $collate,
            ['Alice@example.com', 'alice@example.com']
        );

        $this->saveBlacklist($storage, ['alice@example.com']);

        $this->assertSame(['alice@example.com'], $this->storedBlacklist());
    }

    #[DataProvider('collationProvider')]
    public function testAddAndRemove(string $collate): void
    {
        $storage = $this->createStorage(
            $collate,
            ['alice@example.com', 'bob@example.com']
        );

        $this->saveBlacklist($storage, ['bob@example.com', 'carol@example.com']);

        $this->assertSame(
            ['bob@example.com', 'carol@example.com'],
            $this->storedBlacklist()
        );
        // One row deleted, one inserted; the unchanged row was not rewritten.
        $this->assertSame(2, $this->listWrites());
    }

    #[DataProvider('collationProvider')]
    public function testUnchangedListWritesNothing(string $collate): void
    {
        $storage = $this->createStorage(
            $collate,
            ['alice@example.com', 'bob@example.com']
        );
        $this->saveBlacklist($storage, ['alice@example.com', 'bob@example.com']);

        $this->assertSame(0, $this->listWrites());
        $this->assertSame(
            ['alice@example.com', 'bob@example.com'],
            $this->storedBlacklist()
        );
    }

    #[DataProvider('collationProvider')]
    public function testEmptyListRemovesAllRows(string $collate): void
    {
        $storage = $this->createStorage(
            $collate,
            ['alice@example.com', 'bob@example.com']
        );

        $this->saveBlacklist($storage, []);

        $this->assertSame([], $this->storedBlacklist());
    }

    #[DataProvider('collationProvider')]
    public function testDuplicateRowsAreCollapsed(string $collate): void
    {
        $storage = $this->createStorage(
            $collate,
            ['alice@example.com', 'alice@example.com', 'bob@example.com']
        );

        $this->saveBlacklist($storage, ['alice@example.com', 'bob@example.com']);

        $this->assertSame(
            ['alice@example.com', 'bob@example.com'],
            $this->storedBlacklist()
        );
    }

    #[DataProvider('collationProvider')]
    public function testOppositeListLosesTheAddress(string $collate): void
    {
        $storage = $this->createStorage(
            $collate,
            ['bob@example.com'],
            ['alice@example.com', 'bob@example.com']
        );

        $this->saveBlacklist($storage, ['alice@example.com', 'bob@example.com']);

        $this->assertSame(
            ['alice@example.com', 'bob@example.com'],
            $this->storedBlacklist()
        );
        $this->assertSame([], $this->storedWhitelist());
    }

    #[DataProvider('collationProvider')]
    public function testLoadReturnsAddressesSorted(string $collate): void
    {
        $storage = $this->createStorage(
            $collate,
            ['carol@example.com', 'alice@example.com', 'bob@example.com']
        );

        $this->assertSame(
            ['alice@example.com', 'bob@example.com', 'carol@example.com'],
            $storage->getSystemRule(Ingo_Rule_System_Blacklist::class)->addresses
        );
    }

    /**
     * @param string[] $blacklist  Rows seeded into ingo_lists as stored.
     * @param string[] $whitelist  Rows seeded into ingo_lists as stored.
     */
    private function createStorage(
        string $collate,
        array $blacklist,
        array $whitelist = []
    ): Ingo_Storage_Sql {
        $this->db = new Horde_Db_Adapter_Pdo_Sqlite([
            'dbname' => ':memory:',
            'charset' => 'utf-8',
        ]);

        $this->db->execute(
            'CREATE TABLE ingo_rules ('
            . 'rule_id INTEGER PRIMARY KEY AUTOINCREMENT, '
            . 'rule_owner VARCHAR(255) NOT NULL, '
            . 'rule_name VARCHAR(255) NOT NULL, '
            . 'rule_action INTEGER NOT NULL, '
            . 'rule_value VARCHAR(255), '
            . 'rule_flags INTEGER, '
            . 'rule_conditions TEXT, '
            . 'rule_combine INTEGER, '
            . 'rule_stop INTEGER, '
            . 'rule_active INTEGER NOT NULL DEFAULT 1, '
            . 'rule_order INTEGER NOT NULL DEFAULT 0)'
        );
        $this->db->execute(
            'CREATE TABLE ingo_lists ('
            . 'list_owner VARCHAR(255) NOT NULL, '
            . 'list_blacklist INTEGER DEFAULT 0, '
            . 'list_address VARCHAR(255) NOT NULL' . $collate . ')'
        );

        /* Count every row written to ingo_lists; reset after seeding. */
        $this->db->execute('CREATE TABLE list_writes (n INTEGER NOT NULL)');
        $this->db->execute('INSERT INTO list_writes (n) VALUES (0)');
        foreach (['INSERT', 'DELETE'] as $event) {
            $this->db->execute(sprintf(
                'CREATE TRIGGER list_writes_%s AFTER %s ON ingo_lists '
                . 'BEGIN UPDATE list_writes SET n = n + 1; END',
                strtolower($event),
                $event
            ));
        }

        /* Seed the system rule rows so _load() does not create them, which
         * would need every other Ingo table. 7 = blacklist, 9 = whitelist. */
        foreach ([[7, 'Blacklist', 1], [9, 'Whitelist', 2]] as [$action, $name, $order]) {
            $this->db->insert(
                'INSERT INTO ingo_rules (rule_owner, rule_name, rule_action, '
                . 'rule_value, rule_order) VALUES (?, ?, ?, ?, ?)',
                [self::USER, $name, $action, '', $order]
            );
        }

        foreach ([1 => $blacklist, 0 => $whitelist] as $flag => $addresses) {
            foreach ($addresses as $address) {
                $this->db->insert(
                    'INSERT INTO ingo_lists (list_owner, list_blacklist, '
                    . 'list_address) VALUES (?, ?, ?)',
                    [self::USER, $flag, $address]
                );
            }
        }
        $this->db->execute('UPDATE list_writes SET n = 0');

        return new Ingo_Storage_Sql([
            'db' => $this->db,
            'charset' => 'UTF-8',
            'table_forwards' => 'ingo_forwards',
            'table_lists' => 'ingo_lists',
            'table_rules' => 'ingo_rules',
            'table_spam' => 'ingo_spam',
            'table_vacations' => 'ingo_vacations',
        ]);
    }

    /**
     * @param string[] $addresses
     */
    private function saveBlacklist(Ingo_Storage_Sql $storage, array $addresses): void
    {
        $rule = $storage->getSystemRule(Ingo_Rule_System_Blacklist::class);
        $rule->addresses = $addresses;
        $storage->updateRule($rule);
    }

    /**
     * @return string[]
     */
    private function storedBlacklist(): array
    {
        return $this->storedList(1);
    }

    /**
     * @return string[]
     */
    private function storedWhitelist(): array
    {
        return $this->storedList(0);
    }

    /**
     * @return string[]
     */
    private function storedList(int $flag): array
    {
        return $this->db->selectValues(
            'SELECT list_address FROM ingo_lists WHERE list_owner = ? AND '
            . 'list_blacklist = ? ORDER BY list_address',
            [self::USER, $flag]
        );
    }

    /**
     * Rows inserted into or deleted from ingo_lists since the storage object
     * was created.
     */
    private function listWrites(): int
    {
        return (int) $this->db->selectValue('SELECT n FROM list_writes');
    }
}
