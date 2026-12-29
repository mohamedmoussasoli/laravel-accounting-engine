<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $prefix = config('accounting.table_prefix');

        Schema::create("{$prefix}recurring_entries", function (Blueprint $table) use ($prefix): void {
            $table->id();
            $table->foreignId('entity_id')->constrained("{$prefix}entities");
            $table->string('name', 191);
            $table->string('journal', 20);
            $table->text('memo')->nullable();
            $table->string('rate_type', 50)->nullable();
            $table->boolean('allow_control_accounts');
            $table->json('lines');
            $table->string('frequency', 20);
            $table->unsignedSmallInteger('every');
            $table->boolean('as_draft');
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->unsignedInteger('passed');
            $table->date('next_on')->nullable();
            $table->boolean('is_paused');
            $table->string('planned_by', 64)->nullable();
            $table->timestamps();

            $table->unique(['entity_id', 'name']);
            $table->index(['entity_id', 'next_on']);
        });

        Schema::create("{$prefix}deferrals", function (Blueprint $table) use ($prefix): void {
            $table->id();
            $table->foreignId('entity_id')->constrained("{$prefix}entities");
            $table->string('name', 191);
            $table->string('kind', 20);
            $table->string('spread', 20);
            $table->foreignId('account_id')->constrained("{$prefix}accounts");
            $table->foreignId('holding_account_id')->constrained("{$prefix}accounts");
            $table->string('currency', 10);
            $table->unsignedBigInteger('amount');
            $table->unsignedBigInteger('base_amount')->nullable();
            $table->json('dimensions');
            $table->date('starts_on');
            $table->date('ends_on');
            $table->boolean('is_stopped');
            $table->string('planned_by', 64)->nullable();
            $table->timestamps();

            $table->unique(['entity_id', 'name']);
        });

        Schema::create("{$prefix}deferral_parts", function (Blueprint $table) use ($prefix): void {
            $table->id();
            $table->foreignId('deferral_id')->constrained("{$prefix}deferrals");
            $table->unsignedSmallInteger('number');
            $table->date('falls_on');
            $table->unsignedBigInteger('amount');
            $table->unsignedBigInteger('base_amount')->nullable();
            // A draft that is deleted leaves the part to be posted again.
            $table->foreignId('entry_id')->nullable()->constrained("{$prefix}journal_entries")->nullOnDelete();

            $table->unique(['deferral_id', 'number']);
            $table->index('falls_on');
        });

        Schema::create("{$prefix}allocations", function (Blueprint $table) use ($prefix): void {
            $table->id();
            $table->foreignId('entity_id')->constrained("{$prefix}entities");
            $table->string('name', 191);
            $table->foreignId('dimension_id')->constrained("{$prefix}dimensions");
            $table->foreignId('from_value_id')->nullable()->constrained("{$prefix}dimension_values");
            $table->string('planned_by', 64)->nullable();
            $table->timestamps();

            $table->unique(['entity_id', 'name']);
        });

        Schema::create("{$prefix}allocation_accounts", function (Blueprint $table) use ($prefix): void {
            $table->id();
            $table->foreignId('allocation_id')->constrained("{$prefix}allocations");
            $table->foreignId('account_id')->constrained("{$prefix}accounts");

            $table->unique(['allocation_id', 'account_id']);
        });

        Schema::create("{$prefix}allocation_targets", function (Blueprint $table) use ($prefix): void {
            $table->id();
            $table->foreignId('allocation_id')->constrained("{$prefix}allocations");
            $table->foreignId('value_id')->constrained("{$prefix}dimension_values");
            $table->string('ratio', 50);

            $table->unique(['allocation_id', 'value_id']);
        });
    }

    public function down(): void
    {
        foreach (['allocation_targets', 'allocation_accounts', 'allocations', 'deferral_parts', 'deferrals', 'recurring_entries'] as $table) {
            Schema::dropIfExists(config('accounting.table_prefix').$table);
        }
    }
};
