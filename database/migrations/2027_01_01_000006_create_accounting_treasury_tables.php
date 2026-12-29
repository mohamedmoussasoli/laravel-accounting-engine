<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const array TABLES = [
        'reconciled_lines', 'bank_statement_lines', 'reconciliations', 'bank_statements',
        'custody_settlements', 'custodies', 'cheque_events', 'cheques', 'transfers', 'money_accounts',
    ];

    public function up(): void
    {
        $prefix = config('accounting.table_prefix');

        Schema::create("{$prefix}money_accounts", function (Blueprint $table) use ($prefix): void {
            $table->id();
            $table->foreignId('entity_id')->constrained("{$prefix}entities");
            $table->foreignId('account_id')->unique()->constrained("{$prefix}accounts");
            $table->string('kind', 20);
            $table->string('currency', 10);
            $table->string('bank', 191)->nullable();
            $table->string('number', 64)->nullable();
            $table->unsignedBigInteger('overdraft')->nullable();
            $table->timestamps();
        });

        Schema::create("{$prefix}transfers", function (Blueprint $table) use ($prefix): void {
            $table->id();
            $table->foreignId('entity_id')->constrained("{$prefix}entities");
            $table->string('number', 100);
            $table->foreignId('from_id')->constrained("{$prefix}money_accounts");
            $table->foreignId('to_id')->constrained("{$prefix}money_accounts");
            $table->unsignedBigInteger('amount');
            $table->unsignedBigInteger('base_amount');
            $table->unsignedBigInteger('fee');
            $table->unsignedBigInteger('received')->nullable();
            $table->date('sent_on');
            $table->date('arrived_on')->nullable();
            $this->describe($table, $prefix);
            $table->foreignId('arrival_entry_id')->nullable()->constrained("{$prefix}journal_entries");
        });

        Schema::create("{$prefix}cheques", function (Blueprint $table) use ($prefix): void {
            $table->id();
            $table->foreignId('entity_id')->constrained("{$prefix}entities");
            $table->string('direction', 10);
            $table->string('status', 20);
            $table->string('number', 64);
            $table->string('bank', 191)->nullable();
            $table->date('due_on');
            $table->unsignedBigInteger('base_amount');
            $table->foreignId('payment_id')->unique()->constrained("{$prefix}payments");
            $table->foreignId('endorsement_id')->nullable()->constrained("{$prefix}payments");
            $table->foreignId('money_account_id')->nullable()->constrained("{$prefix}money_accounts");
            $table->foreignId('paid_entry_id')->nullable()->constrained("{$prefix}journal_entries");
            $table->date('changed_on');
            $table->char('live_key', 64)->nullable();
            $table->timestamps();

            $table->unique(['entity_id', 'live_key']);
            $table->index(['entity_id', 'status', 'due_on']);
            $table->index('endorsement_id');
        });

        Schema::create("{$prefix}cheque_events", function (Blueprint $table) use ($prefix): void {
            $table->id();
            $table->foreignId('cheque_id')->constrained("{$prefix}cheques");
            $table->string('status', 20);
            $table->date('happened_on');
            $table->foreignId('entry_id')->nullable()->constrained("{$prefix}journal_entries");
            $table->string('created_by', 64)->nullable();
            $table->timestamps();

            $table->index('cheque_id');
        });

        Schema::create("{$prefix}custodies", function (Blueprint $table) use ($prefix): void {
            $table->id();
            $table->foreignId('entity_id')->constrained("{$prefix}entities");
            $table->string('number', 100);
            $table->string('party_type');
            $table->string('party_id', 64);
            $table->foreignId('money_account_id')->constrained("{$prefix}money_accounts");
            $table->unsignedBigInteger('amount');
            $table->date('given_on');
            $table->date('due_on');
            $this->describe($table, $prefix);

            $table->index(['party_type', 'party_id']);
        });

        Schema::create("{$prefix}custody_settlements", function (Blueprint $table) use ($prefix): void {
            $table->id();
            $table->foreignId('entity_id')->constrained("{$prefix}entities");
            $table->foreignId('custody_id')->constrained("{$prefix}custodies");
            $table->string('number', 100);
            $table->date('settled_on');
            $table->unsignedBigInteger('spent');
            $table->unsignedBigInteger('returned');
            $table->unsignedBigInteger('reimbursed');
            $this->describe($table, $prefix);

            $table->index('custody_id');
        });

        Schema::create("{$prefix}bank_statements", function (Blueprint $table) use ($prefix): void {
            $table->id();
            $table->foreignId('entity_id')->constrained("{$prefix}entities");
            $table->foreignId('money_account_id')->constrained("{$prefix}money_accounts");
            $table->string('reference', 191)->nullable();
            $table->date('starts_on');
            $table->date('ends_on');
            $table->bigInteger('opening_balance');
            $table->bigInteger('closing_balance');
            $table->date('completed_on')->nullable();
            $table->timestamps();

            $table->unique(['money_account_id', 'ends_on']);
        });

        Schema::create("{$prefix}reconciliations", function (Blueprint $table) use ($prefix): void {
            $table->id();
            $table->foreignId('statement_id')->constrained("{$prefix}bank_statements");
            $table->string('kind', 20);
            $table->string('created_by', 64)->nullable();
            $table->timestamps();

            $table->index('statement_id');
        });

        Schema::create("{$prefix}bank_statement_lines", function (Blueprint $table) use ($prefix): void {
            $table->id();
            $table->foreignId('statement_id')->constrained("{$prefix}bank_statements");
            $table->unsignedInteger('position');
            $table->date('booked_on');
            $table->bigInteger('amount');
            $table->text('description')->nullable();
            $table->string('reference', 191)->nullable();
            $table->foreignId('reconciliation_id')->nullable()->constrained("{$prefix}reconciliations");

            $table->unique(['statement_id', 'position']);
            $table->index('reconciliation_id');
        });

        Schema::create("{$prefix}reconciled_lines", function (Blueprint $table) use ($prefix): void {
            $table->id();
            $table->foreignId('reconciliation_id')->constrained("{$prefix}reconciliations");
            $table->foreignId('line_id')->unique()->constrained("{$prefix}journal_lines");

            $table->index('reconciliation_id');
        });
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            Schema::dropIfExists(config('accounting.table_prefix').$table);
        }
    }

    /**
     * What every numbered operation carries.
     */
    private function describe(Blueprint $table, string $prefix): void
    {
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
        $table->index(['source_type', 'source_id']);
    }
};
