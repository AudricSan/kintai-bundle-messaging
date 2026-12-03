<?php

declare(strict_types=1);

namespace Kintai\Bundles\Messaging\Tests;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class MigrationTest extends TestCase
{
    public function test_les_tables_ont_les_colonnes_attendues(): void
    {
        $this->assertEqualsCanonicalizing(
            ['id', 'store_id', 'creator_id', 'subject', 'last_message_at', 'created_at', 'updated_at'],
            Schema::getColumnListing('messaging_threads'),
        );
        $this->assertEqualsCanonicalizing(
            ['id', 'thread_id', 'user_id', 'is_read', 'last_read_at', 'hidden_at'],
            Schema::getColumnListing('messaging_participants'),
        );
        $this->assertEqualsCanonicalizing(
            ['id', 'thread_id', 'sender_id', 'body', 'sent_at'],
            Schema::getColumnListing('messaging_messages'),
        );
    }

    public function test_un_utilisateur_ne_participe_qu_une_fois_a_un_fil(): void
    {
        DB::table('messaging_participants')->insert(['thread_id' => 1, 'user_id' => 2]);

        $this->expectException(QueryException::class);
        DB::table('messaging_participants')->insert(['thread_id' => 1, 'user_id' => 2]);
    }

    public function test_les_migrations_sont_prefixees_par_le_slug(): void
    {
        foreach (glob(dirname(__DIR__).'/database/migrations/*.php') ?: [] as $fichier) {
            $this->assertMatchesRegularExpression('/^\d{4}_\d{2}_\d{2}_\d{6}_messaging_.+\.php$/', basename($fichier));
        }
    }

    public function test_la_migration_se_defait(): void
    {
        foreach (glob(dirname(__DIR__).'/database/migrations/*.php') ?: [] as $fichier) {
            (require $fichier)->down();
        }

        foreach (['messaging_threads', 'messaging_participants', 'messaging_messages'] as $table) {
            $this->assertFalse(Schema::hasTable($table));
        }
    }
}
