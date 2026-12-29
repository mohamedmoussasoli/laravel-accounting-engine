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

        Schema::create("{$prefix}taxes", function (Blueprint $table) use ($prefix): void {
            $table->id();
            $table->foreignId('entity_id')->constrained("{$prefix}entities");
            $table->string('code', 50);
            $table->text('name');
            $table->boolean('is_withheld');
            $table->boolean('is_included_in_base');
            $table->string('sales_role', 100)->nullable();
            $table->string('purchase_role', 100)->nullable();
            $table->boolean('is_active');
            $table->timestamps();

            $table->unique(['entity_id', 'code']);
        });

        Schema::create("{$prefix}tax_rates", function (Blueprint $table) use ($prefix): void {
            $table->id();
            $table->foreignId('tax_id')->constrained("{$prefix}taxes");
            $table->date('effective_on');
            $table->string('percent', 40);
            $table->timestamps();

            $table->unique(['tax_id', 'effective_on']);
        });

        Schema::create("{$prefix}documents", function (Blueprint $table) use ($prefix): void {
            $table->id();
            $table->foreignId('entity_id')->constrained("{$prefix}entities");
            $table->string('kind', 20);
            $table->string('number', 100);
            $table->string('party_type');
            $table->string('party_id', 64);
            $table->date('issued_on');
            $table->date('due_on');
            $table->string('currency', 10);
            $table->string('exchange_rate', 60);
            $table->boolean('prices_include_tax');
            $table->unsignedBigInteger('net');
            $table->unsignedBigInteger('tax');
            $table->unsignedBigInteger('total');
            $table->unsignedBigInteger('credited')->default(0);
            $table->foreignId('original_id')->nullable()->constrained("{$prefix}documents");
            $table->string('reference', 191)->nullable();
            $table->char('reference_key', 64)->nullable();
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
            $table->unique(['entity_id', 'reference_key']);
            $table->index(['entity_id', 'issued_on']);
            $table->index(['party_type', 'party_id']);
            $table->index(['source_type', 'source_id']);
            $table->index('original_id');
        });

        Schema::create("{$prefix}document_lines", function (Blueprint $table) use ($prefix): void {
            $table->id();
            $table->foreignId('document_id')->constrained("{$prefix}documents");
            $table->unsignedSmallInteger('position');
            $table->foreignId('account_id')->constrained("{$prefix}accounts");
            $table->text('description');
            $table->string('quantity', 40);
            $table->string('unit_price', 40);
            $table->unsignedBigInteger('discount');
            $table->unsignedBigInteger('net');
            $table->unsignedBigInteger('tax');

            $table->unique(['document_id', 'position']);
        });

        Schema::create("{$prefix}document_taxes", function (Blueprint $table) use ($prefix): void {
            $table->id();
            $table->foreignId('document_id')->constrained("{$prefix}documents");
            $table->foreignId('tax_id')->constrained("{$prefix}taxes");
            $table->string('percent', 40);
            $table->boolean('is_recoverable');
            $table->unsignedBigInteger('taxable');
            $table->unsignedBigInteger('amount');
            $table->unsignedBigInteger('base_taxable');
            $table->unsignedBigInteger('base_amount');

            $table->unique(['document_id', 'tax_id']);
            $table->index('tax_id');
        });

        Schema::create("{$prefix}credit_limits", function (Blueprint $table) use ($prefix): void {
            $table->id();
            $table->foreignId('entity_id')->constrained("{$prefix}entities");
            $table->string('party_type');
            $table->string('party_id', 64);
            $table->unsignedBigInteger('base_amount');
            $table->timestamps();

            $table->unique(['entity_id', 'party_type', 'party_id'], 'accounting_credit_limit_party_unique');
        });
    }

    public function down(): void
    {
        foreach (['credit_limits', 'document_taxes', 'document_lines', 'documents', 'tax_rates', 'taxes'] as $table) {
            Schema::dropIfExists(config('accounting.table_prefix').$table);
        }
    }
};
