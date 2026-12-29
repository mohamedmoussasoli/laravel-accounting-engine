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

        Schema::create("{$prefix}group_members", function (Blueprint $table) use ($prefix): void {
            $table->id();
            $table->foreignId('parent_id')->constrained("{$prefix}entities");
            $table->foreignId('entity_id')->constrained("{$prefix}entities");
            $table->string('percent', 30);
            // Without it, the member only holds eliminations.
            $table->date('acquired_on')->nullable();
            $table->unsignedBigInteger('cost');
            $table->json('accounts');
            $table->timestamps();

            $table->unique(['parent_id', 'entity_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(config('accounting.table_prefix').'group_members');
    }
};
