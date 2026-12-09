<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * - Recenzii pentru TÂRG (nu doar pentru producători): reviews.producer_id devine opțional, iar author_type
 *   spune cine scrie: vizitator (a fost la târg) sau producător (a participat cu stand).
 * - Profil: descriere scurtă și poză pentru orice cont (editabile de titular; de super admin la toți).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reviews', function (Blueprint $table) {
            $table->foreignId('producer_id')->nullable()->change();
        });
        if (! Schema::hasColumn('reviews', 'author_type')) {
            Schema::table('reviews', function (Blueprint $table) {
                $table->string('author_type', 20)->default('visitor')->after('user_id')->index();
            });
        }
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'bio')) {
                $table->text('bio')->nullable();
            }
            if (! Schema::hasColumn('users', 'avatar_path')) {
                $table->string('avatar_path')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('reviews', function (Blueprint $table) {
            $table->dropColumn('author_type');
        });
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['bio', 'avatar_path']);
        });
    }
};
