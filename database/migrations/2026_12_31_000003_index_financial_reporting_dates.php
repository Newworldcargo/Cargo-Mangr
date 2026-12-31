<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    private const DATES = [
        'shipment_payment_receipts' => ['created_at'],
        'refund_requests' => ['refunded_at'],
        'transxns' => ['created_at', 'refunded_at'],
        'operator_entries' => ['created_at'],
    ];

    public function up(): void
    {
        foreach (self::DATES as $table => $columns) {
            Schema::table($table, function (Blueprint $schema) use ($table, $columns) {
                foreach ($columns as $column) {
                    $schema->index($column, "finance_{$table}_{$column}");
                }
            });
        }
    }

    public function down(): void
    {
        foreach (self::DATES as $table => $columns) {
            Schema::table($table, function (Blueprint $schema) use ($table, $columns) {
                foreach ($columns as $column) {
                    $schema->dropIndex("finance_{$table}_{$column}");
                }
            });
        }
    }
};
