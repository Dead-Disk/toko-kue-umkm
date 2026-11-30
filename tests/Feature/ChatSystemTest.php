<?php

namespace Tests\Feature;

use App\Enums\BentukKue;
use App\Enums\MetodePembayaran;
use App\Enums\OpsiPengiriman;
use App\Enums\StatusPesanan;
use App\Enums\TipePesanan;
use App\Models\CakeOption;
use App\Models\Category;
use App\Models\ChatMessage;
use App\Models\ChatThread;
use App\Models\CustomerChatGrant;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\StoreSetting;
use App\Models\User;
use App\Services\CustomOrderChatService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ChatSystemTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_cannot_access_order_chat_with_wrong_order_code(): void
    {
        Order::factory()->create([
            'kode_pesanan' => 'ORD-20261126-1111',
            'nomor_wa' => '081234567890',
            'nama_pemesan' => 'Budi Asli',
            'chat_pin' => Hash::make('123456'),
        ]);

        // Mencoba mengakses dengan nomor HP benar tapi Kode Pesanan salah
        $response = $this->from(route('customer.chat.index'))
            ->post(route('customer.chat.verify-order'), [
                'customer_phone' => '0812-3456-7890',
                'order_code' => 'ORD-SALAH-9999',
                'chat_pin' => '123456',
            ]);

        $response->assertRedirect(route('customer.chat.index'));
        $response->assertSessionHasErrors('verification');
        $this->assertNull(session('customer_active_thread_id'));
    }

    public function test_customer_cannot_access_order_chat_with_mismatched_phone_and_order_code(): void
    {
        Order::factory()->create([
            'kode_pesanan' => 'ORD-20261126-2222',
            'nomor_wa' => '081234567890',
            'nama_pemesan' => 'Korban',
            'chat_pin' => Hash::make('123456'),
        ]);

        // Orang iseng menebak kode pesanan tapi memakai nomor HP miliknya sendiri
        $response = $this->from(route('customer.chat.index'))
            ->post(route('customer.chat.verify-order'), [
                'customer_phone' => '089999999999',
                'order_code' => 'ORD-20261126-2222',
                'chat_pin' => '123456',
            ]);

        $response->assertRedirect(route('customer.chat.index'));
        $response->assertSessionHasErrors('verification');
        $this->assertNull(session('customer_active_thread_id'));
    }

    public function test_customer_cannot_access_order_chat_with_wrong_or_missing_pin(): void
    {
        Order::factory()->create([
            'kode_pesanan' => 'ORD-20261127-4444',
            'nomor_wa' => '081234567890',
            'nama_pemesan' => 'Pembeli Asli',
            'chat_pin' => Hash::make('567890'),
        ]);

        // Admin/staf tahu kode pesanan & nomor WA, tetapi salah menebak PIN
        $response = $this->from(route('customer.chat.index'))
            ->post(route('customer.chat.verify-order'), [
                'customer_phone' => '081234567890',
                'order_code' => 'ORD-20261127-4444',
                'chat_pin' => '123456',
            ]);

        $response->assertRedirect(route('customer.chat.index'));
        $response->assertSessionHasErrors('verification');
        $this->assertNull(session('customer_active_thread_id'));

        // Tanpa PIN harus ditolak validasi
        $this->postJson(route('customer.chat.verify-order'), [
            'customer_phone' => '081234567890',
            'order_code' => 'ORD-20261127-4444',
        ])->assertUnprocessable()->assertJsonValidationErrors('chat_pin');

        // PIN bukan 6 digit (misal 4 digit) harus ditolak validasi
        $this->postJson(route('customer.chat.verify-order'), [
            'customer_phone' => '081234567890',
            'order_code' => 'ORD-20261127-4444',
            'chat_pin' => '5678',
        ])->assertUnprocessable()->assertJsonValidationErrors('chat_pin');
    }

    public function test_customer_can_verify_and_access_order_chat_with_matching_credentials(): void
    {
        $order = Order::factory()->custom()->create([
            'kode_pesanan' => 'ORD-20261126-3333',
            'nomor_wa' => '0812-3456-7890',
            'nama_pemesan' => 'Ahmad Pembeli',
            'chat_pin' => Hash::make('432100'),
        ]);

        $response = $this->post(route('customer.chat.verify-order'), [
            'customer_phone' => '+6281234567890', // Format +628...
            'order_code' => 'ORD-20261126-3333',
            'chat_pin' => '432100',
            'message' => 'Halo penjual, apakah pesanan saya sudah dipanggang?',
        ]);

        $response->assertRedirect(route('customer.chat.index'));

        $this->assertDatabaseHas('chat_threads', [
            'order_code' => 'ORD-20261126-3333',
            'customer_phone' => '6281234567890',
            'thread_type' => 'order',
            'unread_admin_count' => 1,
        ]);

        $this->assertDatabaseHas('chat_messages', [
            'message' => 'Halo penjual, apakah pesanan saya sudah dipanggang?',
            'sender_type' => 'customer',
        ]);

        $this->assertNotNull(session('customer_active_thread_id'));
    }

    public function test_pre_order_inquiry_does_not_leak_previous_order_chat_history(): void
    {
        // 1. Pelanggan pernah memesan dan punya thread riwayat order
        $order = Order::factory()->create([
            'kode_pesanan' => 'ORD-20261126-7777',
            'nomor_wa' => '081234567890',
            'nama_pemesan' => 'Budi Pemesan',
        ]);

        $orderThread = ChatThread::create([
            'customer_name' => 'Budi Pemesan',
            'customer_phone' => '6281234567890',
            'thread_type' => 'order',
            'order_code' => 'ORD-20261126-7777',
            'unread_admin_count' => 0,
            'unread_customer_count' => 0,
        ]);

        ChatMessage::create([
            'thread_id' => $orderThread->id,
            'sender_type' => 'customer',
            'sender_name' => 'Budi Pemesan',
            'message' => 'PESAN_RAHASIA_PESANAN_LAMA',
        ]);

        // 2. Seseorang membuka obrolan baru pra-order (Mode 2) hanya memasukkan nomor HP tersebut tanpa kode pesanan
        $response = $this->post(route('customer.chat.inquiry'), [
            'customer_name' => 'Orang Baru',
            'customer_phone' => '081234567890',
            'message' => 'Halo, mau tanya rasa kue yang ready?',
        ]);

        $response->assertRedirect(route('customer.chat.index'));

        // Thread aktif yang tersimpan di sesi harus thread baru, BUKAN thread pesanan lama
        $activeThreadId = session('customer_active_thread_id');
        $this->assertNotEquals($orderThread->id, $activeThreadId);

        // Halaman chat tidak boleh memuat teks rahasia pesanan lama
        $this->get(route('customer.chat.index'))
            ->assertOk()
            ->assertDontSee('PESAN_RAHASIA_PESANAN_LAMA')
            ->assertSee('Halo, mau tanya rasa kue yang ready?');
    }

    public function test_order_success_page_automatically_verifies_chat_session_for_custom_order(): void
    {
        $order = Order::factory()->custom()->create([
            'kode_pesanan' => 'ORD-20261126-8888',
            'nomor_wa' => '0812-9876-5432',
            'nama_pemesan' => 'Citra',
        ]);

        // Kunjungi halaman pesanan berhasil
        $this->get(route('customer.pesanan.sukses', $order->kode_pesanan))
            ->assertOk();

        // Sesi chat otomatis terverifikasi untuk order tersebut
        $this->assertEquals('ORD-20261126-8888', session('customer_chat_order'));
        $this->assertNotNull(session('customer_active_thread_id'));

        // Buka chat, langsung masuk ke thread pesanan tanpa form verifikasi
        $this->get(route('customer.chat.index'))
            ->assertOk()
            ->assertSee('Terverifikasi Pesanan:')
            ->assertSee('ORD-20261126-8888');
    }

    public function test_regular_order_success_page_has_no_chat_thread_or_session(): void
    {
        $order = Order::factory()->create([
            'tipe_pesanan' => TipePesanan::Reguler,
            'kode_pesanan' => 'ORD-20261126-7778',
            'nomor_wa' => '0812-1111-2222',
            'nama_pemesan' => 'Rina Reguler',
        ]);

        $this->get(route('customer.pesanan.sukses', $order->kode_pesanan))
            ->assertOk()
            ->assertDontSee('Chat Penjual Mengenai Custom Cake Ini');

        $this->assertNull(session('customer_chat_order'));
        $this->assertNull(session('customer_active_thread_id'));
        $this->assertDatabaseMissing('chat_threads', [
            'order_code' => $order->kode_pesanan,
        ]);

        $this->get(route('customer.chat.order', $order->kode_pesanan))
            ->assertNotFound();
    }

    public function test_customer_can_send_message_in_verified_session(): void
    {
        $thread = ChatThread::create([
            'customer_name' => 'Rian',
            'customer_phone' => '628111222333',
            'thread_type' => 'inquiry',
            'unread_admin_count' => 0,
            'unread_customer_count' => 0,
        ]);

        session(['customer_active_thread_id' => $thread->id]);

        $sendResponse = $this->postJson(route('customer.chat.send'), [
            'message' => 'Pertanyaan di sesi aktif',
        ]);

        $sendResponse->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message.message', 'Pertanyaan di sesi aktif');

        $pollResponse = $this->getJson(route('customer.chat.poll'));
        $pollResponse->assertOk()
            ->assertJsonCount(1, 'messages')
            ->assertJsonPath('messages.0.id', $sendResponse->json('message.id'));
    }

    public function test_customer_can_send_an_image_without_a_caption_and_only_access_attachments_in_active_thread(): void
    {
        Storage::fake('local');

        $thread = ChatThread::create([
            'customer_name' => 'Rian',
            'customer_phone' => '628111222333',
            'thread_type' => 'inquiry',
        ]);
        session(['customer_active_thread_id' => $thread->id]);

        $response = $this->post(route('customer.chat.send'), [
            'message' => '',
            'image' => UploadedFile::fake()->image('referensi.png', 40, 40),
        ], ['Accept' => 'application/json']);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message.message', '');

        $message = ChatMessage::findOrFail($response->json('message.id'));
        $this->assertNotEmpty($message->attachment_path);
        Storage::disk('local')->assertExists($message->attachment_path);

        $attachmentUrl = route('customer.chat.attachment', $message, false).'?thread_id='.$message->thread_id;
        $response->assertJsonPath('message.attachment_url', $attachmentUrl);
        $this->get($attachmentUrl)->assertOk();

        $otherThread = ChatThread::create([
            'customer_name' => 'Nia',
            'customer_phone' => '628111222334',
            'thread_type' => 'inquiry',
        ]);
        $otherMessage = ChatMessage::create([
            'thread_id' => $otherThread->id,
            'sender_type' => 'customer',
            'sender_name' => 'Nia',
            'message' => '',
            'attachment_path' => $message->attachment_path,
        ]);

        $this->get(route('customer.chat.attachment', $otherMessage))
            ->assertNotFound();
    }

    public function test_customer_chat_renders_existing_messages_with_ids_in_chronological_order(): void
    {
        $thread = ChatThread::create([
            'customer_name' => 'Rian',
            'customer_phone' => '628111222333',
            'thread_type' => 'inquiry',
        ]);
        $firstMessage = ChatMessage::create([
            'thread_id' => $thread->id,
            'sender_type' => 'customer',
            'sender_name' => 'Rian',
            'message' => 'Pesan pembeli pertama',
        ]);
        $secondMessage = ChatMessage::create([
            'thread_id' => $thread->id,
            'sender_type' => 'admin',
            'sender_name' => 'Admin',
            'message' => 'Balasan penjual kedua',
        ]);

        session(['customer_active_thread_id' => $thread->id]);

        $this->get(route('customer.chat.index'))
            ->assertOk()
            ->assertSeeInOrder([
                'id="msg-'.$firstMessage->id.'" data-message-id="'.$firstMessage->id.'"',
                'id="msg-'.$secondMessage->id.'" data-message-id="'.$secondMessage->id.'"',
            ], false);

        $this->getJson(route('customer.chat.poll'))
            ->assertOk()
            ->assertJsonPath('messages.0.id', $firstMessage->id)
            ->assertJsonPath('messages.1.id', $secondMessage->id);
    }

    public function test_customer_cannot_send_message_without_active_session(): void
    {
        $sendResponse = $this->postJson(route('customer.chat.send'), [
            'message' => 'Pesan tanpa sesi',
        ]);

        $sendResponse->assertForbidden();
    }

    public function test_admin_has_full_access_to_chat_inbox_and_can_reply(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $thread = ChatThread::create([
            'customer_name' => 'Ahmad',
            'customer_phone' => '628555666777',
            'thread_type' => 'inquiry',
            'unread_admin_count' => 1,
            'unread_customer_count' => 0,
        ]);

        $this->actingAs($admin)
            ->get(route('admin.chat.index', ['thread_id' => $thread->id]))
            ->assertOk()
            ->assertSee('Ahmad')
            ->assertSee('628555666777');

        $replyResponse = $this->actingAs($admin)
            ->postJson(route('admin.chat.reply', $thread), [
                'message' => 'Halo Ahmad, kue ready siap kirim!',
            ]);

        $replyResponse->assertOk()
            ->assertJsonPath('message.sender_type', 'admin')
            ->assertJsonPath('message.sender_badge', 'Admin');

        $this->assertDatabaseHas('chat_messages', [
            'thread_id' => $thread->id,
            'sender_type' => 'admin',
            'sender_id' => $admin->id,
            'message' => 'Halo Ahmad, kue ready siap kirim!',
        ]);
    }

    public function test_application_clock_uses_wib_for_php_and_carbon_dates(): void
    {
        $this->travelTo('2026-11-30 18:50:00');

        $this->assertSame('Asia/Jakarta', date_default_timezone_get());
        $this->assertSame('+07:00', date('P'));
        $this->assertSame('2026-11-30 18:50', now()->format('Y-m-d H:i'));
    }

    public function test_admin_chat_uses_wib_for_message_time_and_expiry_deadline(): void
    {
        $this->travelTo('2026-11-30 18:50:00');

        $admin = User::factory()->create(['role' => 'admin']);
        $order = Order::factory()->custom()->create([
            'kode_pesanan' => 'ORD-20261130-1850',
            'nama_pemesan' => 'Rina',
            'nomor_wa' => '081234567890',
            'status' => StatusPesanan::Pending,
            'expires_at' => now()->addDay(),
        ]);
        $thread = ChatThread::create([
            'customer_name' => 'Rina',
            'customer_phone' => '081234567890',
            'thread_type' => 'order',
            'order_code' => $order->kode_pesanan,
            'unread_admin_count' => 1,
        ]);

        $this->actingAs($admin)
            ->postJson(route('admin.chat.reply', $thread), ['message' => 'Balasan WIB'])
            ->assertOk()
            ->assertJsonPath('message.created_at', '18:50')
            ->assertJsonPath('message.created_date', '30 Nov 2026');

        $this->actingAs($admin)
            ->get(route('admin.chat.index', ['thread_id' => $thread->id]))
            ->assertOk()
            ->assertSee('Batas: 01 Dec 2026 18:50 WIB');
    }

    public function test_admin_can_send_a_captioned_image_and_poll_the_attachment_url(): void
    {
        Storage::fake('local');

        $admin = User::factory()->create(['role' => 'admin']);
        $thread = ChatThread::create([
            'customer_name' => 'Ahmad',
            'customer_phone' => '628555666777',
            'thread_type' => 'inquiry',
        ]);

        $response = $this->actingAs($admin)
            ->post(route('admin.chat.reply', $thread), [
                'message' => 'Contoh desain kue',
                'image' => UploadedFile::fake()->image('desain.png', 40, 40),
            ], ['Accept' => 'application/json']);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message.sender_type', 'admin')
            ->assertJsonPath('message.message', 'Contoh desain kue');

        $message = ChatMessage::findOrFail($response->json('message.id'));
        $this->assertNotEmpty($message->attachment_path);
        Storage::disk('local')->assertExists($message->attachment_path);

        $attachmentUrl = route('admin.chat.attachment', $message, false);
        $response->assertJsonPath('message.attachment_url', $attachmentUrl);
        $this->get($attachmentUrl)->assertOk();

        $this->getJson(route('admin.chat.messages', $thread))
            ->assertOk()
            ->assertJsonPath('messages.0.id', $message->id)
            ->assertJsonPath('messages.0.attachment_url', $attachmentUrl);
    }

    public function test_staff_with_can_chat_permission_can_send_an_image(): void
    {
        Storage::fake('local');

        $staff = User::factory()->create([
            'role' => 'staff',
            'can_chat' => true,
        ]);
        $thread = ChatThread::create([
            'customer_name' => 'Dewi',
            'customer_phone' => '6281234999',
            'thread_type' => 'inquiry',
        ]);

        $response = $this->actingAs($staff)
            ->post(route('staff.chat.reply', $thread), [
                'message' => '',
                'image' => UploadedFile::fake()->image('referensi.jpg', 40, 40),
            ], ['Accept' => 'application/json']);

        $response->assertOk()
            ->assertJsonPath('message.sender_type', 'staff')
            ->assertJsonPath('message.message', '');

        $message = ChatMessage::findOrFail($response->json('message.id'));
        $this->assertNotEmpty($message->attachment_path);
        Storage::disk('local')->assertExists($message->attachment_path);
        $this->get(route('staff.chat.attachment', $message))->assertOk();
    }

    public function test_chat_replies_reject_non_image_and_oversized_attachments(): void
    {
        Storage::fake('local');

        $admin = User::factory()->create(['role' => 'admin']);
        $thread = ChatThread::create([
            'customer_name' => 'Ahmad',
            'customer_phone' => '628555666777',
            'thread_type' => 'inquiry',
        ]);

        $this->actingAs($admin)
            ->post(route('admin.chat.reply', $thread), [
                'message' => 'Caption',
                'image' => UploadedFile::fake()->create('bukan-gambar.jpg', 10, 'text/plain'),
            ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('image');

        $this->post(route('admin.chat.reply', $thread), [
            'message' => 'Caption',
            'image' => UploadedFile::fake()->image('terlalu-besar.png', 40, 40)->size(3073),
        ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('image');

        $this->assertDatabaseMissing('chat_messages', [
            'thread_id' => $thread->id,
        ]);
    }

    public function test_active_thread_messages_render_once_in_chronological_order_and_poll_in_id_order(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $thread = ChatThread::create([
            'customer_name' => 'Ahmad',
            'customer_phone' => '628555666777',
            'thread_type' => 'inquiry',
        ]);
        $firstMessage = ChatMessage::create([
            'thread_id' => $thread->id,
            'sender_type' => 'customer',
            'sender_name' => 'Ahmad',
            'message' => 'Pesan pertama',
        ]);
        $secondMessage = ChatMessage::create([
            'thread_id' => $thread->id,
            'sender_type' => 'admin',
            'sender_id' => $admin->id,
            'sender_name' => $admin->name,
            'message' => 'Balasan kedua',
        ]);

        $this->actingAs($admin)
            ->get(route('admin.chat.index', ['thread_id' => $thread->id]))
            ->assertOk()
            ->assertSeeInOrder([
                'id="admin-msg-'.$firstMessage->id.'" data-message-id="'.$firstMessage->id.'"',
                'id="admin-msg-'.$secondMessage->id.'" data-message-id="'.$secondMessage->id.'"',
            ], false);

        $this->getJson(route('admin.chat.messages', $thread))
            ->assertOk()
            ->assertJsonPath('messages.0.id', $firstMessage->id)
            ->assertJsonPath('messages.1.id', $secondMessage->id);
    }

    public function test_staff_without_can_chat_permission_is_forbidden(): void
    {
        $staff = User::factory()->create([
            'role' => 'staff',
            'can_chat' => false,
        ]);

        $this->actingAs($staff)
            ->get(route('staff.chat.index'))
            ->assertForbidden();

        $thread = ChatThread::create([
            'customer_name' => 'Dewi',
            'customer_phone' => '6281234999',
            'thread_type' => 'inquiry',
        ]);

        $this->actingAs($staff)
            ->postJson(route('staff.chat.reply', $thread), [
                'message' => 'Mencoba membalas tanpa izin',
            ])
            ->assertForbidden();
    }

    public function test_staff_with_can_chat_permission_can_access_and_reply(): void
    {
        $staff = User::factory()->create([
            'name' => 'Nisa Staff',
            'role' => 'staff',
            'can_chat' => true,
        ]);

        $order = Order::factory()->custom()->create([
            'kode_pesanan' => 'ORD-1234',
            'nama_pemesan' => 'Dewi',
            'nomor_wa' => '0812349999',
        ]);

        $thread = ChatThread::create([
            'customer_name' => 'Dewi',
            'customer_phone' => '6281234999',
            'thread_type' => 'order',
            'order_code' => $order->kode_pesanan,
            'unread_admin_count' => 1,
        ]);

        $this->actingAs($staff)
            ->get(route('staff.chat.index', ['thread_id' => $thread->id]))
            ->assertOk()
            ->assertSee('Dewi');

        $replyResponse = $this->actingAs($staff)
            ->postJson(route('staff.chat.reply', $thread), [
                'message' => 'Halo Kak Dewi, pesanan sedang disiapkan ya.',
            ]);

        $replyResponse->assertOk()
            ->assertJsonPath('message.sender_type', 'staff')
            ->assertJsonPath('message.sender_badge', 'Staf');

        $this->assertDatabaseHas('chat_messages', [
            'thread_id' => $thread->id,
            'sender_type' => 'staff',
            'sender_id' => $staff->id,
            'message' => 'Halo Kak Dewi, pesanan sedang disiapkan ya.',
        ]);
    }

    public function test_reply_form_uses_the_active_thread_route_and_includes_csrf_token_for_admin_and_staff(): void
    {
        $thread = ChatThread::create([
            'customer_name' => 'Dewi',
            'customer_phone' => '6281234999',
            'thread_type' => 'inquiry',
        ]);
        $admin = User::factory()->create(['role' => 'admin']);
        $staff = User::factory()->create([
            'role' => 'staff',
            'can_chat' => true,
        ]);

        $this->actingAs($admin)
            ->get(route('admin.chat.index', ['thread_id' => $thread->id]))
            ->assertOk()
            ->assertSee('action="'.route('admin.chat.reply', $thread, false).'"', false)
            ->assertSee('const messagesUrl = "'.route('admin.chat.messages', $thread, false).'"', false)
            ->assertSee('const threadsUrl = "'.route('admin.chat.threads', [], false).'"', false)
            ->assertSee('name="_token"', false)
            ->assertSee('name="message"', false);

        $this->actingAs($staff)
            ->get(route('staff.chat.index', ['thread_id' => $thread->id]))
            ->assertOk()
            ->assertSee('action="'.route('staff.chat.reply', $thread, false).'"', false)
            ->assertSee('const messagesUrl = "'.route('staff.chat.messages', $thread, false).'"', false)
            ->assertSee('const threadsUrl = "'.route('staff.chat.threads', [], false).'"', false)
            ->assertSee('name="_token"', false)
            ->assertSee('name="message"', false);
    }

    public function test_admin_reply_with_an_empty_message_is_rejected_without_saving_a_message(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $thread = ChatThread::create([
            'customer_name' => 'Dewi',
            'customer_phone' => '6281234999',
            'thread_type' => 'inquiry',
        ]);

        $this->actingAs($admin)
            ->postJson(route('admin.chat.reply', $thread), [
                'message' => '   ',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('message');

        $this->assertDatabaseMissing('chat_messages', [
            'thread_id' => $thread->id,
            'sender_type' => 'admin',
        ]);
    }

    public function test_admin_can_toggle_staff_can_chat_permission_via_user_management(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $staff = User::factory()->create([
            'role' => 'staff',
            'can_chat' => false,
        ]);

        $this->actingAs($admin)
            ->put(route('admin.users.update', $staff), [
                'name' => $staff->name,
                'username' => $staff->username,
                'email' => $staff->email,
                'role' => 'staff',
                'can_chat' => '1',
            ])
            ->assertRedirect(route('admin.users.index'));

        $this->assertTrue($staff->fresh()->can_chat);

        $this->actingAs($admin)
            ->put(route('admin.users.update', $staff), [
                'name' => $staff->name,
                'username' => $staff->username,
                'email' => $staff->email,
                'role' => 'staff',
            ])
            ->assertRedirect(route('admin.users.index'));

        $this->assertFalse($staff->fresh()->can_chat);
    }

    public function test_custom_cake_confirmation_automatically_sends_chat_template(): void
    {
        $category = Category::create([
            'nama_kategori' => 'Kue Tart Ulang Tahun',
            'slug' => 'kue-tart-ulang-tahun',
        ]);

        $cakeOption = CakeOption::create([
            'category_id' => $category->id,
            'bentuk' => BentukKue::Lingkaran,
            'ukuran' => '22 cm',
            'harga_dasar' => 175000,
        ]);

        $product = Product::factory()->create([
            'category_id' => $category->id,
            'nama_kue' => 'Blackforest Special',
            'harga' => 200000,
        ]);

        // Simpan draf custom cake di session seperti saat melewati halaman review
        $draft = [
            'nama_pemesan' => 'Rina Wijaya',
            'nomor_wa' => '0812-3456-7890',
            'alamat_lengkap' => 'Jl. Mawar No. 12, Surabaya',
            'deskripsi_custom' => 'Mohon tulisan Happy 17th Birthday Rina dengan hiasan buah ceri',
            'cake_category_id' => $category->id,
            'cake_option_id' => $cakeOption->id,
            'base_product_id' => $product->id,
            'jumlah' => 1,
            'opsi_pengiriman' => OpsiPengiriman::KurirToko->value,
            'metode_pembayaran' => MetodePembayaran::Qris->value,
            'tanggal_ambil' => now()->addDays(2)->format('Y-m-d'),
            'foto_referensi' => null,
        ];

        session(['custom_order_draft' => $draft]);

        // Pembeli menekan tombol "Konfirmasi & Pesan Sekarang"
        $response = $this->post(route('customer.custom.store'));

        $order = Order::where('nama_pemesan', 'Rina Wijaya')->latest()->first();
        $this->assertNotNull($order);

        $response->assertRedirect(route('customer.pesanan.sukses', $order->kode_pesanan));

        // 1. Thread chat otomatis terbentuk dengan tipe 'order'
        $thread = ChatThread::where('order_code', $order->kode_pesanan)->first();
        $this->assertNotNull($thread);
        $this->assertEquals('6281234567890', $thread->customer_phone);
        $this->assertEquals('order', $thread->thread_type);
        $this->assertEquals(1, $thread->unread_admin_count);

        // 2. Pesan template otomatis tersimpan
        $message = $thread->messages()->first();
        $this->assertNotNull($message);
        $this->assertEquals('customer', $message->sender_type);
        $this->assertStringContainsString("[Pesanan Custom Cake Baru - {$order->kode_pesanan}]", $message->message);
        $this->assertStringContainsString('Rina Wijaya', $message->message);
        $this->assertStringContainsString('Blackforest Special', $message->message);
        $this->assertStringContainsString('Happy 17th Birthday Rina', $message->message);

        // 3. Session browser otomatis terverifikasi untuk chat pesanan tersebut
        $this->assertEquals($thread->id, session('customer_active_thread_id'));
        $this->assertEquals('6281234567890', session('customer_chat_phone'));
        $this->assertEquals($order->kode_pesanan, session('customer_chat_order'));

        // 4. Buka halaman chat, langsung melihat template tanpa perlu verifikasi ulang
        $this->get(route('customer.chat.index'))
            ->assertOk()
            ->assertSee($order->kode_pesanan)
            ->assertSee('Blackforest Special')
            ->assertSee('Happy 17th Birthday Rina');
    }

    public function test_clicking_chat_from_custom_form_forces_verification_form_even_with_prior_session(): void
    {
        // Misalkan ada sesi chat aktif sebelumnya
        $thread = ChatThread::create([
            'customer_name' => 'Budi',
            'customer_phone' => '6281234567890',
            'thread_type' => 'order',
            'order_code' => 'ORD-OLD-999',
            'unread_admin_count' => 0,
            'unread_customer_count' => 0,
        ]);

        session([
            'customer_active_thread_id' => $thread->id,
            'customer_chat_phone' => '6281234567890',
            'customer_chat_order' => 'ORD-OLD-999',
        ]);

        // Pembeli mengklik tautan "Chat Penjual" di bawah form custom cake (dengan query mode=order & verify=1)
        $response = $this->get(route('customer.chat.index', ['mode' => 'order', 'verify' => 1, 'phone' => '081234567890']));

        $response->assertOk();
        // Wajib menampilkan form verifikasi Nomor HP + Kode Pesanan, bukan langsung isi obrolan
        $response->assertSee('Verifikasi Pesanan Custom');
        $response->assertSee('Kode Pesanan');
        $response->assertSee('Nomor WhatsApp Pemesan');
        $response->assertDontSee('ORD-OLD-999');

        // Sesi aktif lama harus di-reset
        $this->assertNull(session('customer_active_thread_id'));
    }

    public function test_chat_thread_automatically_generates_unique_access_token_on_creation(): void
    {
        $threadA = ChatThread::create([
            'customer_name' => 'Pembeli A',
            'customer_phone' => '628111111111',
            'thread_type' => 'inquiry',
        ]);

        $threadB = ChatThread::create([
            'customer_name' => 'Pembeli B',
            'customer_phone' => '628111111111',
            'thread_type' => 'inquiry',
        ]);

        $this->assertNotEmpty($threadA->plainAccessToken);
        $this->assertNotEmpty($threadB->plainAccessToken);
        $this->assertSame(48, strlen($threadA->plainAccessToken));
        $this->assertSame(64, strlen($threadA->access_token));
        $this->assertSame(hash('sha256', $threadA->plainAccessToken), $threadA->access_token);
        $this->assertNotEquals($threadA->plainAccessToken, $threadA->access_token);
        $this->assertNotEquals($threadA->access_token, $threadB->access_token);
    }

    public function test_customer_can_reopen_chat_thread_using_valid_secret_token(): void
    {
        $thread = ChatThread::create([
            'customer_name' => 'Sari',
            'customer_phone' => '628123456789',
            'thread_type' => 'inquiry',
        ]);

        ChatMessage::create([
            'thread_id' => $thread->id,
            'sender_type' => 'customer',
            'sender_name' => 'Sari',
            'message' => 'Halo, apakah kue lapis legit masih tersedia?',
        ]);

        // Tanpa sesi aktif, pembeli membuka chat lewat tautan rahasia (plain token)
        $response = $this->get(route('customer.chat.index', ['token' => $thread->plainAccessToken]));

        $response->assertOk()
            ->assertSee('Halo, apakah kue lapis legit masih tersedia?')
            ->assertSee('Tautan Rahasia Obrolan Anda')
            ->assertSee($thread->getCustomerSecretUrl(), false);

        $this->assertSame($thread->id, session('customer_active_thread_id'));
    }

    public function test_invalid_secret_token_shows_verification_form_without_leaking_threads(): void
    {
        $thread = ChatThread::create([
            'customer_name' => 'Rahasia',
            'customer_phone' => '628123456789',
            'thread_type' => 'inquiry',
        ]);

        ChatMessage::create([
            'thread_id' => $thread->id,
            'sender_type' => 'customer',
            'sender_name' => 'Rahasia',
            'message' => 'PESAN_TIDAK_BOLEH_BOCOR',
        ]);

        $this->get(route('customer.chat.index', ['token' => 'token-palsu-tidak-valid']))
            ->assertOk()
            ->assertDontSee('PESAN_TIDAK_BOLEH_BOCOR')
            ->assertSee('Diskusi Pesanan');

        // Hash di database tidak boleh bisa dipakai langsung sebagai token di URL
        $this->get(route('customer.chat.index', ['token' => $thread->access_token]))
            ->assertOk()
            ->assertDontSee('PESAN_TIDAK_BOLEH_BOCOR');

        $this->assertNull(session('customer_active_thread_id'));
    }

    public function test_admin_and_staff_cannot_see_customer_secret_link_or_plain_token(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $staff = User::factory()->create(['role' => 'staff', 'can_chat' => true]);

        $thread = ChatThread::create([
            'customer_name' => 'Rahasia Pembeli',
            'customer_phone' => '628123456789',
            'thread_type' => 'inquiry',
        ]);

        $this->actingAs($admin)
            ->get(route('admin.chat.index', ['thread_id' => $thread->id]))
            ->assertOk()
            ->assertDontSee('Salin Tautan')
            ->assertDontSee($thread->plainAccessToken);

        $this->actingAs($staff)
            ->get(route('staff.chat.index', ['thread_id' => $thread->id]))
            ->assertOk()
            ->assertDontSee('Salin Tautan')
            ->assertDontSee($thread->plainAccessToken);
    }

    public function test_secret_token_takes_priority_over_existing_active_session(): void
    {
        $threadA = ChatThread::create([
            'customer_name' => 'Pembeli A',
            'customer_phone' => '628111111111',
            'thread_type' => 'inquiry',
        ]);
        ChatMessage::create([
            'thread_id' => $threadA->id,
            'sender_type' => 'customer',
            'sender_name' => 'Pembeli A',
            'message' => 'ISI_CHAT_THREAD_A',
        ]);

        $threadB = ChatThread::create([
            'customer_name' => 'Pembeli B',
            'customer_phone' => '628222222222',
            'thread_type' => 'inquiry',
        ]);
        ChatMessage::create([
            'thread_id' => $threadB->id,
            'sender_type' => 'customer',
            'sender_name' => 'Pembeli B',
            'message' => 'ISI_CHAT_THREAD_B',
        ]);

        session(['customer_active_thread_id' => $threadA->id]);

        $response = $this->get(route('customer.chat.index', ['token' => $threadB->plainAccessToken]));

        $response->assertOk()
            ->assertSee('ISI_CHAT_THREAD_B')
            ->assertDontSee('ISI_CHAT_THREAD_A');

        $this->assertSame($threadB->id, session('customer_active_thread_id'));
    }

    public function test_verify_order_start_inquiry_and_poll_return_token_and_secret_url_in_json(): void
    {
        $order = Order::factory()->custom()->create([
            'kode_pesanan' => 'ORD-20261127-9999',
            'nomor_wa' => '081234567890',
            'nama_pemesan' => 'Dina',
            'chat_pin' => Hash::make('987654'),
        ]);

        $verifyResponse = $this->postJson(route('customer.chat.verify-order'), [
            'customer_phone' => '081234567890',
            'order_code' => 'ORD-20261127-9999',
            'chat_pin' => '987654',
        ]);

        $verifyResponse->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure(['success', 'thread_id', 'token', 'secret_url']);

        $inquiryResponse = $this->postJson(route('customer.chat.inquiry'), [
            'customer_name' => 'Dina Tanya',
            'customer_phone' => '081255556666',
            'message' => 'Halo admin',
        ]);

        $inquiryResponse->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure(['success', 'thread_id', 'token', 'secret_url']);

        $pollResponse = $this->getJson(route('customer.chat.poll'));
        $pollResponse->assertOk()
            ->assertJsonPath('thread.token', $inquiryResponse->json('token'))
            ->assertJsonPath('thread.secret_url', $inquiryResponse->json('secret_url'));
    }

    public function test_start_inquiry_and_verify_order_are_rate_limited(): void
    {
        // Batas inquiry: 5 percobaan per 60 detik per IP
        for ($i = 0; $i < 5; $i++) {
            $this->postJson(route('customer.chat.inquiry'), [
                'customer_name' => "Spam {$i}",
                'customer_phone' => '081234567890',
            ])->assertOk();
        }

        $this->postJson(route('customer.chat.inquiry'), [
            'customer_name' => 'Spam Blocked',
            'customer_phone' => '081234567890',
        ])->assertStatus(429);

        // Batas verifyOrder: 10 percobaan per 60 detik per IP
        for ($i = 0; $i < 10; $i++) {
            $this->postJson(route('customer.chat.verify-order'), [
                'customer_phone' => '081234567890',
                'order_code' => 'ORD-TIDAK-ADA',
                'chat_pin' => '123456',
            ])->assertStatus(422);
        }

        $blockedVerify = $this->postJson(route('customer.chat.verify-order'), [
            'customer_phone' => '081234567890',
            'order_code' => 'ORD-TIDAK-ADA',
            'chat_pin' => '123456',
        ]);

        $blockedVerify->assertStatus(422);
        $this->assertStringContainsString('Terlalu banyak percobaan verifikasi', $blockedVerify->json('error'));
    }

    public function test_read_and_unread_message_status_updates_across_customer_admin_and_staff(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $staff = User::factory()->create(['role' => 'staff', 'can_chat' => true]);

        $thread = ChatThread::create([
            'customer_name' => 'Rina',
            'customer_phone' => '628123456789',
            'thread_type' => 'inquiry',
        ]);

        // 1. Pembeli mengirim pesan -> awalnya is_read = false ("Terkirim")
        session(['customer_active_thread_id' => $thread->id]);
        $customerSend = $this->postJson(route('customer.chat.send'), [
            'message' => 'Halo, apakah ready?',
        ]);
        $customerSend->assertOk()->assertJsonPath('message.is_read', false);

        $this->get(route('customer.chat.index'))
            ->assertOk()
            ->assertSee('data-is-read="0"', false)
            ->assertSee('Terkirim');

        // 2. Admin membuka thread -> pesan pembeli otomatis ditandai terbaca
        $this->actingAs($admin)
            ->get(route('admin.chat.index', ['thread_id' => $thread->id]))
            ->assertOk();

        $this->getJson(route('customer.chat.poll'))
            ->assertOk()
            ->assertJsonPath('messages.0.is_read', true);

        $this->get(route('customer.chat.index'))
            ->assertOk()
            ->assertSee('data-is-read="1"', false)
            ->assertSee('Dibaca');

        // 3. Staf membalas pesan -> awalnya is_read = false ("Terkirim")
        $staffReply = $this->actingAs($staff)
            ->postJson(route('staff.chat.reply', $thread), [
                'message' => 'Ready kak, silakan dipesan.',
            ]);
        $staffReply->assertOk()->assertJsonPath('message.is_read', false);

        $this->actingAs($staff)
            ->get(route('staff.chat.index', ['thread_id' => $thread->id]))
            ->assertOk()
            ->assertSee('data-is-read="0"', false)
            ->assertSee('Terkirim');

        // 4. Pembeli membuka chat lagi -> balasan staf otomatis ditandai terbaca
        $this->get(route('customer.chat.index', ['token' => $thread->plainAccessToken]))
            ->assertOk();

        $this->actingAs($staff)
            ->getJson(route('staff.chat.messages', $thread))
            ->assertOk()
            ->assertJsonPath('messages.1.is_read', true);

        $this->actingAs($admin)
            ->get(route('admin.chat.index', ['thread_id' => $thread->id]))
            ->assertOk()
            ->assertSee('data-is-read="1"', false)
            ->assertSee('Dibaca');
    }

    public function test_regular_checkout_does_not_create_chat_pin_or_chat_thread(): void
    {
        $product = Product::factory()->create([
            'stok' => 10,
            'harga' => 50000,
        ]);

        // 1. Halaman review pesanan reguler tidak lagi memuat popup pembuatan PIN chat.
        $this->post(route('customer.pesanan.review'), [
            'product_id' => $product->id,
            'nama_pemesan' => 'Siti Checkout',
            'alamat_lengkap' => 'Jl. Melati No. 5',
            'nomor_wa' => '081234567890',
            'jumlah' => 1,
            'opsi_pengiriman' => OpsiPengiriman::AmbilSendiri->value,
            'metode_pembayaran' => MetodePembayaran::Cash->value,
        ])->assertOk()->assertDontSee('chatPinModal');

        // 2. Checkout tetap berjalan meski request mengirim chat_pin; PIN diabaikan.
        $this->post(route('customer.pesanan.checkout'), [
            'chat_pin' => '246810',
        ])->assertRedirect();

        $order = Order::where('nama_pemesan', 'Siti Checkout')->firstOrFail();

        $this->assertSame(TipePesanan::Reguler, $order->tipe_pesanan);
        $this->assertNull($order->chat_pin);
        $this->assertDatabaseMissing('chat_threads', [
            'order_code' => $order->kode_pesanan,
        ]);

        // 3. Verifikasi chat untuk pesanan reguler ditolak.
        $this->postJson(route('customer.chat.verify-order'), [
            'customer_phone' => '081234567890',
            'order_code' => $order->kode_pesanan,
            'chat_pin' => '246810',
        ])->assertForbidden();
    }

    public function test_single_order_checkout_ignores_stored_pin_for_regular_order(): void
    {
        $product = Product::factory()->create([
            'stok' => 10,
            'harga' => 50000,
        ]);

        $this->post(route('customer.pesanan.review'), [
            'product_id' => $product->id,
            'nama_pemesan' => 'Siti Checkout',
            'alamat_lengkap' => 'Jl. Melati No. 5',
            'nomor_wa' => '081234567890',
            'jumlah' => 1,
            'opsi_pengiriman' => OpsiPengiriman::AmbilSendiri->value,
            'metode_pembayaran' => MetodePembayaran::Cash->value,
        ])->assertOk();

        $this->postJson(route('customer.chat.pin.store'), ['chat_pin' => '246810'])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->post(route('customer.pesanan.checkout'))->assertRedirect();

        $order = Order::where('nama_pemesan', 'Siti Checkout')->firstOrFail();

        $this->assertNull($order->chat_pin);
        $this->assertDatabaseMissing('chat_threads', [
            'order_code' => $order->kode_pesanan,
        ]);
        $this->assertNull(session('customer_chat_pin'));
    }

    public function test_cart_checkout_does_not_attach_chat_pin_for_regular_order(): void
    {
        $product = Product::factory()->create([
            'stok' => 10,
            'harga' => 50000,
        ]);

        $this->post(route('cart.add', $product));

        $this->postJson(route('customer.chat.pin.store'), ['chat_pin' => '864202'])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->post(route('customer.pesanan.checkout'), [
            'checkout_mode' => 'cart',
            'nama_pemesan' => 'Budi Cart',
            'alamat_lengkap' => 'Jl. Merdeka No. 1',
            'nomor_wa' => '08123456789',
            'opsi_pengiriman' => OpsiPengiriman::KurirToko->value,
            'tanggal_ambil' => now()->toDateString(),
            'metode_pembayaran' => MetodePembayaran::Cash->value,
        ])->assertRedirect();

        $order = Order::where('nama_pemesan', 'Budi Cart')->firstOrFail();

        $this->assertNull($order->chat_pin);
        $this->assertDatabaseMissing('chat_threads', [
            'order_code' => $order->kode_pesanan,
        ]);
        $this->assertNull(session('customer_chat_pin'));
    }

    public function test_confirmed_pin_is_reused_after_the_review_page_is_reopened(): void
    {
        $category = Category::create([
            'nama_kategori' => 'Kue Tart Ulang Tahun',
            'slug' => 'kue-tart-ulang-tahun',
        ]);
        $cakeOption = CakeOption::create([
            'category_id' => $category->id,
            'bentuk' => BentukKue::Lingkaran,
            'ukuran' => '22 cm',
            'harga_dasar' => 175000,
        ]);
        $product = Product::factory()->create([
            'category_id' => $category->id,
            'nama_kue' => 'Blackforest Special',
            'harga' => 200000,
        ]);

        $draft = [
            'nama_pemesan' => 'Rina Wijaya',
            'nomor_wa' => '0812-3456-7890',
            'alamat_lengkap' => 'Jl. Mawar No. 12, Surabaya',
            'deskripsi_custom' => 'Tulisan Happy Birthday',
            'cake_category_id' => $category->id,
            'cake_option_id' => $cakeOption->id,
            'base_product_id' => $product->id,
            'jumlah' => 1,
            'opsi_pengiriman' => OpsiPengiriman::KurirToko->value,
            'metode_pembayaran' => MetodePembayaran::Qris->value,
            'tanggal_ambil' => now()->addDays(2)->format('Y-m-d'),
            'foto_referensi' => null,
        ];

        $this->postJson(route('customer.chat.pin.store'), ['chat_pin' => '135790'])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertSame('135790', session('customer_chat_pin'));

        $this->post(route('customer.custom.review'), $draft)
            ->assertOk()
            ->assertSee('135790', false);

        $this->post(route('customer.custom.store'))->assertRedirect();

        $order = Order::where('nama_pemesan', 'Rina Wijaya')->firstOrFail();

        $this->assertTrue($order->verifyChatPin('135790'));
        $this->assertFalse($order->verifyChatPin('000000'));
        $this->assertNull(session('customer_chat_pin'));
    }

    public function test_storing_an_invalid_pin_is_rejected_without_changing_the_session(): void
    {
        $this->postJson(route('customer.chat.pin.store'), ['chat_pin' => '12345'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['chat_pin' => 'PIN rahasia chat harus tepat 6 digit angka.']);

        $this->assertNull(session('customer_chat_pin'));
    }

    public function test_admin_and_staff_replies_sync_in_both_directions_with_numeric_poll_cursor(): void
    {
        $admin = User::factory()->create(['name' => 'Admin Utama', 'role' => 'admin']);
        $staff = User::factory()->create([
            'name' => 'Nisa Staff',
            'role' => 'staff',
            'can_chat' => true,
        ]);
        $thread = ChatThread::create([
            'customer_name' => 'Rina',
            'customer_phone' => '628123456789',
            'thread_type' => 'inquiry',
        ]);

        session(['customer_active_thread_id' => $thread->id]);

        $adminReply = $this->actingAs($admin)
            ->postJson(route('admin.chat.reply', $thread), ['message' => 'Balasan dari admin'])
            ->assertOk();

        $staffReply = $this->actingAs($staff)
            ->postJson(route('staff.chat.reply', $thread), ['message' => 'Balasan dari staf'])
            ->assertOk();

        // Kedua pesan sengaja dibuat pada detik yang sama agar cursor waktu tidak bisa dijadikan filter.
        ChatMessage::whereIn('id', [$adminReply->json('message.id'), $staffReply->json('message.id')])
            ->update([
                'created_at' => '2026-11-30 10:00:00',
                'updated_at' => '2026-11-30 10:00:00',
            ]);

        $this->getJson(route('customer.chat.poll'))
            ->assertOk()
            ->assertJsonCount(2, 'messages')
            ->assertJsonPath('messages.0.id', $adminReply->json('message.id'))
            ->assertJsonPath('messages.1.id', $staffReply->json('message.id'));

        $this->actingAs($staff)
            ->getJson(route('staff.chat.messages', [
                'thread' => $thread,
                'last_id' => $adminReply->json('message.id'),
            ]))
            ->assertOk()
            ->assertJsonCount(1, 'messages')
            ->assertJsonPath('messages.0.id', $staffReply->json('message.id'));

        $this->actingAs($admin)
            ->getJson(route('admin.chat.messages', $thread))
            ->assertOk()
            ->assertJsonCount(2, 'messages')
            ->assertJsonPath('messages.0.sender_name', 'Admin Utama')
            ->assertJsonPath('messages.0.sender_badge', 'Admin')
            ->assertJsonPath('messages.1.sender_name', 'Nisa Staff')
            ->assertJsonPath('messages.1.sender_badge', 'Staf');
    }

    public function test_customer_live_poll_shows_admin_reply_after_staff_reply_in_same_thread(): void
    {
        $admin = User::factory()->create(['name' => 'Admin Utama', 'role' => 'admin']);
        $staff = User::factory()->create([
            'name' => 'Nisa Staff',
            'role' => 'staff',
            'can_chat' => true,
        ]);
        $thread = ChatThread::create([
            'customer_name' => 'Rina',
            'customer_phone' => '628123456789',
            'thread_type' => 'inquiry',
        ]);

        session(['customer_active_thread_id' => $thread->id]);

        $staffReply = $this->actingAs($staff)
            ->postJson(route('staff.chat.reply', $thread), ['message' => 'Balasan pertama dari staf'])
            ->assertOk();

        $this->getJson(route('customer.chat.poll'))
            ->assertOk()
            ->assertJsonCount(1, 'messages')
            ->assertJsonPath('messages.0.id', $staffReply->json('message.id'))
            ->assertJsonPath('messages.0.sender_badge', 'Staf Penjual');

        $adminReply = $this->actingAs($admin)
            ->postJson(route('admin.chat.reply', $thread), ['message' => 'Balasan lanjutan dari admin'])
            ->assertOk();

        $this->getJson(route('customer.chat.poll', [
            'last_id' => $staffReply->json('message.id'),
        ]))
            ->assertOk()
            ->assertJsonCount(1, 'messages')
            ->assertJsonPath('messages.0.id', $adminReply->json('message.id'))
            ->assertJsonPath('messages.0.sender_type', 'admin')
            ->assertJsonPath('messages.0.sender_badge', 'Admin')
            ->assertJsonPath('messages.0.sender_name', 'Toko Kue Nak Mbarep');
    }

    public function test_customer_poll_follows_current_order_page_when_session_points_to_another_order(): void
    {
        $firstOrder = Order::factory()->custom()->create([
            'kode_pesanan' => 'ORD-20261130-1001',
            'nomor_wa' => '081234567890',
            'nama_pemesan' => 'Pembeli Pertama',
            'chat_pin' => Hash::make('111111'),
        ]);
        $secondOrder = Order::factory()->custom()->create([
            'kode_pesanan' => 'ORD-20261130-1002',
            'nomor_wa' => '089876543210',
            'nama_pemesan' => 'Pembeli Kedua',
            'chat_pin' => Hash::make('222222'),
        ]);

        // Verifikasi dua pesanan: session aktif sekarang mengarah ke thread pesanan kedua.
        $this->post(route('customer.chat.verify-order'), [
            'customer_phone' => '081234567890',
            'order_code' => $firstOrder->kode_pesanan,
            'chat_pin' => '111111',
        ])->assertRedirect(route('customer.chat.index'));

        $this->post(route('customer.chat.verify-order'), [
            'customer_phone' => '089876543210',
            'order_code' => $secondOrder->kode_pesanan,
            'chat_pin' => '222222',
        ])->assertRedirect(route('customer.chat.index'));

        $firstThread = ChatThread::where('order_code', $firstOrder->kode_pesanan)->firstOrFail();
        $secondThread = ChatThread::where('order_code', $secondOrder->kode_pesanan)->firstOrFail();
        $this->assertSame($secondThread->id, (int) session('customer_active_thread_id'));

        $admin = User::factory()->create(['name' => 'Admin Utama', 'role' => 'admin']);
        $staff = User::factory()->create([
            'name' => 'Nisa Staff',
            'role' => 'staff',
            'can_chat' => true,
        ]);

        $staffReply = $this->actingAs($staff)
            ->postJson(route('staff.chat.reply', $firstThread), ['message' => 'Balasan staf di pesanan pertama'])
            ->assertOk();

        $adminReply = $this->actingAs($admin)
            ->postJson(route('admin.chat.reply', $firstThread), ['message' => 'Balasan admin di pesanan pertama'])
            ->assertOk();

        // Pembeli membuka kembali ruang chat pesanan pertama (bukan yang terakhir diverifikasi).
        $this->get(route('customer.chat.order', $firstOrder->kode_pesanan))->assertOk();
        $this->assertSame($firstThread->id, (int) session('customer_active_thread_id'));

        $this->getJson(route('customer.chat.poll', [
            'thread_id' => $firstThread->id,
            'last_id' => $staffReply->json('message.id'),
        ]))
            ->assertOk()
            ->assertJsonCount(1, 'messages')
            ->assertJsonPath('messages.0.id', $adminReply->json('message.id'))
            ->assertJsonPath('messages.0.sender_type', 'admin')
            ->assertJsonPath('messages.0.sender_badge', 'Admin');

        // Polling tanpa thread_id juga harus memakai thread halaman yang sedang dibuka.
        $this->getJson(route('customer.chat.poll', [
            'last_id' => $staffReply->json('message.id'),
        ]))
            ->assertOk()
            ->assertJsonCount(1, 'messages')
            ->assertJsonPath('messages.0.id', $adminReply->json('message.id'));
    }

    public function test_customer_poll_recovers_stale_active_thread_without_clearing_verification(): void
    {
        $order = Order::factory()->custom()->create([
            'kode_pesanan' => 'ORD-20261130-2001',
            'nomor_wa' => '081234567890',
            'nama_pemesan' => 'Pembeli Setia',
            'chat_pin' => Hash::make('123456'),
        ]);

        $this->post(route('customer.chat.verify-order'), [
            'customer_phone' => '081234567890',
            'order_code' => $order->kode_pesanan,
            'chat_pin' => '123456',
        ])->assertRedirect(route('customer.chat.index'));

        $thread = ChatThread::where('order_code', $order->kode_pesanan)->firstOrFail();
        $verifiedOrders = session('customer_verified_orders');

        // Simulasikan thread aktif yang tertimpa tab lain, tetapi izin PIN masih tersimpan.
        session()->forget('customer_active_thread_id');

        $admin = User::factory()->create(['name' => 'Admin Utama', 'role' => 'admin']);
        $staff = User::factory()->create([
            'name' => 'Nisa Staff',
            'role' => 'staff',
            'can_chat' => true,
        ]);

        $staffReply = $this->actingAs($staff)
            ->postJson(route('staff.chat.reply', $thread), ['message' => 'Balasan staf'])
            ->assertOk();
        $adminReply = $this->actingAs($admin)
            ->postJson(route('admin.chat.reply', $thread), ['message' => 'Balasan admin'])
            ->assertOk();

        $this->getJson(route('customer.chat.poll', [
            'thread_id' => $thread->id,
            'last_id' => $staffReply->json('message.id'),
        ]))
            ->assertOk()
            ->assertJsonCount(1, 'messages')
            ->assertJsonPath('messages.0.id', $adminReply->json('message.id'))
            ->assertJsonPath('messages.0.sender_badge', 'Admin');

        $this->assertSame($thread->id, (int) session('customer_active_thread_id'));
        $this->assertSame($verifiedOrders, session('customer_verified_orders'));
    }

    public function test_verifying_another_order_keeps_existing_order_chat_pollable(): void
    {
        $firstOrder = Order::factory()->custom()->create([
            'kode_pesanan' => 'ORD-20261130-3001',
            'nomor_wa' => '081234567890',
            'nama_pemesan' => 'Pembeli Pertama',
            'chat_pin' => Hash::make('111111'),
        ]);
        $secondOrder = Order::factory()->custom()->create([
            'kode_pesanan' => 'ORD-20261130-3002',
            'nomor_wa' => '089876543210',
            'nama_pemesan' => 'Pembeli Kedua',
            'chat_pin' => Hash::make('222222'),
        ]);

        $firstThread = ChatThread::create([
            'customer_name' => $firstOrder->nama_pemesan,
            'customer_phone' => ChatThread::normalizePhone($firstOrder->nomor_wa),
            'thread_type' => 'order',
            'order_code' => $firstOrder->kode_pesanan,
            'status' => 'active',
        ]);
        $secondThread = ChatThread::create([
            'customer_name' => $secondOrder->nama_pemesan,
            'customer_phone' => ChatThread::normalizePhone($secondOrder->nomor_wa),
            'thread_type' => 'order',
            'order_code' => $secondOrder->kode_pesanan,
            'status' => 'active',
        ]);

        session([
            'customer_active_thread_id' => $firstThread->id,
            'customer_chat_order' => $firstOrder->kode_pesanan,
            'customer_verified_orders' => [
                $firstOrder->kode_pesanan => [
                    'thread_id' => $firstThread->id,
                    'phone' => ChatThread::normalizePhone($firstOrder->nomor_wa),
                    'pin_fingerprint' => hash('sha256', (string) $firstOrder->chat_pin),
                    'verified_at' => now()->timestamp,
                ],
                $secondOrder->kode_pesanan => [
                    'thread_id' => $secondThread->id,
                    'phone' => ChatThread::normalizePhone($secondOrder->nomor_wa),
                    'pin_fingerprint' => hash('sha256', (string) $secondOrder->chat_pin),
                    'verified_at' => now()->timestamp,
                ],
            ],
        ]);

        $this->get(route('customer.chat.index', [
            'mode' => 'order',
            'verify' => 1,
            'order' => $secondOrder->kode_pesanan,
        ]))->assertOk();

        $verifiedOrders = session('customer_verified_orders');
        $this->assertArrayHasKey($firstOrder->kode_pesanan, $verifiedOrders);
        $this->assertArrayNotHasKey($secondOrder->kode_pesanan, $verifiedOrders);

        $admin = User::factory()->create(['name' => 'Admin Utama', 'role' => 'admin']);
        $adminReply = $this->actingAs($admin)
            ->postJson(route('admin.chat.reply', $firstThread), ['message' => 'Balasan untuk pesanan pertama'])
            ->assertOk();

        $this->getJson(route('customer.chat.poll', ['thread_id' => $firstThread->id]))
            ->assertOk()
            ->assertJsonCount(1, 'messages')
            ->assertJsonPath('messages.0.id', $adminReply->json('message.id'))
            ->assertJsonPath('messages.0.message', 'Balasan untuk pesanan pertama');
    }

    public function test_customer_poll_without_verification_returns_recoverable_or_expired_state(): void
    {
        $thread = ChatThread::create([
            'customer_name' => 'Rina',
            'customer_phone' => '628123456789',
            'thread_type' => 'inquiry',
        ]);

        $this->getJson(route('customer.chat.poll', ['thread_id' => $thread->id]))
            ->assertForbidden()
            ->assertJsonPath('error', 'Sesi chat belum terverifikasi atau telah berakhir.')
            ->assertJsonPath('reason', 'session_expired')
            ->assertJsonPath('retryable', false)
            ->assertJsonStructure(['redirect_url']);
    }

    public function test_customer_send_uses_thread_id_from_page_when_session_points_to_another_order(): void
    {
        $firstOrder = Order::factory()->custom()->create([
            'kode_pesanan' => 'ORD-20261130-3001',
            'nomor_wa' => '081234567890',
            'chat_pin' => Hash::make('111111'),
        ]);
        $secondOrder = Order::factory()->custom()->create([
            'kode_pesanan' => 'ORD-20261130-3002',
            'nomor_wa' => '089876543210',
            'chat_pin' => Hash::make('222222'),
        ]);

        foreach ([[$firstOrder, '111111'], [$secondOrder, '222222']] as [$order, $pin]) {
            $this->post(route('customer.chat.verify-order'), [
                'customer_phone' => $order->nomor_wa,
                'order_code' => $order->kode_pesanan,
                'chat_pin' => $pin,
            ])->assertRedirect(route('customer.chat.index'));
        }

        $firstThread = ChatThread::where('order_code', $firstOrder->kode_pesanan)->firstOrFail();
        $secondThread = ChatThread::where('order_code', $secondOrder->kode_pesanan)->firstOrFail();

        $this->assertSame($secondThread->id, (int) session('customer_active_thread_id'));

        $response = $this->postJson(route('customer.chat.send'), [
            'thread_id' => $firstThread->id,
            'message' => 'Pesan untuk pesanan pertama',
        ])->assertOk();

        $this->assertDatabaseHas('chat_messages', [
            'id' => $response->json('message.id'),
            'thread_id' => $firstThread->id,
        ]);
        $this->assertDatabaseMissing('chat_messages', [
            'message' => 'Pesan untuk pesanan pertama',
            'thread_id' => $secondThread->id,
        ]);
        $this->assertSame($firstThread->id, (int) session('customer_active_thread_id'));
    }

    public function test_customer_poll_cursor_skips_rendered_messages_but_still_reports_read_status(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $thread = ChatThread::create([
            'customer_name' => 'Rina',
            'customer_phone' => '628123456789',
            'thread_type' => 'inquiry',
        ]);

        session(['customer_active_thread_id' => $thread->id]);

        $customerMessage = $this->postJson(route('customer.chat.send'), [
            'message' => 'Pesan yang sudah tampil di layar',
        ])->assertOk();

        $messageId = $customerMessage->json('message.id');

        $this->actingAs($admin)
            ->getJson(route('admin.chat.messages', $thread))
            ->assertOk();

        $this->getJson(route('customer.chat.poll', ['last_id' => $messageId]))
            ->assertOk()
            ->assertJsonCount(0, 'messages')
            ->assertJsonPath('read_message_ids.0', $messageId);
    }

    public function test_customer_sees_store_identity_while_internal_panel_sees_real_sender_names(): void
    {
        StoreSetting::query()->create(['store_name' => 'Toko Kue Nak Mbarep']);

        $admin = User::factory()->create(['name' => 'Admin Utama', 'role' => 'admin']);
        $staff = User::factory()->create([
            'name' => 'Nisa Staff',
            'role' => 'staff',
            'can_chat' => true,
        ]);
        $thread = ChatThread::create([
            'customer_name' => 'Rina',
            'customer_phone' => '628123456789',
            'thread_type' => 'inquiry',
        ]);

        ChatMessage::create([
            'thread_id' => $thread->id,
            'sender_type' => 'admin',
            'sender_id' => $admin->id,
            'sender_name' => $admin->name,
            'message' => 'Salam dari admin',
        ]);
        ChatMessage::create([
            'thread_id' => $thread->id,
            'sender_type' => 'staff',
            'sender_id' => $staff->id,
            'sender_name' => $staff->name,
            'message' => 'Salam dari staf',
        ]);

        session(['customer_active_thread_id' => $thread->id]);

        $this->get(route('customer.chat.index'))
            ->assertOk()
            ->assertSee('Toko Kue Nak Mbarep')
            ->assertSee('Staf Penjual')
            ->assertSee('Admin')
            ->assertDontSee('Admin Utama')
            ->assertDontSee('Nisa Staff');

        $this->getJson(route('customer.chat.poll'))
            ->assertOk()
            ->assertJsonPath('messages.0.sender_name', 'Toko Kue Nak Mbarep')
            ->assertJsonPath('messages.0.sender_badge', 'Admin')
            ->assertJsonPath('messages.1.sender_name', 'Toko Kue Nak Mbarep')
            ->assertJsonPath('messages.1.sender_badge', 'Staf Penjual');

        $this->actingAs($staff)
            ->get(route('staff.chat.index', ['thread_id' => $thread->id]))
            ->assertOk()
            ->assertSee('Admin Utama')
            ->assertSee('Nisa Staff')
            ->assertSee('Staf', false)
            ->assertDontSee('Staf Penjual');
    }

    public function test_customer_poll_returns_rendered_message_box_when_staff_replies(): void
    {
        StoreSetting::query()->create(['store_name' => 'Toko Kue Nak Mbarep']);

        $staff = User::factory()->create([
            'name' => 'Nisa Staff',
            'role' => 'staff',
            'can_chat' => true,
        ]);
        $thread = ChatThread::create([
            'customer_name' => 'Rina',
            'customer_phone' => '628123456789',
            'thread_type' => 'inquiry',
        ]);

        session(['customer_active_thread_id' => $thread->id]);

        $customerMessage = $this->postJson(route('customer.chat.send'), [
            'message' => 'Pesan pembeli',
        ])->assertOk();

        $staffReply = $this->actingAs($staff)
            ->postJson(route('staff.chat.reply', $thread), ['message' => 'Balasan staf'])
            ->assertOk();

        $response = $this->getJson(route('customer.chat.poll', [
            'thread_id' => $thread->id,
            'last_id' => $customerMessage->json('message.id'),
        ]))->assertOk();

        $response->assertJsonPath('messages.0.id', $staffReply->json('message.id'))
            ->assertJsonPath('latest_message_id', $staffReply->json('message.id'))
            ->assertJsonPath('message_count', 2);

        $html = $response->json('messages_html');
        $this->assertIsString($html);
        $this->assertStringContainsString('Pesan pembeli', $html);
        $this->assertStringContainsString('Balasan staf', $html);
        $this->assertStringContainsString('Toko Kue Nak Mbarep', $html);
        $this->assertStringContainsString('Staf Penjual', $html);
        $this->assertStringNotContainsString('Nisa Staff', $html);
    }

    public function test_customer_poll_omits_rendered_message_box_without_new_messages(): void
    {
        $thread = ChatThread::create([
            'customer_name' => 'Rina',
            'customer_phone' => '628123456789',
            'thread_type' => 'inquiry',
        ]);

        session(['customer_active_thread_id' => $thread->id]);

        $message = $this->postJson(route('customer.chat.send'), [
            'message' => 'Pesan yang sudah tampil',
        ])->assertOk();

        $response = $this->getJson(route('customer.chat.poll', [
            'thread_id' => $thread->id,
            'last_id' => $message->json('message.id'),
        ]))->assertOk();

        $response->assertJsonPath('latest_message_id', $message->json('message.id'))
            ->assertJsonPath('message_count', 1)
            ->assertJsonCount(0, 'messages');

        $this->assertArrayNotHasKey('messages_html', $response->json());
    }

    public function test_admin_poll_returns_rendered_message_box_with_real_sender_identity(): void
    {
        $admin = User::factory()->create(['name' => 'Admin Utama', 'role' => 'admin']);
        $staff = User::factory()->create([
            'name' => 'Nisa Staff',
            'role' => 'staff',
            'can_chat' => true,
        ]);
        $thread = ChatThread::create([
            'customer_name' => 'Rina',
            'customer_phone' => '628123456789',
            'thread_type' => 'inquiry',
        ]);

        $customerMessage = ChatMessage::create([
            'thread_id' => $thread->id,
            'sender_type' => 'customer',
            'sender_name' => 'Rina',
            'message' => 'Pesan pembeli',
        ]);
        $adminReply = ChatMessage::create([
            'thread_id' => $thread->id,
            'sender_type' => 'admin',
            'sender_id' => $admin->id,
            'sender_name' => $admin->name,
            'message' => 'Balasan admin',
        ]);
        $staffReply = ChatMessage::create([
            'thread_id' => $thread->id,
            'sender_type' => 'staff',
            'sender_id' => $staff->id,
            'sender_name' => $staff->name,
            'message' => 'Balasan staf',
        ]);

        $response = $this->actingAs($admin)
            ->getJson(route('admin.chat.messages', $thread).'?last_id='.$customerMessage->id)
            ->assertOk();

        $response->assertJsonPath('latest_message_id', $staffReply->id)
            ->assertJsonPath('message_count', 3)
            ->assertJsonCount(2, 'messages')
            ->assertJsonPath('messages.0.id', $adminReply->id);

        $html = $response->json('messages_html');
        $this->assertIsString($html);
        $this->assertStringContainsString('Pembeli', $html);
        $this->assertStringContainsString('Admin Utama', $html);
        $this->assertStringContainsString('Nisa Staff', $html);
        $this->assertStringContainsString('Staf', $html);
        $this->assertStringNotContainsString('Staf Penjual', $html);
    }

    public function test_staff_poll_uses_staff_attachment_links_in_rendered_message_box(): void
    {
        $staff = User::factory()->create([
            'name' => 'Nisa Staff',
            'role' => 'staff',
            'can_chat' => true,
        ]);
        $thread = ChatThread::create([
            'customer_name' => 'Rina',
            'customer_phone' => '628123456789',
            'thread_type' => 'inquiry',
        ]);

        $message = ChatMessage::create([
            'thread_id' => $thread->id,
            'sender_type' => 'customer',
            'sender_name' => 'Rina',
            'message' => 'Pesan dengan lampiran',
            'attachment_path' => 'chat/test.png',
        ]);

        $response = $this->actingAs($staff)
            ->getJson(route('staff.chat.messages', $thread))
            ->assertOk();

        $html = $response->json('messages_html');
        $this->assertIsString($html);
        $this->assertStringContainsString(route('staff.chat.attachment', $message, false), $html);
        $this->assertStringNotContainsString(route('admin.chat.attachment', $message, false), $html);
    }

    public function test_customer_and_inbox_chat_pages_render_jump_to_latest_controls(): void
    {
        $thread = ChatThread::create([
            'customer_name' => 'Rina',
            'customer_phone' => '628123456789',
            'thread_type' => 'inquiry',
        ]);

        session(['customer_active_thread_id' => $thread->id]);

        $this->get(route('customer.chat.index'))
            ->assertOk()
            ->assertSee('id="customerJumpToLatest"', false);

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->get(route('admin.chat.index', ['thread_id' => $thread->id]))
            ->assertOk()
            ->assertSee('id="adminJumpToLatest"', false);
    }

    public function test_buyer_chat_stays_verified_after_staff_logout_and_login(): void
    {
        $order = Order::factory()->custom()->create([
            'kode_pesanan' => 'ORD-20261130-4001',
            'nomor_wa' => '081234567890',
            'nama_pemesan' => 'Pembeli Setia',
            'chat_pin' => Hash::make('123456'),
        ]);
        $staff = User::factory()->create([
            'name' => 'Nisa Staff',
            'role' => 'staff',
            'can_chat' => true,
        ]);

        $verification = $this->post(route('customer.chat.verify-order'), [
            'customer_phone' => '081234567890',
            'order_code' => $order->kode_pesanan,
            'chat_pin' => '123456',
        ])->assertRedirect(route('customer.chat.index'));

        $grantCookie = $verification->getCookie(CustomOrderChatService::GRANT_COOKIE);
        $this->assertNotNull($grantCookie);
        $grantToken = $grantCookie->getValue();
        $this->withCookie(CustomOrderChatService::GRANT_COOKIE, $grantToken);
        $this->withCredentials();

        $rawGrantCookie = $verification->getCookie(CustomOrderChatService::GRANT_COOKIE, false);
        $this->assertNotNull($rawGrantCookie);
        $this->assertTrue($rawGrantCookie->isHttpOnly());
        $this->assertSame('lax', $rawGrantCookie->getSameSite());

        $thread = ChatThread::where('order_code', $order->kode_pesanan)->firstOrFail();

        $this->actingAs($staff)
            ->post(route('logout'))
            ->assertRedirect(route('login'));

        $this->post(route('login.store'), [
            'username' => $staff->username,
            'password' => 'password',
        ])->assertRedirect(route('staff.dashboard'));

        $this->assertNull(session('customer_verified_orders'));

        $reply = $this->actingAs($staff)
            ->postJson(route('staff.chat.reply', $thread), ['message' => 'Balasan setelah login staf'])
            ->assertOk();

        $response = $this->getJson(route('customer.chat.poll', [
            'thread_id' => $thread->id,
        ]))->assertOk();

        $response->assertJsonPath('messages.0.id', $reply->json('message.id'))
            ->assertJsonPath('messages.0.message', 'Balasan setelah login staf');

        $this->assertDatabaseHas('chat_messages', [
            'id' => $reply->json('message.id'),
            'is_read' => true,
        ]);
    }

    public function test_customer_poll_recovers_cookie_grant_after_session_invalidation(): void
    {
        $order = Order::factory()->custom()->create([
            'kode_pesanan' => 'ORD-20261130-4002',
            'nomor_wa' => '081234567890',
            'nama_pemesan' => 'Pembeli Setia',
            'chat_pin' => Hash::make('123456'),
        ]);

        $verification = $this->post(route('customer.chat.verify-order'), [
            'customer_phone' => '081234567890',
            'order_code' => $order->kode_pesanan,
            'chat_pin' => '123456',
        ])->assertRedirect(route('customer.chat.index'));

        $grantCookie = $verification->getCookie(CustomOrderChatService::GRANT_COOKIE);
        $this->assertNotNull($grantCookie);
        $this->withCookie(CustomOrderChatService::GRANT_COOKIE, $grantCookie->getValue());
        $this->withCredentials();

        $thread = ChatThread::where('order_code', $order->kode_pesanan)->firstOrFail();
        $reply = $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->postJson(route('admin.chat.reply', $thread), ['message' => 'Balasan admin setelah sesi diganti'])
            ->assertOk();

        session()->invalidate();
        session()->regenerateToken();

        $this->assertNull(session('customer_verified_orders'));

        $response = $this->getJson(route('customer.chat.poll', [
            'thread_id' => $thread->id,
        ]))->assertOk();

        $response->assertJsonPath('messages.0.id', $reply->json('message.id'))
            ->assertJsonPath('messages.0.message', 'Balasan admin setelah sesi diganti');

        $this->assertDatabaseHas('chat_messages', [
            'id' => $reply->json('message.id'),
            'is_read' => true,
        ]);
    }

    public function test_verifying_another_order_keeps_existing_cookie_grant_and_reuses_token(): void
    {
        $firstOrder = Order::factory()->custom()->create([
            'kode_pesanan' => 'ORD-20261130-4003',
            'nomor_wa' => '081234567890',
            'nama_pemesan' => 'Pembeli Pertama',
            'chat_pin' => Hash::make('111111'),
        ]);
        $secondOrder = Order::factory()->custom()->create([
            'kode_pesanan' => 'ORD-20261130-4004',
            'nomor_wa' => '089876543210',
            'nama_pemesan' => 'Pembeli Kedua',
            'chat_pin' => Hash::make('222222'),
        ]);

        $firstVerification = $this->post(route('customer.chat.verify-order'), [
            'customer_phone' => '081234567890',
            'order_code' => $firstOrder->kode_pesanan,
            'chat_pin' => '111111',
        ])->assertRedirect(route('customer.chat.index'));

        $grantCookie = $firstVerification->getCookie(CustomOrderChatService::GRANT_COOKIE);
        $this->assertNotNull($grantCookie);
        $grantToken = $grantCookie->getValue();
        $this->withCookie(CustomOrderChatService::GRANT_COOKIE, $grantToken);
        $this->withCredentials();

        $secondVerification = $this->post(route('customer.chat.verify-order'), [
            'customer_phone' => '089876543210',
            'order_code' => $secondOrder->kode_pesanan,
            'chat_pin' => '222222',
        ])->assertRedirect(route('customer.chat.index'));

        $secondCookie = $secondVerification->getCookie(CustomOrderChatService::GRANT_COOKIE);
        $this->assertNotNull($secondCookie);
        $this->assertSame($grantToken, $secondCookie->getValue());

        $grantedOrderCodes = CustomerChatGrant::query()
            ->where('token_hash', hash('sha256', $grantToken))
            ->pluck('order_code')
            ->all();

        $this->assertContains($firstOrder->kode_pesanan, $grantedOrderCodes);
        $this->assertContains($secondOrder->kode_pesanan, $grantedOrderCodes);

        $firstThread = ChatThread::where('order_code', $firstOrder->kode_pesanan)->firstOrFail();
        $secondThread = ChatThread::where('order_code', $secondOrder->kode_pesanan)->firstOrFail();
        $admin = User::factory()->create(['role' => 'admin']);

        $firstReply = $this->actingAs($admin)
            ->postJson(route('admin.chat.reply', $firstThread), ['message' => 'Balasan untuk pesanan pertama'])
            ->assertOk();
        $secondReply = $this->actingAs($admin)
            ->postJson(route('admin.chat.reply', $secondThread), ['message' => 'Balasan untuk pesanan kedua'])
            ->assertOk();

        session()->invalidate();
        session()->regenerateToken();

        $this->getJson(route('customer.chat.poll', ['thread_id' => $firstThread->id]))
            ->assertOk()
            ->assertJsonPath('messages.0.id', $firstReply->json('message.id'))
            ->assertJsonPath('messages.0.message', 'Balasan untuk pesanan pertama');

        $this->getJson(route('customer.chat.poll', ['thread_id' => $secondThread->id]))
            ->assertOk()
            ->assertJsonPath('messages.0.id', $secondReply->json('message.id'))
            ->assertJsonPath('messages.0.message', 'Balasan untuk pesanan kedua');
    }

    public function test_end_session_revokes_grant_cookie_and_database_row(): void
    {
        $order = Order::factory()->custom()->create([
            'kode_pesanan' => 'ORD-20261130-4005',
            'nomor_wa' => '081234567890',
            'nama_pemesan' => 'Pembeli Setia',
            'chat_pin' => Hash::make('123456'),
        ]);

        $verification = $this->post(route('customer.chat.verify-order'), [
            'customer_phone' => '081234567890',
            'order_code' => $order->kode_pesanan,
            'chat_pin' => '123456',
        ])->assertRedirect(route('customer.chat.index'));

        $grantCookie = $verification->getCookie(CustomOrderChatService::GRANT_COOKIE);
        $this->assertNotNull($grantCookie);
        $grantToken = $grantCookie->getValue();
        $this->withCookie(CustomOrderChatService::GRANT_COOKIE, $grantToken);
        $this->withCredentials();

        $thread = ChatThread::where('order_code', $order->kode_pesanan)->firstOrFail();
        $grantAttributes = [
            'token_hash' => hash('sha256', $grantToken),
            'order_code' => $order->kode_pesanan,
        ];
        $this->assertDatabaseHas('customer_chat_grants', $grantAttributes);

        $response = $this->post(route('customer.chat.end-session'))
            ->assertRedirect(route('customer.chat.index'));

        $response->assertCookieExpired(CustomOrderChatService::GRANT_COOKIE);
        $this->assertDatabaseMissing('customer_chat_grants', $grantAttributes);

        $this->getJson(route('customer.chat.poll', ['thread_id' => $thread->id]))
            ->assertForbidden()
            ->assertJsonPath('reason', 'session_expired')
            ->assertJsonPath('retryable', false);
    }

    public function test_changed_pin_invalidates_existing_cookie_grant_until_reverified(): void
    {
        $order = Order::factory()->custom()->create([
            'kode_pesanan' => 'ORD-20261130-4006',
            'nomor_wa' => '081234567890',
            'nama_pemesan' => 'Pembeli Setia',
            'chat_pin' => Hash::make('123456'),
        ]);

        $verification = $this->post(route('customer.chat.verify-order'), [
            'customer_phone' => '081234567890',
            'order_code' => $order->kode_pesanan,
            'chat_pin' => '123456',
        ])->assertRedirect(route('customer.chat.index'));

        $grantCookie = $verification->getCookie(CustomOrderChatService::GRANT_COOKIE);
        $this->assertNotNull($grantCookie);
        $grantToken = $grantCookie->getValue();
        $this->withCookie(CustomOrderChatService::GRANT_COOKIE, $grantToken);
        $this->withCredentials();

        $thread = ChatThread::where('order_code', $order->kode_pesanan)->firstOrFail();
        $order->update(['chat_pin' => Hash::make('654321')]);

        $this->getJson(route('customer.chat.poll', ['thread_id' => $thread->id]))
            ->assertForbidden()
            ->assertJsonPath('reason', 'session_mismatch')
            ->assertJsonPath('retryable', true);

        $reverification = $this->post(route('customer.chat.verify-order'), [
            'customer_phone' => '081234567890',
            'order_code' => $order->kode_pesanan,
            'chat_pin' => '654321',
        ])->assertRedirect(route('customer.chat.index'));

        $renewedCookie = $reverification->getCookie(CustomOrderChatService::GRANT_COOKIE);
        $this->assertNotNull($renewedCookie);
        $this->assertSame($grantToken, $renewedCookie->getValue());

        $this->getJson(route('customer.chat.poll', ['thread_id' => $thread->id]))->assertOk();
    }

    public function test_csrf_refresh_after_session_invalidation_does_not_require_pin(): void
    {
        $order = Order::factory()->custom()->create([
            'kode_pesanan' => 'ORD-20261130-4007',
            'nomor_wa' => '081234567890',
            'nama_pemesan' => 'Pembeli Setia',
            'chat_pin' => Hash::make('123456'),
        ]);

        $verification = $this->post(route('customer.chat.verify-order'), [
            'customer_phone' => '081234567890',
            'order_code' => $order->kode_pesanan,
            'chat_pin' => '123456',
        ])->assertRedirect(route('customer.chat.index'));

        $grantCookie = $verification->getCookie(CustomOrderChatService::GRANT_COOKIE);
        $this->assertNotNull($grantCookie);
        $this->withCookie(CustomOrderChatService::GRANT_COOKIE, $grantCookie->getValue());
        $this->withCredentials();

        $thread = ChatThread::where('order_code', $order->kode_pesanan)->firstOrFail();
        $this->get(route('customer.chat.index'))->assertOk();

        $staleToken = session()->token();
        session()->invalidate();
        session()->regenerateToken();

        $this->app->instance('env', 'production');

        $this->postJson(route('customer.chat.send'), [
            'thread_id' => $thread->id,
            'message' => 'Pesan dengan CSRF lama',
        ], ['X-CSRF-TOKEN' => $staleToken])->assertStatus(419);

        $this->assertDatabaseMissing('chat_messages', ['message' => 'Pesan dengan CSRF lama']);

        $this->get(route('customer.chat.index'))->assertOk();
        $freshToken = session()->token();

        $response = $this->postJson(route('customer.chat.send'), [
            'thread_id' => $thread->id,
            'message' => 'Pesan setelah CSRF diperbarui',
        ], ['X-CSRF-TOKEN' => $freshToken])->assertOk();

        $this->assertDatabaseHas('chat_messages', [
            'id' => $response->json('message.id'),
            'message' => 'Pesan setelah CSRF diperbarui',
        ]);

        $this->app->instance('env', 'testing');
    }

    public function test_staff_chat_renders_mobile_safe_headers_and_scroll_containers(): void
    {
        $staff = User::factory()->create([
            'name' => 'test',
            'role' => 'staff',
            'can_chat' => true,
        ]);

        $order = Order::factory()->custom()->create([
            'kode_pesanan' => 'ORD-20261130-7311',
            'nama_pemesan' => 'hali',
            'nomor_wa' => '111111111100',
            'status' => StatusPesanan::Batal,
            'total_harga' => 55000,
        ]);

        OrderItem::factory()->custom()->for($order)->create([
            'jumlah' => 1,
            'subtotal' => 55000,
        ]);

        $thread = ChatThread::create([
            'customer_name' => 'hali',
            'customer_phone' => '111111111100',
            'thread_type' => 'order',
            'order_code' => $order->kode_pesanan,
            'unread_admin_count' => 1,
        ]);

        $response = $this->actingAs($staff)
            ->get(route('staff.chat.index', ['thread_id' => $thread->id]))
            ->assertOk();

        $response->assertSee('Live Polling', false)
            ->assertSee('Menjawab sebagai: Staf - test', false)
            ->assertSee('Terkait Pesanan: #ORD-20261130-7311', false)
            ->assertSee('Status: Dibatalkan', false)
            ->assertSee('1 item (1 pcs)', false)
            ->assertSee('Rp55.000', false);

        $response->assertSee('class="mb-3 flex flex-wrap items-center justify-between gap-x-3 gap-y-2 shrink-0"', false)
            ->assertSee('class="p-3 sm:px-5 sm:py-3.5 border-b border-stone-200 bg-white flex flex-wrap items-center justify-between gap-x-3 gap-y-2 shrink-0 shadow-2xs"', false)
            ->assertSee('class="w-full sm:w-auto text-right shrink-0"', false)
            ->assertSee('class="flex flex-wrap items-center gap-x-2 gap-y-0.5 text-[11px] text-stone-500 font-mono min-w-0"', false)
            ->assertSee('class="px-4 py-2.5 border-b border-stone-200 bg-[#FAF2EE]/60 flex flex-wrap items-center justify-between gap-x-2.5 gap-y-2 text-xs shrink-0"', false);

        $response->assertSee('<html lang="id" class="h-dvh overflow-hidden lg:h-auto lg:overflow-visible">', false)
            ->assertSee('class="bg-[#FAF2EE] text-stone-800 antialiased h-full lg:h-auto flex flex-col lg:flex-row overflow-hidden lg:overflow-visible"', false)
            ->assertSee('class="flex-1 min-h-0 min-w-0 p-3 sm:p-5 lg:p-6 flex flex-col overflow-hidden lg:h-screen"', false)
            ->assertSee('class="flex-1 bg-white rounded-2xl shadow-xs border border-stone-200/80 flex overflow-hidden min-h-0"', false)
            ->assertSee('class="flex-1 flex flex-col min-w-0 min-h-0 flex"', false)
            ->assertSee('id="threadListContainer" class="flex-1 overflow-y-auto overflow-x-hidden overscroll-contain divide-y divide-stone-100 chat-scroll"', false)
            ->assertSee('id="adminChatMessagesContainer" class="flex-1 overflow-y-auto overflow-x-hidden overscroll-contain p-4 sm:p-5 space-y-3 bg-[#FAF2EE]/30 chat-scroll"', false)
            ->assertSee('id="adminMessagesList" class="space-y-3 min-w-0 max-w-full"', false);
    }

    public function test_staff_chat_mobile_drawer_lists_threads_and_switches_sessions(): void
    {
        $staff = User::factory()->create([
            'name' => 'test',
            'role' => 'staff',
            'can_chat' => true,
        ]);

        $activeOrder = Order::factory()->custom()->create([
            'kode_pesanan' => 'ORD-20261130-7311',
            'nama_pemesan' => 'hali',
            'nomor_wa' => '111111111100',
            'status' => StatusPesanan::Proses,
            'total_harga' => 55000,
        ]);

        $activeThread = ChatThread::create([
            'customer_name' => 'hali',
            'customer_phone' => '111111111100',
            'thread_type' => 'order',
            'order_code' => $activeOrder->kode_pesanan,
            'last_message_at' => now()->subMinute(),
        ]);

        ChatMessage::create([
            'thread_id' => $activeThread->id,
            'sender_type' => 'customer',
            'sender_name' => 'hali',
            'message' => 'Pesan aktif',
        ]);

        $otherOrder = Order::factory()->custom()->create([
            'kode_pesanan' => 'ORD-20261130-9999',
            'nama_pemesan' => 'Dewi',
            'nomor_wa' => '081233334444',
            'status' => StatusPesanan::Pending,
            'total_harga' => 75000,
        ]);

        $otherThread = ChatThread::create([
            'customer_name' => 'Dewi',
            'customer_phone' => '081233334444',
            'thread_type' => 'order',
            'order_code' => $otherOrder->kode_pesanan,
            'unread_admin_count' => 3,
            'last_message_at' => now(),
        ]);

        ChatMessage::create([
            'thread_id' => $otherThread->id,
            'sender_type' => 'customer',
            'sender_name' => 'Dewi',
            'message' => 'Pesan untuk drawer',
        ]);

        $response = $this->actingAs($staff)
            ->get(route('staff.chat.index', ['thread_id' => $activeThread->id]))
            ->assertOk();

        $response->assertSee('id="mobileThreadDrawerOpen"', false)
            ->assertSee('id="mobileThreadDrawerBackdrop"', false)
            ->assertSee('id="mobileThreadDrawer"', false)
            ->assertSee('fixed inset-y-0 left-0 z-50 w-[88vw] max-w-sm bg-white shadow-2xl flex flex-col -translate-x-full transition-transform duration-300 ease-in-out sm:hidden', false)
            ->assertSee("classList.remove('-translate-x-full')", false)
            ->assertSee("classList.add('translate-x-0')", false)
            ->assertSee('id="mobileThreadDrawerClose"', false)
            ->assertSee('id="mobileThreadListContainer" class="flex-1 min-h-0 overflow-y-auto overflow-x-hidden overscroll-contain divide-y divide-stone-100 chat-scroll"', false)
            ->assertSee('Semua Percakapan', false)
            ->assertSee('Dewi', false)
            ->assertSee('081233334444', false)
            ->assertSee('#ORD-20261130-9999', false)
            ->assertSee('Pending', false)
            ->assertSee('Pesan untuk drawer', false);

        $html = (string) $response->getContent();
        $otherThreadUrl = route('staff.chat.index', ['thread_id' => $otherThread->id]);

        $this->assertSame(2, substr_count($html, 'Semua Percakapan'));
        $this->assertSame(2, substr_count($html, $otherThreadUrl));
        $this->assertMatchesRegularExpression('/thread-badge[^>]*>\s*3\s*<\/span>/', $html);
        $this->assertStringContainsString('openMobileThreadDrawer', $html);
        $this->assertStringContainsString('closeMobileThreadDrawer', $html);
        $this->assertStringContainsString('querySelectorAll(`.thread-item[data-thread-id="${t.id}"]`)', $html);
    }
}
