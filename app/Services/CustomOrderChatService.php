<?php

namespace App\Services;

use App\Enums\StatusPesanan;
use App\Enums\TipePesanan;
use App\Models\CakeOption;
use App\Models\ChatMessage;
use App\Models\ChatThread;
use App\Models\CustomerChatGrant;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\StoreSetting;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class CustomOrderChatService
{
    public const MAX_CUSTOM_QUANTITY = 5;

    public const GRANT_COOKIE = 'customer_chat_grant_token';

    public const GRANT_COOKIE_MINUTES = 43200;

    /**
     * Kumpulkan seluruh nomor HP penjual/admin/konfigurasi toko dalam format ternormalisasi.
     *
     * @return list<string>
     */
    public function getBlacklistedSellerPhones(): array
    {
        $rawPhones = collect();

        $rawPhones = $rawPhones->merge(
            StoreSetting::query()->whereNotNull('store_phone')->pluck('store_phone')
        );

        $rawPhones = $rawPhones->merge(
            User::query()
                ->whereIn('role', ['owner', 'admin', 'staff'])
                ->whereNotNull('phone')
                ->pluck('phone')
        );

        $rawPhones = $rawPhones->merge((array) config('custom_order.seller_phones', []));

        return $rawPhones
            ->map(static fn (mixed $phone): string => ChatThread::normalizePhone(is_string($phone) ? $phone : null))
            ->filter(static fn (string $phone): bool => $phone !== '')
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Periksa apakah nomor HP termasuk nomor penjual/admin yang diblacklist.
     */
    public function isSellerPhone(?string $phone): bool
    {
        $normalized = ChatThread::normalizePhone($phone);
        if ($normalized === '') {
            return false;
        }

        return in_array($normalized, $this->getBlacklistedSellerPhones(), true);
    }

    /**
     * Kedaluwarsakan seluruh pesanan custom pending yang sudah melewati batas waktu diskusi.
     */
    public function expireStaleCustomOrders(?string $normalizedPhone = null, ?int $onlyOrderId = null): int
    {
        $expiryHours = (int) config('custom_order.expiry_hours', 24);
        $fallbackCutoff = now()->subHours(max(1, $expiryHours));

        $candidateIds = Order::query()
            ->where('tipe_pesanan', TipePesanan::Custom)
            ->where('status', StatusPesanan::Pending)
            ->whereNull('acc_at')
            ->when($normalizedPhone !== null && $normalizedPhone !== '', function ($query) use ($normalizedPhone): void {
                $query->where('nomor_wa_normalized', $normalizedPhone);
            })
            ->when($onlyOrderId !== null, function ($query) use ($onlyOrderId): void {
                $query->where('id', $onlyOrderId);
            })
            ->where(function ($query) use ($fallbackCutoff): void {
                $query->where(function ($q): void {
                    $q->whereNotNull('expires_at')->where('expires_at', '<=', now());
                })->orWhere(function ($q) use ($fallbackCutoff): void {
                    $q->whereNull('expires_at')->where('created_at', '<=', $fallbackCutoff);
                });
            })
            ->pluck('id');

        if ($candidateIds->isEmpty()) {
            return 0;
        }

        $expiredCount = 0;

        foreach ($candidateIds as $orderId) {
            DB::transaction(function () use ($orderId, $expiryHours, &$expiredCount): void {
                $order = Order::query()->lockForUpdate()->find($orderId);

                if (! $order || ! $order->isCustomPastDue($expiryHours)) {
                    return;
                }

                $now = now();
                $reason = 'Diskusi pesanan custom kedaluwarsa otomatis karena melewati batas waktu konfirmasi.';

                $order->update([
                    'status' => StatusPesanan::Expired,
                    'expired_at' => $now,
                    'cancel_reason' => $reason,
                ]);

                $thread = ChatThread::where('order_code', $order->kode_pesanan)->first();
                if ($thread) {
                    $thread->update([
                        'status' => 'expired',
                        'closed_at' => $now,
                        'last_message_at' => $now,
                    ]);

                    ChatMessage::create([
                        'thread_id' => $thread->id,
                        'sender_type' => 'system',
                        'sender_id' => null,
                        'sender_name' => 'Sistem',
                        'message' => "⏰ Pesanan custom #{$order->kode_pesanan} telah kedaluwarsa otomatis karena melewati batas waktu diskusi. Kunci nomor HP Anda telah dibuka kembali sehingga Anda dapat membuat pesanan baru.",
                        'is_read' => false,
                    ]);

                    $thread->increment('unread_customer_count');
                }

                $expiredCount++;
            });
        }

        return $expiredCount;
    }

    /**
     * Jalankan pengecekan kedaluwarsa untuk satu pesanan tertentu jika sudah melewati batas waktu.
     */
    public function expireIfPastDue(Order $order): bool
    {
        if (! $order->isCustomPastDue()) {
            return false;
        }

        $expired = $this->expireStaleCustomOrders(onlyOrderId: $order->id) > 0;

        if ($expired) {
            $order->refresh();
        }

        return $expired;
    }

    /**
     * Cari pesanan custom aktif (belum ACC 100%, belum selesai, belum batal/ditolak/expired) untuk nomor HP tertentu.
     */
    public function findActiveCustomOrderForPhone(?string $phone): ?Order
    {
        $normalized = ChatThread::normalizePhone($phone);
        if ($normalized === '') {
            return null;
        }

        $this->expireStaleCustomOrders($normalized);

        return Order::query()
            ->where('tipe_pesanan', TipePesanan::Custom)
            ->where('status', StatusPesanan::Pending)
            ->whereNull('acc_at')
            ->where('nomor_wa_normalized', $normalized)
            ->latest('id')
            ->first();
    }

    /**
     * Tambahkan item kue kustom baru ke dalam pesanan custom aktif melalui ruang chat.
     *
     * @param  array{cake_option_id: int, base_product_id?: int|null, jumlah: int, deskripsi_custom: string}  $data
     * @param  list<UploadedFile>  $photos
     * @return array{order: Order, item: OrderItem, message: ChatMessage}
     */
    public function addCustomItemToOrder(
        Order $order,
        ChatThread $thread,
        array $data,
        array $photos = []
    ): array {
        $photoPaths = [];
        foreach ($photos as $photo) {
            $storedPath = $photo->store('custom_cakes', 'local');
            if (! is_string($storedPath)) {
                throw new RuntimeException('Gagal menyimpan foto referensi kue custom.');
            }
            $photoPaths[] = $storedPath;
        }

        try {
            return DB::transaction(function () use ($order, $thread, $data, $photoPaths): array {
                $lockedOrder = Order::query()->lockForUpdate()->findOrFail($order->id);

                if ($lockedOrder->isCustomPastDue()) {
                    $this->expireIfPastDue($lockedOrder);
                    throw ValidationException::withMessages([
                        'order' => 'Diskusi pesanan ini telah kedaluwarsa. Silakan buat pesanan custom baru.',
                    ]);
                }

                if (! $lockedOrder->isCustomActive()) {
                    throw ValidationException::withMessages([
                        'order' => 'Pesanan custom ini sudah difinalisasi atau ditutup sehingga tidak dapat menambah item baru.',
                    ]);
                }

                $cakeOption = CakeOption::with('category')->findOrFail((int) $data['cake_option_id']);
                $baseProduct = ! empty($data['base_product_id'])
                    ? Product::find((int) $data['base_product_id'])
                    : null;

                $jumlah = (int) $data['jumlah'];
                $hargaAcuan = $baseProduct?->harga ?? $cakeOption->harga_dasar;
                $subtotal = $hargaAcuan * $jumlah;

                $item = $lockedOrder->items()->create([
                    'product_id' => $baseProduct?->id,
                    'jumlah' => $jumlah,
                    'subtotal' => $subtotal,
                    'deskripsi_custom' => $data['deskripsi_custom'],
                    'foto_referensi' => $photoPaths[0] ?? null,
                    'foto_referensi_kedua' => $photoPaths[1] ?? null,
                    'foto_referensi_tambahan' => array_values(array_slice($photoPaths, 2)),
                    'ukuran_kue' => $cakeOption->label(),
                ]);

                $newTotal = (int) $lockedOrder->items()->sum('subtotal');
                $expiryHours = (int) config('custom_order.expiry_hours', 24);

                $lockedOrder->update([
                    'total_harga' => $newTotal,
                    'expires_at' => now()->addHours(max(1, $expiryHours)),
                ]);

                $categoryName = $cakeOption->category?->nama_kategori ?? 'Kue Custom';
                $productName = $baseProduct ? $baseProduct->nama_kue : '-';
                $formattedSubtotal = 'Rp '.number_format($subtotal, 0, ',', '.');
                $formattedTotal = 'Rp '.number_format($newTotal, 0, ',', '.');

                $messageText = "➕ *[Tambah Item Kue Custom - {$lockedOrder->kode_pesanan}]*\n\n"
                    ."• *Kategori:* {$categoryName}\n"
                    ."• *Produk Acuan:* {$productName}\n"
                    ."• *Varian/Ukuran:* {$cakeOption->label()}\n"
                    ."• *Jumlah:* {$jumlah} pcs\n"
                    ."• *Deskripsi Request:* {$data['deskripsi_custom']}\n"
                    ."• *Estimasi Item:* {$formattedSubtotal}\n"
                    ."💰 *Estimasi Total Pesanan Sekarang:* {$formattedTotal}";

                $chatMessage = ChatMessage::create([
                    'thread_id' => $thread->id,
                    'sender_type' => 'customer',
                    'sender_id' => null,
                    'sender_name' => $lockedOrder->nama_pemesan,
                    'message' => $messageText,
                    'attachment_path' => $photoPaths[0] ?? null,
                    'is_read' => false,
                ]);

                $thread->increment('unread_admin_count');
                $thread->update(['last_message_at' => now()]);

                return [
                    'order' => $lockedOrder->fresh(['items.product']),
                    'item' => $item,
                    'message' => $chatMessage,
                ];
            });
        } catch (\Throwable $e) {
            foreach ($photoPaths as $photoPath) {
                if (Storage::disk('local')->exists($photoPath)) {
                    Storage::disk('local')->delete($photoPath);
                }
            }

            throw $e;
        }
    }

    /**
     * Tandai pesanan custom sebagai ACC 100% (status -> proses), melepaskan kunci nomor HP.
     */
    public function approveCustomDiscussion(Order $order, ?ChatThread $thread = null): Order
    {
        return DB::transaction(function () use ($order, $thread): Order {
            $lockedOrder = Order::query()->lockForUpdate()->findOrFail($order->id);

            $lockedOrder->update([
                'status' => StatusPesanan::Proses,
                'acc_at' => $lockedOrder->acc_at ?? now(),
                'expires_at' => null,
                'cancel_reason' => null,
            ]);

            $targetThread = $lockedOrder->hasChatRoom()
                ? ($thread ?? ChatThread::where('order_code', $lockedOrder->kode_pesanan)->first())
                : null;
            if ($targetThread) {
                $targetThread->update([
                    'status' => 'approved',
                    'closed_at' => null,
                    'last_message_at' => now(),
                ]);

                ChatMessage::create([
                    'thread_id' => $targetThread->id,
                    'sender_type' => 'system',
                    'sender_id' => null,
                    'sender_name' => 'Sistem',
                    'message' => "✅ Pesanan #{$lockedOrder->kode_pesanan} telah di-ACC 100% oleh penjual dan mulai diproses. Nomor HP Anda kini bebas digunakan kembali untuk pesanan baru jika diperlukan.",
                    'is_read' => false,
                ]);

                $targetThread->increment('unread_customer_count');
            }

            return $lockedOrder->fresh();
        });
    }

    /**
     * Batalkan diskusi pesanan oleh penjual dan lepaskan kunci nomor HP.
     */
    public function cancelDiscussion(Order $order, ?ChatThread $thread = null, ?string $reason = null): Order
    {
        return DB::transaction(function () use ($order, $thread, $reason): Order {
            $lockedOrder = Order::query()->lockForUpdate()->findOrFail($order->id);
            $statusLama = $lockedOrder->status;
            $finalReason = filled($reason) ? trim($reason) : 'Diskusi pesanan dibatalkan oleh penjual.';

            $lockedOrder->update([
                'status' => StatusPesanan::Batal,
                'cancelled_at' => now(),
                'expires_at' => null,
                'cancel_reason' => $finalReason,
            ]);

            if ($statusLama === StatusPesanan::Proses) {
                $lockedOrder->items()->each(function (OrderItem $item): void {
                    $item->product()->withTrashed()->first()?->increment('stok', $item->jumlah);
                });
            }

            $targetThread = $lockedOrder->hasChatRoom()
                ? ($thread ?? ChatThread::where('order_code', $lockedOrder->kode_pesanan)->first())
                : null;
            if ($targetThread) {
                $targetThread->update([
                    'status' => 'cancelled',
                    'closed_at' => now(),
                    'last_message_at' => now(),
                ]);

                ChatMessage::create([
                    'thread_id' => $targetThread->id,
                    'sender_type' => 'system',
                    'sender_id' => null,
                    'sender_name' => 'Sistem',
                    'message' => "❌ Diskusi pesanan #{$lockedOrder->kode_pesanan} telah dibatalkan oleh penjual ({$finalReason}). Kunci nomor HP Anda telah dilepas kembali.",
                    'is_read' => false,
                ]);

                $targetThread->increment('unread_customer_count');
            }

            return $lockedOrder->fresh();
        });
    }

    /**
     * Ambil token grant dari cookie browser. Cookie dienkripsi Laravel sehingga
     * nilainya hanya bisa berasal dari aplikasi ini.
     */
    public function grantTokenFromRequest(Request $request): ?string
    {
        $token = $request->cookie(self::GRANT_COOKIE);

        return is_string($token) && $token !== '' ? $token : null;
    }

    /**
     * Simpan izin akses chat pesanan ke cookie khusus dan database, lalu
     * sinkronkan session untuk kebutuhan tampilan. Token cookie yang sudah ada
     * dipertahankan agar izin order lain dalam satu browser tidak terputus.
     */
    public function grantOrderChatSession(ChatThread $thread, Order $order, string $normalizedPhone): void
    {
        $grantToken = $this->grantTokenFromRequest(request()) ?? Str::random(48);
        $this->queueGrantTokenCookie($grantToken);

        $pinFingerprint = filled($order->chat_pin)
            ? hash('sha256', (string) $order->chat_pin)
            : null;

        CustomerChatGrant::query()->updateOrCreate(
            [
                'token_hash' => $this->hashGrantToken($grantToken),
                'order_code' => $this->normalizedGrantOrderCode($order->kode_pesanan),
            ],
            [
                'thread_id' => $thread->id,
                'phone' => $normalizedPhone,
                'pin_fingerprint' => $pinFingerprint,
                'verified_at' => now(),
                'expires_at' => now()->addMinutes(self::GRANT_COOKIE_MINUTES),
            ]
        );

        $verifiedOrders = session('customer_verified_orders', []);
        if (! is_array($verifiedOrders)) {
            $verifiedOrders = [];
        }

        $verifiedOrders[$order->kode_pesanan] = [
            'thread_id' => $thread->id,
            'phone' => $normalizedPhone,
            'pin_fingerprint' => $pinFingerprint,
            'verified_at' => now()->timestamp,
        ];

        $payload = [
            'customer_active_thread_id' => $thread->id,
            'customer_verified_orders' => $verifiedOrders,
            'customer_chat_phone' => $normalizedPhone,
            'customer_chat_name' => $order->nama_pemesan,
            'customer_chat_order' => $order->kode_pesanan,
        ];

        if ($thread->plainAccessToken) {
            $payload['customer_plain_access_token'] = $thread->plainAccessToken;
        }

        session($payload);
    }

    /**
     * Periksa apakah browser pembeli memiliki izin akses valid ke ruang chat pesanan.
     * Cookie grant adalah sumber kebenaran utama; session lama tetap dipakai
     * sebagai fallback untuk browser yang verifikasi sebelum fitur ini ada.
     */
    public function hasVerifiedOrderAccess(string $orderCode, ?string $grantToken = null): bool
    {
        $trimmedCode = trim($orderCode);
        if ($trimmedCode === '') {
            return false;
        }

        $order = Order::where('kode_pesanan', $trimmedCode)->first()
            ?? Order::whereRaw('LOWER(kode_pesanan) = ?', [strtolower($trimmedCode)])->first();
        if (! $order || ! $order->hasChatRoom()) {
            return false;
        }

        $thread = ChatThread::where('order_code', $order->kode_pesanan)->first();
        if (! $thread) {
            return false;
        }

        $orderPhone = ChatThread::normalizePhone($order->nomor_wa);

        if ($this->matchesOrderGrant($grantToken, $order, $thread, $orderPhone)) {
            return true;
        }

        $verifiedOrders = session('customer_verified_orders', []);

        if (! is_array($verifiedOrders) || ! isset($verifiedOrders[$order->kode_pesanan])) {
            return false;
        }

        $grant = $verifiedOrders[$order->kode_pesanan];
        if (! is_array($grant)) {
            return false;
        }

        if (($grant['thread_id'] ?? null) !== $thread->id || ($grant['phone'] ?? null) !== $orderPhone) {
            return false;
        }

        if (filled($order->chat_pin)) {
            $expectedFingerprint = hash('sha256', (string) $order->chat_pin);

            return is_string($grant['pin_fingerprint'] ?? null)
                && hash_equals($expectedFingerprint, $grant['pin_fingerprint']);
        }

        return true;
    }

    /**
     * Periksa apakah session pembeli saat ini boleh mengakses thread tertentu.
     * Thread pesanan memakai izin PIN yang sudah terverifikasi; thread inquiry
     * memakai thread aktif/token rahasia yang dibuat saat percakapan dimulai.
     * Token dari halaman dipakai sebagai fallback agar tab lama tidak gagal
     * hanya karena token session sudah ditimpa oleh tab pesanan lain.
     */
    public function hasVerifiedThreadAccess(ChatThread $thread, ?string $pageToken = null, ?string $grantToken = null): bool
    {
        if ($thread->thread_type === 'order' && filled($thread->order_code)) {
            return $this->hasVerifiedOrderAccess($thread->order_code, $grantToken);
        }

        if ((int) session('customer_active_thread_id') === $thread->id) {
            return true;
        }

        $plainToken = $pageToken ?: session('customer_plain_access_token');

        return is_string($plainToken)
            && $plainToken !== ''
            && hash_equals((string) $thread->access_token, ChatThread::hashAccessToken($plainToken));
    }

    /**
     * Resolve thread yang sah untuk permintaan chat pembeli. Thread_id dari
     * halaman lebih diutamakan daripada thread aktif terakhir di session.
     */
    public function resolveAccessibleChatThread(?int $requestedThreadId, ?string $pageToken = null, ?string $grantToken = null): ?ChatThread
    {
        if ($requestedThreadId !== null && $requestedThreadId > 0) {
            $thread = ChatThread::find($requestedThreadId);
            if (! $thread || ! $this->hasVerifiedThreadAccess($thread, $pageToken, $grantToken)) {
                return null;
            }

            $this->syncActiveThread($thread->id);

            return $thread;
        }

        $sessionThreadId = (int) session('customer_active_thread_id', 0);
        if ($sessionThreadId <= 0) {
            $recoveredThread = $this->resolveRecentGrantThread($grantToken);

            return $recoveredThread;
        }

        $thread = ChatThread::find($sessionThreadId);
        if (! $thread || ! $this->hasVerifiedThreadAccess($thread, $pageToken, $grantToken)) {
            $recoveredThread = $this->resolveRecentGrantThread($grantToken);

            return $recoveredThread;
        }

        return $thread;
    }

    /**
     * Tulis thread aktif hanya jika benar-benar berubah. Polling tiap 3,5 detik
     * tidak perlu menimpa session setiap kali karena dapat memicu race antar tab.
     */
    public function syncActiveThread(int $threadId): void
    {
        if ((int) session('customer_active_thread_id', 0) !== $threadId) {
            session(['customer_active_thread_id' => $threadId]);
        }
    }

    /**
     * Samakan thread aktif di session dengan thread pesanan yang sedang dibuka
     * pembeli. Ini bukan pemberian izin baru — izin PIN sudah diverifikasi.
     */
    public function activateOrderThread(ChatThread $thread, Order $order): void
    {
        $this->syncActiveThread($thread->id);
        session([
            'customer_chat_phone' => ChatThread::normalizePhone($order->nomor_wa),
            'customer_chat_name' => $order->nama_pemesan,
            'customer_chat_order' => $order->kode_pesanan,
        ]);
    }

    /**
     * Apakah session pembeli masih menyimpan petunjuk verifikasi chat? Dipakai
     * untuk membedakan salah sinkron sesi (masih bisa dipulihkan) dari sesi yang
     * memang sudah habis dan wajib verifikasi ulang.
     */
    public function hasAnyCustomerChatSession(?string $grantToken = null): bool
    {
        if ($this->hasAnyCustomerChatGrant($grantToken)) {
            return true;
        }

        $verifiedOrders = session('customer_verified_orders', []);

        return (int) session('customer_active_thread_id', 0) > 0
            || filled(session('customer_plain_access_token'))
            || (is_array($verifiedOrders) && $verifiedOrders !== []);
    }

    /**
     * @return array{error: string, reason: string, retryable: bool, redirect_url: string}
     */
    public function accessDeniedPayload(?string $message = null, ?string $orderCode = null, ?string $grantToken = null): array
    {
        $retryable = $this->hasAnyCustomerChatSession($grantToken);

        return [
            'error' => $message ?? 'Sesi chat belum terverifikasi atau telah berakhir.',
            'reason' => $retryable ? 'session_mismatch' : 'session_expired',
            'retryable' => $retryable,
            'redirect_url' => route('customer.chat.index', array_filter([
                'mode' => $orderCode ? 'order' : null,
                'order' => $orderCode,
            ])),
        ];
    }

    /**
     * Hapus izin satu pesanan tanpa memutus izin order lain dalam cookie yang sama.
     */
    public function revokeOrderGrant(string $orderCode, ?string $grantToken = null): void
    {
        $trimmedCode = trim($orderCode);
        if ($trimmedCode === '') {
            return;
        }

        if (filled($grantToken)) {
            CustomerChatGrant::query()
                ->where('token_hash', $this->hashGrantToken($grantToken))
                ->where('order_code', $this->normalizedGrantOrderCode($trimmedCode))
                ->delete();
        }

        $verifiedOrders = session('customer_verified_orders', []);
        if (is_array($verifiedOrders)) {
            foreach (array_keys($verifiedOrders) as $verifiedOrderCode) {
                if (strcasecmp((string) $verifiedOrderCode, $trimmedCode) === 0) {
                    unset($verifiedOrders[$verifiedOrderCode]);
                }
            }

            session(['customer_verified_orders' => $verifiedOrders]);
        }
    }

    /**
     * Hapus seluruh tanda verifikasi chat dari session, cookie, dan database.
     */
    public function forgetCustomerChatSession(): void
    {
        $grantToken = $this->grantTokenFromRequest(request());

        if ($grantToken !== null) {
            CustomerChatGrant::query()
                ->where('token_hash', $this->hashGrantToken($grantToken))
                ->delete();
            Cookie::expire(self::GRANT_COOKIE, '/');
        }

        session()->forget([
            'customer_active_thread_id',
            'customer_plain_access_token',
            'customer_verified_phone',
            'customer_verified_order',
            'customer_verified_orders',
            'customer_chat_phone',
            'customer_chat_name',
            'customer_chat_order',
            'customer_chat_intended_order',
        ]);
    }

    /**
     * Pulihkan thread order terakhir yang masih memiliki grant sah, misalnya
     * setelah logout penjual meng-invalidate session browser yang sama.
     */
    public function resolveRecentGrantThread(?string $grantToken = null): ?ChatThread
    {
        if (blank($grantToken)) {
            return null;
        }

        $grants = CustomerChatGrant::query()
            ->where('token_hash', $this->hashGrantToken($grantToken))
            ->orderByDesc('verified_at')
            ->orderByDesc('id')
            ->limit(20)
            ->get();

        foreach ($grants as $grant) {
            if ($grant->expires_at?->isPast()) {
                continue;
            }

            if (! $this->hasVerifiedOrderAccess($grant->order_code, $grantToken)) {
                continue;
            }

            $thread = ChatThread::find($grant->thread_id);
            if ($thread) {
                return $thread;
            }
        }

        return null;
    }

    private function hashGrantToken(string $grantToken): string
    {
        return hash('sha256', $grantToken);
    }

    private function normalizedGrantOrderCode(string $orderCode): string
    {
        return strtoupper(trim($orderCode));
    }

    private function queueGrantTokenCookie(string $grantToken): void
    {
        Cookie::queue(
            self::GRANT_COOKIE,
            $grantToken,
            self::GRANT_COOKIE_MINUTES,
            '/',
            null,
            (bool) config('session.secure', false),
            true,
            false,
            'lax'
        );
    }

    private function hasAnyCustomerChatGrant(?string $grantToken): bool
    {
        if (blank($grantToken)) {
            return false;
        }

        return CustomerChatGrant::query()
            ->where('token_hash', $this->hashGrantToken($grantToken))
            ->where(function ($query): void {
                $query->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })
            ->exists();
    }

    private function matchesOrderGrant(?string $grantToken, Order $order, ChatThread $thread, string $orderPhone): bool
    {
        if (blank($grantToken)) {
            return false;
        }

        $grant = CustomerChatGrant::query()
            ->where('token_hash', $this->hashGrantToken($grantToken))
            ->where('order_code', $this->normalizedGrantOrderCode($order->kode_pesanan))
            ->first();

        if (! $grant || (int) $grant->thread_id !== $thread->id || $grant->phone !== $orderPhone) {
            return false;
        }

        if ($grant->expires_at?->isPast()) {
            return false;
        }

        if (filled($order->chat_pin)) {
            $expectedFingerprint = hash('sha256', (string) $order->chat_pin);

            return is_string($grant->pin_fingerprint)
                && hash_equals($expectedFingerprint, $grant->pin_fingerprint);
        }

        return $grant->pin_fingerprint === null;
    }
}
