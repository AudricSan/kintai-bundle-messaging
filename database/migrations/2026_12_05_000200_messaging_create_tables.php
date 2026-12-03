<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tables du bundle « messagerie », dans la base de chaque organisation où il est activé :
 *  - messaging_threads : une conversation, rattachée à un magasin (`store_id`), avec son objet ;
 *  - messaging_participants : qui y participe ; `is_read` = non lue tant que 0 ; `hidden_at` = retirée de sa liste
 *    par ce participant seul (elle réapparaît à la réponse suivante) ;
 *  - messaging_messages : les messages d'une conversation (`sent_at` en UTC).
 * Pas de clés étrangères : `users` et `stores` appartiennent au noyau, et les suppressions de dépendants sont explicites.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('messaging_threads', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('creator_id');
            $table->string('subject');
            $table->dateTime('last_message_at')->nullable();
            $table->timestamps();

            $table->index('store_id');
        });

        Schema::create('messaging_participants', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('thread_id');
            $table->unsignedBigInteger('user_id');
            $table->boolean('is_read')->default(false);
            $table->dateTime('last_read_at')->nullable();
            $table->dateTime('hidden_at')->nullable();

            $table->unique(['thread_id', 'user_id']);
            $table->index('user_id');
        });

        Schema::create('messaging_messages', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('thread_id');
            $table->unsignedBigInteger('sender_id');
            $table->text('body');
            $table->dateTime('sent_at');

            $table->index(['thread_id', 'sent_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('messaging_messages');
        Schema::dropIfExists('messaging_participants');
        Schema::dropIfExists('messaging_threads');
    }
};
