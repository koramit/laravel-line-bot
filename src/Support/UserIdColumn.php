<?php

namespace Koramit\LaravelLINEBot\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ColumnDefinition;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Builds a column that references `users.id` with the same integer type. MySQL and MariaDB
 * reject a foreign key whose column type differs from the referenced key, and host apps may use
 * either `id()` (unsigned bigint) or `increments()` (unsigned int) for their users table.
 */
final class UserIdColumn
{
    public static function add(Blueprint $table, string $column = 'user_id'): ColumnDefinition
    {
        // `migrate --pretend` does not run the inspection query, so show Laravel's default key type.
        if (Schema::getConnection()->pretending()) {
            return $table->unsignedBigInteger($column);
        }

        $type = self::typeFor(
            Schema::getConnection()->getDriverName(),
            Schema::getColumnType('users', 'id'),
            Schema::getColumnType('users', 'id', true),
        );

        return $table->{$type}($column);
    }

    /**
     * @return 'unsignedBigInteger'|'unsignedInteger'|'bigInteger'|'integer'
     */
    public static function typeFor(string $driver, string $typeName, string $definition): string
    {
        $typeName = strtolower($typeName);
        $isBig = in_array($typeName, ['bigint', 'int8'], true);
        if (! $isBig && ! in_array($typeName, ['int', 'int4', 'integer', 'mediumint', 'smallint', 'int2', 'tinyint'], true)) {
            throw new RuntimeException("LINE bot migrations need an integer users.id; found [$typeName].");
        }

        // Only MySQL and MariaDB distinguish signed keys; other drivers ignore "unsigned".
        $isSigned = in_array($driver, ['mysql', 'mariadb'], true)
            && ! str_contains(strtolower($definition), 'unsigned');

        return match (true) {
            $isBig && $isSigned => 'bigInteger',
            $isBig => 'unsignedBigInteger',
            $isSigned => 'integer',
            default => 'unsignedInteger',
        };
    }
}
