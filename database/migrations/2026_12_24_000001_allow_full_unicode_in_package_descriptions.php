<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

class AllowFullUnicodeInPackageDescriptions extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        DB::statement('ALTER TABLE package_shipment MODIFY description TEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NULL');
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        $wouldLoseText = DB::table('package_shipment')->whereRaw(
            'BINARY description <> BINARY CONVERT(CONVERT(description USING utf8) USING utf8mb4)'
        )->exists();
        if ($wouldLoseText) {
            throw new RuntimeException('Package descriptions contain characters that require utf8mb4.');
        }

        DB::statement('ALTER TABLE package_shipment MODIFY description TEXT CHARACTER SET utf8 COLLATE utf8_general_ci NULL');
    }
}
