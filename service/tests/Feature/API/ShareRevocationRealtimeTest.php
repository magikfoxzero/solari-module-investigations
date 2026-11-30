<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Investigations\Models\Investigation;
use Tests\TestCase;

/**
 * Revoking a share (or deleting a shared investigation) must end the recipient's open canvas
 * subscription, in this service too — it doesn't install the websocket package, so the
 * Shareable trait goes through core's RealtimeConnections: the advisory
 * `channel.access.revoked` broadcast plus Reverb's terminate_connections for the user.
 */
class ShareRevocationRealtimeTest extends TestCase
{
    use RefreshDatabase;

    protected IdentityUser $owner;

    protected IdentityUser $recipient;

    protected Investigation $investigation;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake(['reverb.test:8080/*' => Http::response('{}', 200)]);
        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb' => [
                'driver' => 'reverb',
                'key' => 'test-key',
                'secret' => 'test-secret',
                'app_id' => 'test-app',
                'options' => ['host' => 'reverb.test', 'port' => 8080, 'scheme' => 'http', 'useTLS' => false],
            ],
        ]);

        $partition = IdentityPartition::create(['record_id' => 'inv-share-p1', 'name' => 'P1', 'description' => 't']);
        $make = fn (string $id) => IdentityUser::create([
            'record_id' => $id,
            'partition_id' => $partition->record_id,
            'username' => $id,
            'email' => "{$id}@example.com",
            'password_hash' => 'password',
            'is_active' => true,
        ]);
        $this->owner = $make('inv-share-owner');
        $this->recipient = $make('inv-share-recipient');

        $this->investigation = Investigation::create([
            'record_id' => 'inv-share-investigation',
            'title' => 'Shared canvas',
            'case_number' => 'CASE-SHARE-001',
            'partition_id' => $partition->record_id,
            'created_by' => $this->owner->record_id,
            'is_public' => false,
        ]);
        $this->investigation->shareWith($this->recipient, $this->owner);
    }

    private function paths(): array
    {
        return Http::recorded()->map(fn ($pair) => parse_url($pair[0]->url(), PHP_URL_PATH))->values()->all();
    }

    private function bodies(): string
    {
        return Http::recorded()->map(fn ($pair) => $pair[0]->body())->implode("\n");
    }

    public function test_unsharing_ends_the_recipients_open_subscription(): void
    {
        $this->assertTrue($this->investigation->unshareWith($this->recipient, $this->owner));

        $this->assertContains('/apps/test-app/users/inv-share-recipient/terminate_connections', $this->paths());
        $this->assertStringContainsString('channel.access.revoked', $this->bodies());
        $this->assertStringContainsString('private-chat.private.inv-share-recipient', $this->bodies());
    }

    public function test_deleting_a_shared_investigation_ends_the_recipients_open_subscription(): void
    {
        $this->investigation->delete();

        $this->assertContains('/apps/test-app/users/inv-share-recipient/terminate_connections', $this->paths());
    }
}
