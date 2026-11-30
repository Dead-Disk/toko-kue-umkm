<?php

namespace App\Http\Middleware;

use App\Models\ChatThread;
use App\Models\Order;
use App\Services\CustomOrderChatService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureCustomerChatAccess
{
    public function __construct(public CustomOrderChatService $chatService) {}

    /**
     * Lindungi rute dan endpoint ruang chat pembeli agar tidak dapat diakses
     * tanpa session verifikasi yang valid.
     *
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $grantToken = $this->chatService->grantTokenFromRequest($request);

        // 1. Akses URL langsung ruang chat pesanan (/customer/chat/pesanan/{kode_pesanan})
        $routeOrderCode = $request->route('kode_pesanan');
        if (is_string($routeOrderCode) && $routeOrderCode !== '') {
            $trimmedCode = trim($routeOrderCode);
            $order = Order::where('kode_pesanan', $trimmedCode)->first()
                ?? Order::whereRaw('LOWER(kode_pesanan) = ?', [strtolower($trimmedCode)])->first();

            // Pesanan reguler tidak memiliki ruang chat sama sekali.
            abort_if($order !== null && ! $order->hasChatRoom(), 404);

            if (! $order || ! $this->chatService->hasVerifiedOrderAccess($order->kode_pesanan, $grantToken)) {
                $targetCode = $order?->kode_pesanan ?? strtoupper($trimmedCode);
                session(['customer_chat_intended_order' => $targetCode]);

                return redirect()
                    ->route('customer.chat.index', [
                        'mode' => 'order',
                        'order' => $targetCode,
                    ])
                    ->withErrors([
                        'verification' => 'Akses ditahan. Silakan verifikasi Kode Pesanan, Nomor WhatsApp, dan PIN untuk membuka ruang chat pesanan ini.',
                    ]);
            }

            // Session sudah valid — pastikan thread ada (idempoten), lalu lanjutkan.
            // Tidak perlu memanggil grantOrderChatSession() lagi; session telah terverifikasi
            // sebelumnya melalui verifyOrder() dan tidak boleh di-refresh tanpa PIN ulang.
            $thread = ChatThread::firstOrCreate(
                ['order_code' => $order->kode_pesanan],
                [
                    'customer_name' => $order->nama_pemesan,
                    'customer_phone' => ChatThread::normalizePhone($order->nomor_wa),
                    'thread_type' => 'order',
                    'unread_admin_count' => 0,
                    'unread_customer_count' => 0,
                    'last_message_at' => now(),
                ]
            );

            // Halaman yang dibuka dan endpoint polling wajib memakai thread yang sama.
            $this->chatService->activateOrderThread($thread, $order);

            return $next($request);
        }

        // 2. Endpoint chat aktif (send, poll, add item, attachment)
        // Halaman chat mengirim thread_id (dan token untuk inquiry) agar endpoint
        // memakai thread yang sedang dibuka, bukan thread aktif terakhir di session.
        $requestedThreadId = $this->requestedThreadId($request);
        $thread = $this->chatService->resolveAccessibleChatThread(
            $requestedThreadId,
            $this->requestedThreadToken($request),
            $grantToken
        );

        if (! $thread) {
            return $this->denyAccess($request, grantToken: $grantToken);
        }

        if ($thread->thread_type === 'order' && filled($thread->order_code)) {
            $order = Order::where('kode_pesanan', $thread->order_code)->first();

            if ($order === null || ! $order->hasChatRoom()) {
                return $this->denyAccess(
                    $request,
                    $thread->order_code,
                    'Ruang chat hanya tersedia untuk pesanan custom cake. Pesanan kue reguler tidak memiliki ruang chat.',
                    $grantToken
                );
            }
        }

        return $next($request);
    }

    private function requestedThreadId(Request $request): ?int
    {
        $raw = $request->query('thread_id', $request->input('thread_id'));

        return is_scalar($raw) && (int) $raw > 0 ? (int) $raw : null;
    }

    private function requestedThreadToken(Request $request): ?string
    {
        $raw = $request->query('thread_token', $request->input('thread_token'));

        return is_string($raw) && $raw !== '' ? $raw : null;
    }

    private function denyAccess(Request $request, ?string $orderCode = null, ?string $message = null, ?string $grantToken = null): Response
    {
        $payload = $this->chatService->accessDeniedPayload($message, $orderCode, $grantToken);

        if ($request->expectsJson() || $request->is('customer/chat/send') || $request->is('customer/chat/poll') || $request->is('customer/chat/items')) {
            return response()->json($payload, 403);
        }

        return redirect()
            ->to($payload['redirect_url'])
            ->withErrors([
                'verification' => $payload['error'],
            ]);
    }
}
