<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(config('orders.database.tables.orders', 'orders'), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('order_number')->unique();
            $table->string('invoice_number')->nullable()->unique();
            $table->string('intake_source')->nullable();
            $table->string('intake_id')->nullable();
            $table->string('status', 50)->default('created')->index();

            $table->nullableUuidMorphs('customer');

            $table->nullableUuidMorphs('owner');
            $table->string('owner_scope', 64)->default('global');

            $table->unsignedBigInteger('subtotal')->default(0);
            $table->unsignedBigInteger('discount_total')->default(0);
            $table->unsignedBigInteger('shipping_total')->default(0);
            $table->unsignedBigInteger('fee_total')->default(0);
            $table->unsignedBigInteger('tax_total')->default(0);
            $table->unsignedBigInteger('grand_total')->default(0);
            $table->unsignedBigInteger('paid_total')->default(0);
            $table->unsignedBigInteger('refunded_total')->default(0);
            $table->unsignedBigInteger('pending_refunded_total')->default(0);
            $table->string('currency', 3)->default('MYR');

            $table->text('notes')->nullable();
            $table->text('internal_notes')->nullable();

            $table->jsonb('metadata')->nullable();

            $table->timestampTz('paid_at')->nullable()->index();
            $table->timestampTz('commission_attributed_at')->nullable();
            $table->timestampTz('shipped_at')->nullable();
            $table->timestampTz('delivered_at')->nullable();
            $table->timestampTz('canceled_at')->nullable();
            $table->timestampTz('payment_failed_at')->nullable();
            $table->timestampTz('held_at')->nullable();
            $table->timestampTz('flagged_at')->nullable();
            $table->timestampTz('returned_at')->nullable();
            $table->timestampTz('refunded_at')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->string('cancellation_reason')->nullable();

            $table->timestampsTz();

            $table->index(['status', 'created_at']);
            $table->index(['customer_type', 'customer_id', 'status']);
            $table->unique(
                ['owner_scope', 'intake_source', 'intake_id'],
                $table->getTable() . '_intake_non_null_unique',
            );
        });
    }
};
