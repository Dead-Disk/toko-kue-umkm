<?php

namespace App\Http\Controllers;

use App\Enums\StatusPesanan;
use App\Enums\TipePesanan;
use App\Models\ActivityLog;
use App\Models\ChatThread;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Services\CustomOrderChatService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class AdminOrderController extends PanelController
{
    /**
     * Filter tab di atas tabel: parameter ?status= => nilai status yang ditampilkan.
     *
     * @var array<string, list<string>>
     */
    private const FILTER_STATUS = [
        'pending' => ['pending'],
        'proses' => ['proses'],
        'selesai' => ['selesai'],
        'ditolak' => ['ditolak'],
        'batal' => ['batal'],
        'expired' => ['expired'],
        'ditolak-batal' => ['ditolak', 'batal'],
    ];

    public function __construct(public CustomOrderChatService $chatService) {}

    /**
     * Daftar pesanan masuk dari pembeli, bisa difilter lewat ?status=, ?type=, ?search=, ?metode_pembayaran=, dan ?start_date=/&end_date=.
     */
    public function index(Request $request): View
    {
        $this->chatService->expireStaleCustomOrders();
        $status = $request->query('status');
        $filter = is_string($status) && array_key_exists($status, self::FILTER_STATUS) ? $status : null;

        $type = $request->query('type');
        $filterTipe = is_string($type) ? TipePesanan::tryFrom($type) : null;

        $orders = Order::with(['items.product'])
            ->withCount('items')
            ->when($request->filled('search'), function ($query) use ($request): void {
                $search = (string) $request->input('search');
                $query->where(function ($q) use ($search): void {
                    $q->where('nama_pemesan', 'like', "%{$search}%")
                        ->orWhere('kode_pesanan', 'like', "%{$search}%")
                        ->orWhere('nomor_wa', 'like', "%{$search}%");
                });
            })
            ->when($request->filled('metode_pembayaran'), function ($query) use ($request): void {
                $query->where('metode_pembayaran', $request->input('metode_pembayaran'));
            })
            ->when($request->start_date, fn ($query) => $query->whereDate('created_at', '>=', $request->start_date))
            ->when($request->end_date, fn ($query) => $query->whereDate('created_at', '<=', $request->end_date));

        if ($filter !== null) {
            $orders->whereIn('status', self::FILTER_STATUS[$filter]);
        }

        if ($filterTipe !== null) {
            $orders->where('tipe_pesanan', $filterTipe);
        }

        $totalPesanan = Order::count();
        $pesananBaru = Order::where('status', StatusPesanan::Pending)->count();
        $pesananProses = Order::where('status', StatusPesanan::Proses)->count();
        $pesananSelesai = Order::where('status', StatusPesanan::Selesai)->count();

        return $this->panelView('order.index', [
            'orders' => $orders->latest()->get(),
            'filter' => $filter,
            'filterTipe' => $filterTipe,
            'totalPesanan' => $totalPesanan,
            'pesananBaru' => $pesananBaru,
            'pesananProses' => $pesananProses,
            'pesananSelesai' => $pesananSelesai,
        ]);
    }

    /**
     * Ubah status pesanan: terima (potong stok), tolak, selesaikan, atau batalkan (kembalikan stok).
     */
    public function updateStatus(Request $request, Order $order): RedirectResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::enum(StatusPesanan::class)],
        ]);

        $statusBaru = StatusPesanan::from($data['status']);
        $statusLama = $order->status;

        // Stok dipotong sekali saat pesanan diterima (pending -> proses) dan
        // dikembalikan sekali saat pesanan yang sedang diproses dibatalkan.
        $pesanError = DB::transaction(function () use ($order, $statusLama, $statusBaru): ?string {
            if ($statusBaru === StatusPesanan::Proses && $statusLama === StatusPesanan::Pending) {
                if ($order->tipe_pesanan === TipePesanan::Custom) {
                    $this->chatService->approveCustomDiscussion($order);

                    return null;
                }

                return $this->terimaPesanan($order);
            }

            if ($statusBaru === StatusPesanan::Batal && $order->hasChatRoom()) {
                $this->chatService->cancelDiscussion($order);

                return null;
            }

            $updatePayload = ['status' => $statusBaru];

            if ($statusBaru === StatusPesanan::Batal) {
                // Pesanan reguler tidak memiliki ruang chat, jadi pembatalan
                // diproses seperti perubahan status biasa + pengembalian stok.
                if ($statusLama === StatusPesanan::Proses) {
                    $this->kembalikanStok($order);
                }

                $updatePayload['cancelled_at'] = now();
                $updatePayload['expires_at'] = null;
            } elseif ($statusBaru === StatusPesanan::Ditolak) {
                $updatePayload['cancelled_at'] = now();
                $updatePayload['expires_at'] = null;
            } elseif ($statusBaru === StatusPesanan::Selesai) {
                $updatePayload['expires_at'] = null;
            }

            $order->update($updatePayload);

            if ($order->hasChatRoom() && ($thread = ChatThread::where('order_code', $order->kode_pesanan)->first())) {
                $threadStatus = match ($statusBaru) {
                    StatusPesanan::Selesai => 'completed',
                    StatusPesanan::Ditolak => 'cancelled',
                    StatusPesanan::Expired => 'expired',
                    StatusPesanan::Proses => 'approved',
                    default => $thread->status,
                };
                $thread->update([
                    'status' => $threadStatus,
                    'closed_at' => in_array($statusBaru, [StatusPesanan::Ditolak, StatusPesanan::Expired, StatusPesanan::Selesai], true) ? now() : null,
                ]);
            }

            return null;
        });

        if ($pesanError !== null) {
            return $this->panelRedirect('pesanan.index', array_filter($request->only(['status', 'start_date', 'end_date'])))
                ->withErrors(['status' => $pesanError]);
        }

        ActivityLog::record(
            'ubah',
            'Mengubah status pesanan #'.$order->kode_pesanan.' ('.$order->nama_pemesan.') menjadi '.$statusBaru->label(),
            $order
        );

        return $this->panelRedirect('pesanan.index')
            ->with('success', 'Status pesanan '.$order->kode_pesanan.' berhasil diperbarui.');
    }

    /**
     * Soft delete pesanan (dihapus dari daftar, baris tetap ada di database).
     */
    public function destroy(Request $request, Order $order): RedirectResponse
    {
        ActivityLog::record(
            'hapus',
            'Menghapus pesanan #'.$order->kode_pesanan.' ('.$order->nama_pemesan.')',
            $order
        );

        $order->delete();

        return $this->panelRedirect('pesanan.index', array_filter($request->only(['status', 'start_date', 'end_date'])))
            ->with('success', 'Pesanan '.$order->kode_pesanan.' berhasil dihapus.');
    }

    /**
     * Kirim file bukti pembayaran dari private storage. Hanya admin/staf yang login.
     */
    public function viewBuktiPembayaran(Order $order): BinaryFileResponse
    {
        return $this->privateFileResponse($order->bukti_pembayaran);
    }

    /**
     * Kirim foto referensi custom cake dari private storage. Hanya admin/staf yang login.
     */
    public function viewCustomPhoto(Order $order, int $photo = 1): BinaryFileResponse
    {
        abort_unless($photo >= 1, 404);

        $customPhotos = $order->items
            ->flatMap(fn (OrderItem $item): array => array_values(array_filter([
                $item->foto_referensi,
                $item->foto_referensi_kedua,
                ...($item->foto_referensi_tambahan ?? []),
            ])))
            ->values();

        return $this->privateFileResponse($customPhotos[$photo - 1] ?? null);
    }

    /**
     * Baca file dari disk private ('local'), 404 bila path kosong/tidak ada.
     */
    private function privateFileResponse(?string $path): BinaryFileResponse
    {
        abort_if($path === null || ! Storage::disk('local')->exists($path), 404);

        return response()->file(Storage::disk('local')->path($path));
    }

    /**
     * Terima pesanan: potong stok semua item reguler bila stoknya mencukupi.
     * Cek dilakukan untuk semua item dulu, baru dipotong, supaya tidak ada stok
     * yang terpotong sebagian bila salah satu item kurang.
     *
     * @return string|null pesan error bila stok tidak mencukupi, null bila berhasil
     */
    private function terimaPesanan(Order $order): ?string
    {
        $potongan = [];

        foreach ($order->items as $item) {
            if ($item->product_id === null) {
                continue;
            }

            // Produk soft-deleted ikut diperiksa agar angka stoknya tetap konsisten bila di-restore.
            $product = Product::withTrashed()->lockForUpdate()->find($item->product_id);

            if ($product === null) {
                continue;
            }

            if ($product->stok < $item->jumlah) {
                return 'Stok produk tidak mencukupi!';
            }

            $potongan[] = [$product, $item->jumlah];
        }

        foreach ($potongan as [$product, $jumlah]) {
            $product->decrement('stok', $jumlah);
        }

        $order->update(['status' => StatusPesanan::Proses]);

        return null;
    }

    /**
     * Kembalikan stok semua produk pada pesanan.
     */
    private function kembalikanStok(Order $order): void
    {
        $order->items->each(function (OrderItem $item): void {
            $item->product()->withTrashed()->first()?->increment('stok', $item->jumlah);
        });
    }
}
