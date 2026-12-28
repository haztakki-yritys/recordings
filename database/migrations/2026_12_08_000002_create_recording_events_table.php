<?php

declare(strict_types=1);

use Haztakki\Recordings\Identifiers\ColumnIdentifier;
use Haztakki\Recordings\Recordings;
use Haztakki\Recordings\Tenancy\Tenancy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $tenancy = App::make(Tenancy::class);
        $identifier = Recordings::identifier();

        Schema::create(Recordings::recordingEventsTable(), function (Blueprint $table) use ($tenancy, $identifier): void {
            $table->id();

            if ($identifier instanceof ColumnIdentifier) {
                $identifier->defineColumn($table);
            }

            if ($tenancy->isEnabled()) {
                $table->foreignIdFor($tenancy->modelClass(), $tenancy->column())->constrained()->restrictOnDelete();
            }

            $table->foreignIdFor(Recordings::userModel(), 'creator_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('recording_id')->constrained(Recordings::recordingsTable())->restrictOnDelete();

            $table->string('action');
            $table->unsignedBigInteger('previous_recordable_id')->nullable();
            $table->unsignedBigInteger('recordable_id');
            $table->json('payload')->nullable();

            $table->timestamp('created_at')->nullable();

            $table->index([
                'recording_id',
                'action',
                'id',
            ]);

            $table->index('creator_id');

            if ($tenancy->isEnabled()) {
                $table->index($tenancy->column());
            }
        });
    }
};
