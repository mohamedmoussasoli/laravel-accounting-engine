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

        Schema::create("{$prefix}assets", function (Blueprint $table) use ($prefix): void {
            $table->id();
            $table->foreignId('entity_id')->constrained("{$prefix}entities");
            $table->string('number', 100);
            $table->string('name', 191);
            $table->string('category', 100)->nullable();
            $table->foreignId('account_id')->constrained("{$prefix}accounts");
            $table->foreignId('depreciation_account_id')->constrained("{$prefix}accounts");
            $table->foreignId('expense_account_id')->constrained("{$prefix}accounts");
            $table->string('method', 20);
            $table->string('spread', 20);
            $table->unsignedBigInteger('life')->nullable();
            $table->string('percent', 30)->nullable();
            $table->unsignedBigInteger('residual');
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->json('dimensions');
            $table->unsignedInteger('movement_count');
            $table->date('disposed_on')->nullable();
            $table->string('reference', 191)->nullable();
            $table->text('memo')->nullable();
            $table->string('source_type', 191)->nullable();
            $table->string('source_id', 64)->nullable();
            $table->string('idempotency_key', 191)->nullable();
            $table->string('fingerprint', 64)->nullable();
            $table->timestamps();

            $table->unique(['entity_id', 'number']);
            $table->unique(['entity_id', 'idempotency_key']);
            $table->index(['source_type', 'source_id']);
        });

        Schema::create("{$prefix}asset_movements", function (Blueprint $table) use ($prefix): void {
            $table->id();
            $table->foreignId('asset_id')->constrained("{$prefix}assets");
            $table->unsignedInteger('number');
            $table->string('kind', 20);
            $table->date('happened_on');
            // What the asset account got, in the currency of its line.
            $table->string('currency', 10);
            $table->bigInteger('amount');
            // The rest is in the base currency.
            $table->bigInteger('cost');
            $table->bigInteger('depreciation');
            $table->bigInteger('surplus');
            $table->bigInteger('units');
            $table->foreignId('entry_id')->nullable()->constrained("{$prefix}journal_entries");
            $table->date('undone_on')->nullable();
            $table->timestamps();

            $table->unique(['asset_id', 'number']);
        });

        Schema::create("{$prefix}loans", function (Blueprint $table) use ($prefix): void {
            $table->id();
            $table->foreignId('entity_id')->constrained("{$prefix}entities");
            $table->string('number', 100);
            $table->string('name', 191);
            $table->string('kind', 20);
            $table->foreignId('account_id')->constrained("{$prefix}accounts");
            $table->foreignId('accrued_account_id')->constrained("{$prefix}accounts");
            $table->foreignId('interest_account_id')->constrained("{$prefix}accounts");
            $table->string('currency', 10);
            $table->unsignedBigInteger('amount');
            $table->string('method', 20);
            $table->string('percent', 30)->nullable();
            $table->unsignedSmallInteger('every');
            $table->json('dimensions');
            $table->unsignedInteger('movement_count');
            $table->date('settled_on')->nullable();
            $table->timestamps();

            $table->unique(['entity_id', 'name']);
            $table->unique(['entity_id', 'number']);
        });

        Schema::create("{$prefix}loan_installments", function (Blueprint $table) use ($prefix): void {
            $table->id();
            $table->foreignId('loan_id')->constrained("{$prefix}loans");
            $table->date('starts_on');
            $table->date('due_on');
            $table->unsignedBigInteger('principal');
            $table->unsignedBigInteger('interest');
            $table->unsignedBigInteger('carried');
            // The movements that planned it, and that replaced it.
            $table->unsignedInteger('planned_by');
            $table->unsignedInteger('replaced_by')->nullable();

            $table->index(['loan_id', 'replaced_by', 'due_on']);
        });

        Schema::create("{$prefix}loan_movements", function (Blueprint $table) use ($prefix): void {
            $table->id();
            $table->foreignId('entity_id')->constrained("{$prefix}entities");
            $table->foreignId('loan_id')->constrained("{$prefix}loans");
            $table->unsignedInteger('number');
            $table->string('kind', 20);
            $table->date('happened_on');
            $table->bigInteger('principal');
            $table->bigInteger('base_principal');
            $table->bigInteger('accrued');
            $table->bigInteger('base_accrued');
            $table->bigInteger('interest');
            // What the terms were before, for a movement that changed them.
            $table->json('former_terms')->nullable();
            $table->string('reference', 191)->nullable();
            $table->text('memo')->nullable();
            $table->string('source_type', 191)->nullable();
            $table->string('source_id', 64)->nullable();
            $table->string('idempotency_key', 191)->nullable();
            $table->string('fingerprint', 64)->nullable();
            $table->foreignId('entry_id')->nullable()->constrained("{$prefix}journal_entries");
            $table->date('undone_on')->nullable();
            $table->timestamps();

            $table->unique(['loan_id', 'number']);
            $table->unique(['entity_id', 'idempotency_key']);
        });
    }

    public function down(): void
    {
        foreach (['loan_movements', 'loan_installments', 'loans', 'asset_movements', 'assets'] as $table) {
            Schema::dropIfExists(config('accounting.table_prefix').$table);
        }
    }
};
