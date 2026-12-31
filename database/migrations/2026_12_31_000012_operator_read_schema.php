<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // Preview-only migrations were recorded without running on production.
        if (!Schema::hasTable('mobile_availability')) {
            Schema::create('mobile_availability', function (Blueprint $t) {
                $t->unsignedBigInteger('grant_id')->primary();
                $t->boolean('available');
                $t->unsignedInteger('revision');
                $t->timestamp('updated_at');
            });
        }
        if (!Schema::hasTable('mobile_assignments')) {
            Schema::create('mobile_assignments', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('shipment_id')->index();
                $t->unsignedBigInteger('active_shipment')->nullable()->unique();
                $t->unsignedBigInteger('branch_id');
                $t->unsignedBigInteger('driver_id');
                $t->unsignedBigInteger('client_id');
                $t->unsignedBigInteger('customer_id');
                $t->unsignedBigInteger('agent_grant')->index();
                $t->unsignedBigInteger('driver_grant')->index();
                $t->unsignedBigInteger('dispatch_id');
                $t->unsignedBigInteger('shipment_revision');
                $t->unsignedInteger('position');
                $t->string('state', 32);
                $t->unsignedInteger('revision')->default(1);
                $t->timestamp('expires_at')->nullable();
                $t->timestamps();
            });
        }
        if (!Schema::hasTable('mobile_dispatch_events')) {
            Schema::create('mobile_dispatch_events', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('assignment_id');
                $t->unsignedInteger('revision');
                $t->unique(['assignment_id', 'revision']);
                $t->string('actor', 16);
                $t->unsignedBigInteger('user_id')->nullable();
                $t->string('action', 32);
                $t->string('state', 32);
                $t->uuid('receipt')->unique();
                $t->timestamp('created_at');
            });
        }
        if (!Schema::hasTable('mobile_activity_reads')) {
            Schema::create('mobile_activity_reads', function (Blueprint $t) {
                $t->unsignedBigInteger('grant_id');
                $t->unsignedBigInteger('event_id');
                $t->timestamp('read_at');
                $t->primary(['grant_id', 'event_id']);
            });
        }
        foreach (['mobile_availability', 'mobile_dispatch_events'] as $name) {
            if (!Schema::hasColumn($name, 'relayed_at')) {
                Schema::table($name, fn (Blueprint $t) => $t->timestamp('relayed_at')->nullable()->index());
            }
        }
    }

    public function down(): void
    {
        // Tables may belong to a prior rollout and carry custody records. Disable reads for rollback.
    }
};
