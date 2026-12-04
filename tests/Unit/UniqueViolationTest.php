<?php

declare(strict_types=1);

namespace Pharaonic\Laravel\Follows\Tests\Unit;

use Illuminate\Database\QueryException;
use PDOException;
use Pharaonic\Laravel\Follows\Support\FollowManager;
use PHPUnit\Framework\TestCase;

class UniqueViolationTest extends TestCase
{
    /**
     * PDO's errorInfo: SQLSTATE, driver code, and the driver's own text.
     *
     * @return array<string, array{0: string, 1: int|null, 2: string, 3: bool}>
     */
    public function errors(): array
    {
        return [
            'mysql duplicate entry' => ['23000', 1062, "Duplicate entry 'x' for key 'follows_unique_pair'", true],
            'mysql not null' => ['23000', 1048, "Column 'follower_id' cannot be null", false],
            'mysql foreign key' => ['23000', 1452, 'Cannot add or update a child row', false],
            'mysql gone away' => ['HY000', 2006, 'MySQL server has gone away', false],
            'pgsql unique violation' => ['23505', 7, 'ERROR:  duplicate key value violates unique constraint "follows_unique_pair"', true],
            'pgsql not null' => ['23502', 7, 'ERROR:  null value in column "follower_id"', false],
            'sqlite unique' => ['23000', 19, 'UNIQUE constraint failed: follows.followable_type, follows.followable_id', true],
            'sqlite unique, extended code' => ['23000', 2067, 'UNIQUE constraint failed: follows.followable_type, follows.followable_id', true],
            'sqlite not null' => ['23000', 19, 'NOT NULL constraint failed: follows.follower_id', false],
            'sqlite check quoting the unique text' => ['23000', 19, "CHECK constraint failed: x = 'UNIQUE constraint failed: '", false],
            'sqlite locked' => ['HY000', 5, 'database is locked', false],
            'unique code with another sqlstate' => ['HY000', 1062, "Duplicate entry 'x' for key 'follows_unique_pair'", false],
            'mariadb snapshot conflict' => ['HY000', 1020, "Record has changed since last read in table 'follows'", false],
            'sqlsrv duplicate key' => ['23000', 2627, "[Microsoft][ODBC Driver 18 for SQL Server][SQL Server]Violation of UNIQUE KEY constraint 'follows_unique_pair'.", true],
            'sqlsrv unique index' => ['23000', 2601, "[Microsoft][ODBC Driver 18 for SQL Server][SQL Server]Cannot insert duplicate key row in object 'dbo.follows' with unique index 'follows_unique_pair'.", true],
        ];
    }

    /**
     * @dataProvider errors
     */
    public function test_only_unique_violations_are_recognized(string $sqlState, ?int $driverCode, string $message, bool $unique): void
    {
        $this->assertSame($unique, FollowManager::isUniqueViolation($this->exception($sqlState, $driverCode, $message)));
    }

    public function test_bindings_never_make_an_error_a_unique_violation(): void
    {
        // Laravel appends the statement with its bindings to the message.
        $exception = $this->exception('23000', 1048, "Column 'follower_id' cannot be null", ["UNIQUE constraint failed: ' for key 'follows_unique_pair'"]);

        $this->assertStringContainsString('follows_unique_pair', $exception->getMessage());
        $this->assertFalse(FollowManager::isUniqueViolation($exception));
        $this->assertFalse(FollowManager::isPairViolation($exception, 'follows'));
    }

    public function test_bindings_never_make_another_index_the_pair_index(): void
    {
        $exception = $this->exception('23000', 1062, "Duplicate entry 'x' for key 'follows_one_per_follower'", ["x' for key 'follows_unique_pair'"]);

        $this->assertStringContainsString('follows_unique_pair', $exception->getMessage());
        $this->assertTrue(FollowManager::isUniqueViolation($exception));
        $this->assertFalse(FollowManager::isPairViolation($exception, 'follows'));
    }

    /**
     * @return array<string, array{0: string, 1: int, 2: string, 3: bool}>
     */
    public function pairViolations(): array
    {
        return [
            'mysql 5.7 and mariadb' => ['23000', 1062, "Duplicate entry 'P-1-U-1' for key 'follows_unique_pair'", true],
            'mysql 8' => ['23000', 1062, "Duplicate entry 'P-1-U-1' for key 'follows.follows_unique_pair'", true],
            'mysql, a value quoting the index' => ['23000', 1062, "Duplicate entry 'x' for key 'follows_unique_pair'-1' for key 'follows_one_per_follower'", false],
            'pgsql' => ['23505', 7, "ERROR:  duplicate key value violates unique constraint \"follows_unique_pair\"\nDETAIL:  Key (followable_type)=(x) already exists.", true],
            'pgsql, a value quoting the index' => ['23505', 7, "ERROR:  duplicate key value violates unique constraint \"follows_one_per_follower\"\nDETAIL:  Key (follower_type)=(constraint \"follows_unique_pair\") already exists.", false],
            'sqlsrv' => ['23000', 2601, "[Microsoft][ODBC Driver 18 for SQL Server][SQL Server]Cannot insert duplicate key row in object 'dbo.follows' with unique index 'follows_unique_pair'. The duplicate key value is (x).", true],
            'sqlsrv, a value quoting the index' => ['23000', 2601, "[Microsoft][ODBC Driver 18 for SQL Server][SQL Server]Cannot insert duplicate key row in object 'dbo.follows' with unique index 'follows_one_per_follower'. The duplicate key value is (with unique index 'follows_unique_pair'.).", false],
            'another index' => ['23000', 1062, "Duplicate entry 'x' for key 'follows_one_per_follower'", false],
            'a longer index name' => ['23000', 1062, "Duplicate entry 'x' for key 'old_follows_unique_pair'", false],
            'not a unique violation' => ['23000', 1048, "Column 'follows_unique_pair' cannot be null", false],
            'sqlite lists columns' => ['23000', 19, 'UNIQUE constraint failed: follows.followable_type, follows.followable_id', false],
        ];
    }

    /**
     * @dataProvider pairViolations
     */
    public function test_only_the_pair_index_is_recognized(string $sqlState, int $driverCode, string $message, bool $pair): void
    {
        $this->assertSame($pair, FollowManager::isPairViolation($this->exception($sqlState, $driverCode, $message), 'follows'));
    }

    public function test_the_driver_text_is_read_from_the_pdo_message_without_error_info(): void
    {
        $pdo = new PDOException("SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'x' for key 'follows_unique_pair'", 23000);
        $exception = new QueryException('insert into "follows" ...', ["' for key 'follows_one_per_follower'"], $pdo);
        $exception->errorInfo = ['23000', 1062];

        $this->assertTrue(FollowManager::isPairViolation($exception, 'follows'));
    }

    /**
     * @return array<string, array{0: string, 1: int|null, 2: string, 3: bool}>
     */
    public function deadlocks(): array
    {
        return [
            'mysql deadlock' => ['40001', 1213, 'SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock', true],
            'mysql lock wait timeout' => ['HY000', 1205, 'SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded', false],
            'mysql duplicate entry' => ['23000', 1062, "SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'x'", false],
            'pgsql deadlock' => ['40P01', 7, 'SQLSTATE[40P01]: Deadlock detected: 7 ERROR: deadlock detected', true],
            'pgsql serialization failure' => ['40001', 7, 'SQLSTATE[40001]: Serialization failure: 7 ERROR: could not serialize access', true],
            'pgsql unique violation' => ['23505', 7, 'SQLSTATE[23505]: Unique violation: 7 ERROR: duplicate key value', false],
            'sqlite locked' => ['HY000', 5, 'SQLSTATE[HY000]: General error: 5 database is locked', false],
            'sqlsrv deadlock victim' => ['40001', 1205, 'SQLSTATE[40001]: [Microsoft][ODBC Driver 18 for SQL Server][SQL Server]Transaction was deadlocked', true],
        ];
    }

    /**
     * @dataProvider deadlocks
     */
    public function test_only_deadlocks_are_recognized(string $sqlState, ?int $driverCode, string $message, bool $deadlock): void
    {
        $pdo = new PDOException($message);
        $pdo->errorInfo = [$sqlState, $driverCode, $message];

        $exception = new QueryException('insert into "follows" ...', [], $pdo);

        $this->assertSame($deadlock, FollowManager::isDeadlock($exception));
    }

    /**
     * @return array<string, array{0: string, 1: int|string|null, 2: string, 3: bool}>
     */
    public function snapshotConflicts(): array
    {
        return [
            'mariadb record changed' => ['HY000', 1020, "Record has changed since last read in table 'follows'", true],
            'driver code as a string' => ['HY000', '1020', "Record has changed since last read in table 'follows'", true],
            'mysql deadlock' => ['40001', 1213, 'Deadlock found when trying to get lock', false],
            'pgsql error 1020 in the text only' => ['22P02', 7, 'ERROR:  invalid input syntax: 1020', false],
            'no driver code' => ['HY000', null, 'General error: 1020', false],
        ];
    }

    /**
     * @dataProvider snapshotConflicts
     *
     * @param  int|string|null  $driverCode
     */
    public function test_only_snapshot_conflicts_are_recognized(string $sqlState, $driverCode, string $message, bool $conflict): void
    {
        $pdo = new PDOException('SQLSTATE['.$sqlState.']: General error: '.$message);
        $pdo->errorInfo = [$sqlState, $driverCode, $message];

        // The bindings Laravel appends to the message never count.
        $exception = new QueryException('insert into "follows" ...', ['1020'], $pdo);

        $this->assertSame($conflict, FollowManager::isSnapshotConflict($exception));
    }

    /**
     * @param  array<int, string>  $bindings
     */
    private function exception(string $sqlState, ?int $driverCode, string $message, array $bindings = []): QueryException
    {
        $pdo = new PDOException('SQLSTATE['.$sqlState.']: '.$message);
        $pdo->errorInfo = [$sqlState, $driverCode, $message];

        return new QueryException('insert into "follows" values (?)', $bindings, $pdo);
    }
}
