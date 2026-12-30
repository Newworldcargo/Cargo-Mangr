<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!app()->environment('staging', 'testing')) return;
        foreach (['mobile_dispatch_events','mobile_availability'] as $name) {
            Schema::table($name, fn (Blueprint $t) => $t->timestamp('relayed_at')->nullable()->index());
        }
    }

    public function down(): void
    {
        if (!app()->environment('staging', 'testing')) return;
        foreach (['mobile_dispatch_events','mobile_availability'] as $name) {
            Schema::table($name, function (Blueprint $t) {
                $t->dropIndex(['relayed_at']);
                $t->dropColumn('relayed_at');
            });
        }
    }
};
