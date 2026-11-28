<?php

declare(strict_types=1);

use Haztakki\Recordings\Recordings;
use Haztakki\Recordings\Tenancy\Tenancy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Schema;

/**
 * recordable_type and recordable_id are written by hand rather than with
 * morphs(), because the unique index below already covers what its plain
 * index would.
 */
return new class extends Migration
{
    public function up(): void
    {
        $tenancy = App::make(Tenancy::class);

        Schema::create(Recordings::recordingsTable(), function (Blueprint $table) use ($tenancy): void {
            $table->id();
            $table->uuid('uuid')->unique();

            if ($tenancy->isEnabled()) {
                $table->foreignIdFor($tenancy->modelClass(), $tenancy->column())->constrained()->restrictOnDelete();
            }

            $table->foreignIdFor(Recordings::userModel(), 'creator_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('parent_id')->nullable()->constrained(Recordings::recordingsTable())->restrictOnDelete();
            $table->foreignId('root_id')->nullable()->constrained(Recordings::recordingsTable())->restrictOnDelete();
            $table->foreignId('archived_root_id')->nullable()->constrained(Recordings::recordingsTable())->restrictOnDelete();
            $table->string('recordable_type');
            $table->unsignedBigInteger('recordable_id');
            $table->string('status');
            $table->timestamp('archived_at')->nullable();
            $table->timestamp('discarded_at')->nullable();
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();

            $table->unique([
                'recordable_type',
                'recordable_id',
            ]);

            $table->index([
                'parent_id',
                'position',
            ]);

            $table->index([
                'status',
                'discarded_at',
            ]);

            $table->index('root_id');

            $table->index('archived_root_id');

            $table->index('creator_id');

            $table->index([
                'recordable_type',
                'status',
                'id',
            ]);

            if ($tenancy->isEnabled()) {
                $table->index([
                    $tenancy->column(),
                    'status',
                ]);

                $table->index([
                    $tenancy->column(),
                    'parent_id',
                    'position',
                ]);
            }
        });
    }
};
