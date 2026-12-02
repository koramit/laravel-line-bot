<?php

namespace Koramit\LaravelLINEBot\Tests;

use Koramit\LaravelLINEBot\Support\UserIdColumn;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class UserIdColumnTest extends TestCase
{
    /**
     * Type names and definitions as reported by Schema::getColumnType() for users.id.
     *
     * @return array<string, array{string, string, string, string}>
     */
    public static function usersIdColumns(): array
    {
        return [
            'mariadb increments' => ['mariadb', 'int', 'int(10) unsigned', 'unsignedInteger'],
            'mariadb id' => ['mariadb', 'bigint', 'bigint(20) unsigned', 'unsignedBigInteger'],
            'mysql increments' => ['mysql', 'int', 'int unsigned', 'unsignedInteger'],
            'mysql signed bigint' => ['mysql', 'bigint', 'bigint', 'bigInteger'],
            'mysql signed int' => ['mysql', 'int', 'int', 'integer'],
            'pgsql increments' => ['pgsql', 'int4', 'integer', 'unsignedInteger'],
            'pgsql id' => ['pgsql', 'int8', 'bigint', 'unsignedBigInteger'],
            'sqlite integer' => ['sqlite', 'integer', 'integer', 'unsignedInteger'],
        ];
    }

    #[DataProvider('usersIdColumns')]
    public function test_user_id_column_matches_the_users_key_type(string $driver, string $typeName, string $definition, string $expected): void
    {
        $this->assertSame($expected, UserIdColumn::typeFor($driver, $typeName, $definition));
    }

    public function test_non_integer_users_key_is_rejected_with_a_clear_error(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('LINE bot migrations need an integer users.id; found [char].');

        UserIdColumn::typeFor('mysql', 'char', 'char(36)');
    }
}
