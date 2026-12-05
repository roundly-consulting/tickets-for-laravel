<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every instant the package stores is a UTC wall-clock string. A MySQL / MariaDB `TIMESTAMP`
 * column reads that string in the session's time zone and ends on 2038-01-19, so a due date after
 * that — or a category's `default_due_in` reaching past it — fails to save. `DATETIME` stores the
 * string as written. The values convert in this connection's session time zone, the one that
 * wrote them, so they come through unchanged.
 *
 * PostgreSQL and SQLite store both column types alike (`timestamp(0) without time zone`,
 * `datetime`): nothing to change there.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        Schema::table('ticket_categories', function (Blueprint $table): void {
            $this->datetimes($table, ['created_at', 'updated_at', 'deleted_at']);
        });

        Schema::table('ticket_sequences', function (Blueprint $table): void {
            $this->datetimes($table, ['created_at', 'updated_at']);
        });

        Schema::table('ticket_guests', function (Blueprint $table): void {
            $this->datetimes($table, ['created_at', 'updated_at', 'deleted_at']);
        });

        Schema::table('tickets', function (Blueprint $table): void {
            $this->datetimes($table, [
                'assigned_at', 'due_at', 'due_soon_notified_at', 'overdue_notified_at',
                'first_responded_at', 'resolved_at', 'closed_at', 'last_activity_at',
                'created_at', 'updated_at', 'deleted_at',
            ]);
        });

        Schema::table('ticket_fields', function (Blueprint $table): void {
            $this->datetimes($table, ['created_at', 'updated_at', 'deleted_at']);
        });

        Schema::table('ticket_tags', function (Blueprint $table): void {
            $this->datetimes($table, ['created_at', 'updated_at', 'deleted_at']);
        });

        Schema::table('ticket_tag', function (Blueprint $table): void {
            $this->datetimes($table, ['created_at']);
        });

        Schema::table('ticket_watchers', function (Blueprint $table): void {
            $this->datetimes($table, ['created_at']);
        });

        Schema::table('ticket_links', function (Blueprint $table): void {
            $this->datetimes($table, ['created_at']);
        });

        Schema::table('ticket_activities', function (Blueprint $table): void {
            $this->datetimes($table, ['occurred_at'], nullable: false);
        });
    }

    /**
     * @param  list<string>  $columns
     */
    private function datetimes(Blueprint $table, array $columns, bool $nullable = true): void
    {
        foreach ($columns as $column) {
            $table->dateTime($column)->nullable($nullable)->change();
        }
    }
};
