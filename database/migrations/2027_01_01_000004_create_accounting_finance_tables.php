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

        Schema::create("{$prefix}open_items", function (Blueprint $table) use ($prefix): void {
            $table->id();
            $table->foreignId('entity_id')->constrained("{$prefix}entities");
            $table->foreignId('line_id')->unique()->constrained("{$prefix}journal_lines");
            $table->foreignId('account_id')->constrained("{$prefix}accounts");
            $table->string('party_type');
            $table->string('party_id', 64);
            $table->string('side', 10);
            $table->string('currency', 10);
            $table->unsignedBigInteger('amount');
            $table->unsignedBigInteger('base_amount');
            $table->unsignedBigInteger('open_amount');
            $table->unsignedBigInteger('open_base');
            $table->date('posted_on');
            $table->date('due_on');
            $table->string('reference', 191)->nullable();

            $table->index(['entity_id', 'party_type', 'party_id'], 'accounting_open_item_party_index');
            $table->index('account_id');
        });

        Schema::create("{$prefix}settlements", function (Blueprint $table) use ($prefix): void {
            $table->id();
            $table->foreignId('entity_id')->constrained("{$prefix}entities");
            $table->foreignId('debit_item_id')->constrained("{$prefix}open_items");
            $table->foreignId('credit_item_id')->constrained("{$prefix}open_items");
            $table->unsignedBigInteger('amount');
            $table->unsignedBigInteger('debit_base');
            $table->unsignedBigInteger('credit_base');
            $table->date('settled_on');
            $table->date('undone_on')->nullable();
            $table->foreignId('exchange_entry_id')->nullable()->constrained("{$prefix}journal_entries");
            $table->foreignId('transfer_entry_id')->nullable()->constrained("{$prefix}journal_entries");
            $table->string('created_by', 64)->nullable();
            $table->timestamps();

            $table->index('entity_id');
            $table->index('debit_item_id');
            $table->index('credit_item_id');
            $table->index('exchange_entry_id');
            $table->index('transfer_entry_id');
        });

        Schema::create("{$prefix}payments", function (Blueprint $table) use ($prefix): void {
            $table->id();
            $table->foreignId('entity_id')->constrained("{$prefix}entities");
            $table->string('kind', 20);
            $table->string('number', 100);
            $table->string('party_type');
            $table->string('party_id', 64);
            $table->foreignId('account_id')->constrained("{$prefix}accounts");
            $table->date('paid_on');
            $table->string('currency', 10);
            $table->unsignedBigInteger('amount');
            $table->unsignedBigInteger('settled_amount');
            $table->string('reference', 191)->nullable();
            $table->text('memo')->nullable();
            $table->string('source_type')->nullable();
            $table->string('source_id', 64)->nullable();
            $table->string('idempotency_key', 191)->nullable();
            $table->char('fingerprint', 64)->nullable();
            $table->foreignId('entry_id')->nullable()->constrained("{$prefix}journal_entries");
            $table->date('voided_on')->nullable();
            $table->timestamps();

            $table->unique(['entity_id', 'number']);
            $table->unique(['entity_id', 'idempotency_key']);
            $table->index(['party_type', 'party_id']);
            $table->index(['source_type', 'source_id']);
        });
    }

    public function down(): void
    {
        foreach (['payments', 'settlements', 'open_items'] as $table) {
            Schema::dropIfExists(config('accounting.table_prefix').$table);
        }
    }
};
