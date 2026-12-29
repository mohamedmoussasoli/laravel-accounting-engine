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

        Schema::create("{$prefix}currencies", function (Blueprint $table): void {
            $table->string('code', 10)->primary();
            $table->unsignedTinyInteger('minor_units');
            $table->timestamp('created_at')->nullable();
        });

        Schema::create("{$prefix}entities", function (Blueprint $table): void {
            $table->id();
            $table->string('code', 50)->unique();
            $table->string('name');
            $table->string('base_currency', 10);
            $table->string('owner_type')->nullable();
            $table->string('owner_id', 64)->nullable();
            $table->timestamps();

            $table->unique(['owner_type', 'owner_id']);
        });

        Schema::create("{$prefix}number_sequences", function (Blueprint $table) use ($prefix): void {
            $table->id();
            $table->foreignId('entity_id')->constrained("{$prefix}entities");
            $table->string('key', 100);
            $table->unsignedBigInteger('value')->default(0);

            $table->unique(['entity_id', 'key']);
        });

        Schema::create("{$prefix}feature_settings", function (Blueprint $table) use ($prefix): void {
            $table->id();
            $table->foreignId('entity_id')->constrained("{$prefix}entities");
            $table->string('feature', 100);
            $table->boolean('enabled');
            $table->timestamps();

            $table->unique(['entity_id', 'feature']);
        });

        Schema::create("{$prefix}exchange_rates", function (Blueprint $table): void {
            $table->id();
            // 0 means shared by all entities, so there is no foreign key.
            $table->unsignedBigInteger('entity_id')->default(0);
            $table->string('from_currency', 10);
            $table->string('to_currency', 10);
            $table->string('type', 30);
            $table->date('effective_on');
            $table->string('rate', 50);
            $table->string('source', 100);
            $table->timestamps();

            $table->unique(['entity_id', 'from_currency', 'to_currency', 'type', 'effective_on'], 'accounting_exchange_rate_unique');
        });

        Schema::create("{$prefix}audit_events", function (Blueprint $table) use ($prefix): void {
            $table->id();
            $table->foreignId('entity_id')->nullable()->constrained("{$prefix}entities");
            $table->string('event', 100);
            $table->string('subject_type');
            $table->string('subject_id', 64);
            $table->string('actor_id', 64)->nullable();
            $table->json('payload');
            $table->timestamp('created_at')->nullable();

            $table->index(['subject_type', 'subject_id']);
        });
    }

    public function down(): void
    {
        foreach (['audit_events', 'exchange_rates', 'feature_settings', 'number_sequences', 'entities', 'currencies'] as $table) {
            Schema::dropIfExists(config('accounting.table_prefix').$table);
        }
    }
};
