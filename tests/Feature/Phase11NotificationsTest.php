<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use App\Models\User;
use Illuminate\Notifications\DatabaseNotification;

class Phase11NotificationsTest extends TestCase
{
    use RefreshDatabase;

    public function test_can_retrieve_own_notifications()
    {
        $user = User::factory()->create();
        
        DatabaseNotification::create([
            'id' => \Illuminate\Support\Str::uuid(),
            'type' => 'App\Notifications\TestNotification',
            'notifiable_type' => User::class,
            'notifiable_id' => $user->id,
            'data' => ['message' => 'Hello'],
            'read_at' => null,
        ]);

        $response = $this->actingAs($user)->getJson('/api/notifications');
        $response->assertStatus(200);
        $this->assertCount(1, $response->json('data'));
    }

    public function test_unread_count()
    {
        $user = User::factory()->create();
        
        DatabaseNotification::create([
            'id' => \Illuminate\Support\Str::uuid(),
            'type' => 'App\Notifications\TestNotification',
            'notifiable_type' => User::class,
            'notifiable_id' => $user->id,
            'data' => ['message' => 'Hello'],
            'read_at' => null,
        ]);

        $response = $this->actingAs($user)->getJson('/api/notifications/unread-count');
        $response->assertStatus(200);
        $this->assertEquals(1, $response->json('count'));
    }

    public function test_can_mark_notification_as_read()
    {
        $user = User::factory()->create();
        
        $notification = DatabaseNotification::create([
            'id' => \Illuminate\Support\Str::uuid(),
            'type' => 'App\Notifications\TestNotification',
            'notifiable_type' => User::class,
            'notifiable_id' => $user->id,
            'data' => ['message' => 'Hello'],
            'read_at' => null,
        ]);

        $response = $this->actingAs($user)->postJson('/api/notifications/' . $notification->id . '/mark-as-read');
        $response->assertStatus(200);
        
        $this->assertNotNull($notification->fresh()->read_at);
    }
}
