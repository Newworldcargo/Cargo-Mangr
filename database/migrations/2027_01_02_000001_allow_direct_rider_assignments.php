<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};

return new class extends Migration {
    public function up(): void
    {
        $this->changeDriver(true);
    }

    public function down(): void
    {
        if (DB::table('mobile_assignments')->whereNull('driver_id')->orWhereNull('driver_grant')->exists()) {
            throw new RuntimeException('Retain the nullable driver columns while rider records exist.');
        }
        $this->changeDriver(false);
    }

    private function changeDriver(bool $nullable): void
    {
        Schema::table('mobile_assignments', function (Blueprint $table) use ($nullable) {
            $table->unsignedBigInteger('driver_id')->nullable($nullable)->change();
            $table->unsignedBigInteger('driver_grant')->nullable($nullable)->change();
        });
    }
};
