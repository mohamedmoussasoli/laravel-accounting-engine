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

        Schema::create("{$prefix}approval_rules", function (Blueprint $table) use ($prefix): void {
            $table->id();
            $table->foreignId('entity_id')->constrained("{$prefix}entities");
            $table->foreignId('journal_id')->nullable()->constrained("{$prefix}journals");
            $table->unsignedBigInteger('above');
            $table->timestamps();

            $table->unique(['entity_id', 'journal_id']);
        });

        Schema::create("{$prefix}approvers", function (Blueprint $table) use ($prefix): void {
            $table->id();
            $table->foreignId('entity_id')->constrained("{$prefix}entities");
            $table->string('actor_id', 64);
            $table->unsignedBigInteger('up_to')->nullable();
            $table->timestamps();

            $table->unique(['entity_id', 'actor_id']);
        });

        Schema::create("{$prefix}budgets", function (Blueprint $table) use ($prefix): void {
            $table->id();
            $table->foreignId('entity_id')->constrained("{$prefix}entities");
            $table->foreignId('fiscal_year_id')->constrained("{$prefix}fiscal_years");
            $table->string('name', 191);
            $table->string('control', 20);
            $table->string('scope', 20);
            $table->timestamps();

            $table->unique(['fiscal_year_id', 'name']);
        });

        Schema::create("{$prefix}budget_lines", function (Blueprint $table) use ($prefix): void {
            $table->id();
            $table->foreignId('budget_id')->constrained("{$prefix}budgets");
            $table->foreignId('account_id')->constrained("{$prefix}accounts");
            $table->foreignId('value_id')->nullable()->constrained("{$prefix}dimension_values");
            $table->foreignId('period_id')->constrained("{$prefix}periods");
            $table->unsignedBigInteger('amount');

            $table->unique(['budget_id', 'account_id', 'value_id', 'period_id']);
        });
    }

    public function down(): void
    {
        foreach (['budget_lines', 'budgets', 'approvers', 'approval_rules'] as $table) {
            Schema::dropIfExists(config('accounting.table_prefix').$table);
        }
    }
};
