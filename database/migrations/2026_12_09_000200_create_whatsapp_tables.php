<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WhatsApp (Meta WhatsApp Cloud API): acordul pentru mesaje WhatsApp (GDPR + politica Meta),
 * starea numărului (are / nu are WhatsApp, aflată la trimitere), șabloanele aprobate în Meta,
 * campaniile și mesajele (trimise și primite).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'whatsapp_consent')) {
                $table->boolean('whatsapp_consent')->default(false);
                // null = necunoscut · valid = a primit mesaje · invalid = numărul nu are WhatsApp
                $table->string('whatsapp_status', 20)->nullable();
                $table->timestamp('whatsapp_status_at')->nullable();
            }
        });
        Schema::table('producers', function (Blueprint $table) {
            if (! Schema::hasColumn('producers', 'whatsapp_opt_in')) {
                $table->boolean('whatsapp_opt_in')->default(false);
            }
        });

        if (! Schema::hasTable('whatsapp_templates')) {
            Schema::create('whatsapp_templates', function (Blueprint $table) {
                $table->id();
                $table->string('name', 512);
                $table->string('language', 15);
                $table->string('category', 30)->nullable();
                $table->string('status', 30)->nullable();
                $table->text('body')->nullable();
                $table->unsignedTinyInteger('params_count')->default(0);
                $table->string('header_format', 20)->nullable();
                $table->timestamp('synced_at')->nullable();
                $table->timestamps();
                $table->unique(['name', 'language']);
            });
        }
        if (! Schema::hasTable('whatsapp_campaigns')) {
            Schema::create('whatsapp_campaigns', function (Blueprint $table) {
                $table->id();
                $table->string('name', 150);
                $table->string('template_name', 512);
                // {"ro": ["{name}", "sâmbătă"], "hu": ["{name}", "szombat"]} — valorile pentru {{1}}, {{2}}…
                $table->json('params')->nullable();
                $table->string('audience', 40);
                $table->foreignId('event_id')->nullable()->constrained()->nullOnDelete();
                $table->string('status', 20)->default('draft')->index();
                $table->unsignedInteger('recipients_count')->default(0);
                $table->unsignedInteger('sent_count')->default(0);
                $table->unsignedInteger('delivered_count')->default(0);
                $table->unsignedInteger('read_count')->default(0);
                $table->unsignedInteger('failed_count')->default(0);
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('started_at')->nullable();
                $table->timestamp('finished_at')->nullable();
                $table->timestamps();
            });
        }
        if (! Schema::hasTable('whatsapp_messages')) {
            Schema::create('whatsapp_messages', function (Blueprint $table) {
                $table->id();
                $table->foreignId('whatsapp_campaign_id')->nullable()->constrained()->cascadeOnDelete();
                $table->string('direction', 3)->default('out'); // out | in
                $table->string('phone', 20)->index();
                $table->string('name', 200)->nullable();
                $table->char('language', 2)->default('ro');
                $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
                $table->foreignId('producer_id')->nullable()->constrained()->nullOnDelete();
                // queued | sent | delivered | read | failed | received
                $table->string('status', 20)->default('queued');
                $table->string('wamid', 191)->nullable()->unique();
                $table->text('body')->nullable();
                $table->string('error_code', 20)->nullable();
                $table->text('error')->nullable();
                $table->unsignedTinyInteger('attempts')->default(0);
                $table->timestamp('sent_at')->nullable();
                $table->timestamp('delivered_at')->nullable();
                $table->timestamp('read_at')->nullable();
                $table->timestamp('handled_at')->nullable();
                $table->timestamps();
                $table->unique(['whatsapp_campaign_id', 'phone']);
                $table->index(['whatsapp_campaign_id', 'status']);
                $table->index(['direction', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_messages');
        Schema::dropIfExists('whatsapp_campaigns');
        Schema::dropIfExists('whatsapp_templates');
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn(['whatsapp_consent', 'whatsapp_status', 'whatsapp_status_at']));
        Schema::table('producers', fn (Blueprint $t) => $t->dropColumn('whatsapp_opt_in'));
    }
};
