<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $prefix = config('accounting.table_prefix');

        Schema::create("{$prefix}accounts", function (Blueprint $table) use ($prefix): void {
            $table->id();
            $table->foreignId('entity_id')->constrained("{$prefix}entities");
            $table->foreignId('parent_id')->nullable()->constrained("{$prefix}accounts");
            $table->string('code', 50);
            $table->json('name');
            $table->string('type', 20);
            $table->string('normal_side', 10);
            $table->string('currency', 10)->nullable();
            $table->boolean('is_group');
            $table->boolean('is_control');
            $table->boolean('is_monetary');
            $table->boolean('is_active');
            $table->timestamps();

            $table->unique(['entity_id', 'code']);
        });

        Schema::create("{$prefix}account_roles", function (Blueprint $table) use ($prefix): void {
            $table->id();
            $table->foreignId('entity_id')->constrained("{$prefix}entities");
            $table->string('role', 100);
            $table->foreignId('account_id')->constrained("{$prefix}accounts");
            $table->timestamps();

            $table->unique(['entity_id', 'role']);
        });

        Schema::create("{$prefix}fiscal_years", function (Blueprint $table) use ($prefix): void {
            $table->id();
            $table->foreignId('entity_id')->constrained("{$prefix}entities");
            $table->string('name', 50);
            $table->date('starts_on');
            $table->date('ends_on');
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->unique(['entity_id', 'name']);
        });

        Schema::create("{$prefix}periods", function (Blueprint $table) use ($prefix): void {
            $table->id();
            $table->foreignId('entity_id')->constrained("{$prefix}entities");
            $table->foreignId('fiscal_year_id')->constrained("{$prefix}fiscal_years");
            $table->unsignedSmallInteger('number');
            $table->date('starts_on');
            $table->date('ends_on');
            $table->boolean('is_adjusting');
            $table->string('status', 20);
            $table->timestamps();

            $table->unique(['fiscal_year_id', 'number']);
            $table->index(['entity_id', 'starts_on', 'ends_on']);
        });

        Schema::create("{$prefix}journals", function (Blueprint $table) use ($prefix): void {
            $table->id();
            $table->foreignId('entity_id')->constrained("{$prefix}entities");
            $table->string('code', 20);
            $table->json('name');
            $table->timestamps();

            $table->unique(['entity_id', 'code']);
        });

        Schema::create("{$prefix}journal_entries", function (Blueprint $table) use ($prefix): void {
            $table->id();
            $table->foreignId('entity_id')->constrained("{$prefix}entities");
            $table->foreignId('journal_id')->constrained("{$prefix}journals");
            $table->foreignId('period_id')->nullable()->constrained("{$prefix}periods");
            $table->string('number', 100)->nullable();
            $table->unsignedBigInteger('posting_order')->nullable();
            $table->string('sequence_key', 100)->nullable();
            $table->unsignedBigInteger('sequence_value')->nullable();
            $table->date('entry_date');
            $table->boolean('is_adjusting');
            $table->string('type', 20);
            $table->string('status', 20);
            $table->text('memo')->nullable();
            $table->string('base_currency', 10);
            $table->unsignedBigInteger('total');
            $table->foreignId('reversal_of_id')->nullable()->unique()->constrained("{$prefix}journal_entries");
            $table->string('source_type')->nullable();
            $table->string('source_id', 64)->nullable();
            $table->string('source_event', 100)->nullable();
            $table->string('idempotency_key', 191)->nullable();
            $table->char('fingerprint', 64)->nullable();
            $table->string('created_by', 64)->nullable();
            $table->string('submitted_by', 64)->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->string('approved_by', 64)->nullable();
            $table->string('posted_by', 64)->nullable();
            $table->timestamp('posted_at')->nullable();
            $table->timestamps();

            $table->unique(['entity_id', 'number']);
            $table->unique(['entity_id', 'posting_order']);
            $table->unique(['entity_id', 'sequence_key', 'sequence_value'], 'accounting_entry_sequence_unique');
            $table->unique(['entity_id', 'idempotency_key']);
            $table->index(['entity_id', 'entry_date']);
            $table->index('period_id');
            $table->index(['source_type', 'source_id', 'source_event'], 'accounting_entry_source_index');
        });

        Schema::create("{$prefix}journal_lines", function (Blueprint $table) use ($prefix): void {
            $table->id();
            $table->foreignId('entry_id')->constrained("{$prefix}journal_entries");
            $table->unsignedInteger('line_no');
            $table->foreignId('account_id')->constrained("{$prefix}accounts");
            $table->string('currency', 10);
            $table->unsignedBigInteger('debit');
            $table->unsignedBigInteger('credit');
            $table->unsignedBigInteger('base_debit');
            $table->unsignedBigInteger('base_credit');
            $table->string('exchange_rate', 50);
            $table->date('rate_date');
            $table->string('rate_source', 191);
            $table->string('party_type')->nullable();
            $table->string('party_id', 64)->nullable();
            $table->date('due_on')->nullable();
            $table->string('reference', 191)->nullable();
            $table->text('description')->nullable();

            $table->unique(['entry_id', 'line_no']);
            $table->index('account_id');
            $table->index(['party_type', 'party_id']);
        });

        Schema::create("{$prefix}account_balances", function (Blueprint $table) use ($prefix): void {
            $table->id();
            $table->foreignId('account_id')->constrained("{$prefix}accounts");
            $table->foreignId('period_id')->constrained("{$prefix}periods");
            $table->string('currency', 10);
            $table->unsignedBigInteger('debit');
            $table->unsignedBigInteger('credit');
            $table->unsignedBigInteger('base_debit');
            $table->unsignedBigInteger('base_credit');

            $table->unique(['account_id', 'period_id', 'currency']);
        });

        $this->addLineChecks("{$prefix}journal_lines");
    }

    public function down(): void
    {
        $tables = ['account_balances', 'journal_lines', 'journal_entries', 'journals', 'periods', 'fiscal_years', 'account_roles', 'accounts'];

        foreach ($tables as $table) {
            Schema::dropIfExists(config('accounting.table_prefix').$table);
        }
    }

    /**
     * SQLite cannot add a check to an existing table; the engine still
     * validates every line there.
     */
    private function addLineChecks(string $table): void
    {
        if (DB::getDriverName() === 'sqlite') {
            return;
        }

        $table = DB::getQueryGrammar()->wrapTable($table);

        DB::statement(<<<SQL
            ALTER TABLE {$table} ADD CONSTRAINT accounting_line_one_side CHECK (
                debit >= 0 AND credit >= 0 AND base_debit >= 0 AND base_credit >= 0
                AND ((credit = 0 AND base_credit = 0 AND (debit > 0 OR base_debit > 0))
                    OR (debit = 0 AND base_debit = 0 AND (credit > 0 OR base_credit > 0)))
            )
            SQL);
    }
};
