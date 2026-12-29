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

        Schema::create("{$prefix}dimensions", function (Blueprint $table) use ($prefix): void {
            $table->id();
            $table->foreignId('entity_id')->constrained("{$prefix}entities");
            $table->string('code', 50);
            $table->json('name');
            $table->timestamps();

            $table->unique(['entity_id', 'code']);
        });

        Schema::create("{$prefix}dimension_values", function (Blueprint $table) use ($prefix): void {
            $table->id();
            $table->foreignId('dimension_id')->constrained("{$prefix}dimensions");
            $table->foreignId('parent_id')->nullable()->constrained("{$prefix}dimension_values");
            $table->string('code', 50);
            $table->json('name');
            $table->boolean('is_group');
            $table->boolean('is_active');
            $table->timestamps();

            $table->unique(['dimension_id', 'code']);
        });

        Schema::create("{$prefix}account_dimensions", function (Blueprint $table) use ($prefix): void {
            $table->id();
            $table->foreignId('account_id')->constrained("{$prefix}accounts")->cascadeOnDelete();
            $table->foreignId('dimension_id')->constrained("{$prefix}dimensions");

            $table->unique(['account_id', 'dimension_id']);
        });

        Schema::create("{$prefix}line_dimensions", function (Blueprint $table) use ($prefix): void {
            $table->id();
            $table->foreignId('line_id')->constrained("{$prefix}journal_lines");
            $table->foreignId('dimension_id')->constrained("{$prefix}dimensions");
            $table->foreignId('value_id')->constrained("{$prefix}dimension_values");
            $table->unsignedBigInteger('amount');
            $table->unsignedBigInteger('base_amount');

            $table->unique(['line_id', 'value_id']);
            $table->index('value_id');
        });

        Schema::create("{$prefix}account_role_overrides", function (Blueprint $table) use ($prefix): void {
            $table->id();
            $table->foreignId('entity_id')->constrained("{$prefix}entities");
            $table->string('role', 100);
            $table->json('conditions');
            $table->char('conditions_key', 64);
            $table->foreignId('account_id')->constrained("{$prefix}accounts");
            $table->timestamps();

            $table->unique(['entity_id', 'role', 'conditions_key'], 'accounting_role_override_unique');
        });

        Schema::create("{$prefix}posting_rules", function (Blueprint $table) use ($prefix): void {
            $table->id();
            $table->foreignId('entity_id')->constrained("{$prefix}entities");
            $table->string('event', 100);
            // Not json: MySQL reorders its keys, and with them the lines of the entry.
            $table->text('definition');
            $table->timestamps();

            $table->unique(['entity_id', 'event']);
        });
    }

    public function down(): void
    {
        $tables = ['posting_rules', 'account_role_overrides', 'line_dimensions', 'account_dimensions', 'dimension_values', 'dimensions'];

        foreach ($tables as $table) {
            Schema::dropIfExists(config('accounting.table_prefix').$table);
        }
    }
};
