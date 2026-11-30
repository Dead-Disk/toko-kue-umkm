<?php

namespace Database\Factories;

use App\Models\ChatThread;
use App\Models\CustomerChatGrant;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<CustomerChatGrant>
 */
class CustomerChatGrantFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $plainToken = Str::random(48);
        $thread = ChatThread::create([
            'customer_name' => fake()->name(),
            'customer_phone' => fake()->numerify('628#########'),
            'thread_type' => 'inquiry',
        ]);

        return [
            'token_hash' => hash('sha256', $plainToken),
            'order_code' => 'ORD-'.fake()->unique()->numerify('########'),
            'thread_id' => $thread->id,
            'phone' => $thread->customer_phone,
            'pin_fingerprint' => null,
            'verified_at' => now(),
            'expires_at' => now()->addDays(30),
        ];
    }
}
