<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('vip_sales')) {
            Schema::create('vip_sales', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
                $table->string('level', 32);
                $table->string('source', 24)->default('manual'); // maketou, whatsapp, manual, free
                $table->unsignedSmallInteger('days')->default(30);
                $table->unsignedInteger('amount')->default(0); // FCFA
                $table->string('reference', 120)->nullable()->index();
                $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('sold_at')->index();
                $table->timestamps();

                $table->index(['sold_at', 'source']);
                $table->index(['level', 'sold_at']);
            });
        }

        // Reprise de l'historique des clés WhatsApp déjà activées avant la création du journal.
        if (Schema::hasTable('vip_requests') && DB::table('vip_sales')->count() === 0) {
            $activated = DB::table('vip_requests')
                ->where('status', 'activated')
                ->whereNotNull('activated_at')
                ->orderBy('id')
                ->get(['user_id', 'level', 'key', 'price', 'activated_at', 'activated_by']);

            $now = now();
            $rows = [];
            foreach ($activated as $req) {
                $rows[] = [
                    'user_id' => $req->user_id,
                    'level' => $req->level,
                    'source' => 'whatsapp',
                    'days' => 30,
                    'amount' => (int) ($req->price ?? 0),
                    'reference' => $req->key,
                    'recorded_by' => $req->activated_by,
                    'sold_at' => $req->activated_at,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            foreach (array_chunk($rows, 200) as $chunk) {
                DB::table('vip_sales')->insert($chunk);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('vip_sales');
    }
};
