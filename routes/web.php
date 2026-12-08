<?php

use App\Http\Controllers\AdminActivityLogController;
use App\Http\Controllers\AdminBannerController;
use App\Http\Controllers\AdminCategoryController;
use App\Http\Controllers\AdminChatController;
use App\Http\Controllers\AdminDashboardController;
use App\Http\Controllers\AdminOrderController;
use App\Http\Controllers\AdminProductController;
use App\Http\Controllers\AdminProfileController;
use App\Http\Controllers\AdminReportController;
use App\Http\Controllers\AdminSettingController;
use App\Http\Controllers\AdminStoreSettingController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\CartController;
use App\Http\Controllers\CashierController;
use App\Http\Controllers\CustomerChatController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ProductImageController;
use App\Http\Controllers\StaffCashierController;
use App\Http\Controllers\StaffCategoryController;
use App\Http\Controllers\StaffDashboardController;
use App\Http\Controllers\StaffOrderController;
use App\Http\Controllers\StaffProductController;
use App\Http\Controllers\StaffProductStockController;
use App\Http\Controllers\StaffProfileController;
use App\Http\Controllers\UserController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Pembeli (tanpa login)
|--------------------------------------------------------------------------
| Navigasi terpusat: halaman utama di '/', katalog produk di '/produk',
| dan halaman statis lain lewat '/p/{slug}' (mis. /p/tentang-kami).
*/
Route::get('/', [CustomerController::class, 'index'])->name('customer.index');
Route::get('/p/{slug}', [CustomerController::class, 'page'])
    ->where('slug', '[A-Za-z0-9\-]+')
    ->name('customer.page');

Route::get('/product-images/{path}', [ProductImageController::class, 'show'])
    ->where('path', 'products/.*')
    ->name('product-images.show');

/*
| Katalog produk & alur pemesanan reguler (tanpa login).
| Ready di atas, habis di bawah, lalu form pesan dan simpan pesanan.
*/
Route::prefix('produk')->name('customer.produk.')->group(function () {
    Route::get('/', [ProductController::class, 'index'])->name('index');
    Route::get('/{product}', [ProductController::class, 'show'])->name('show');
});

/*
| Keranjang belanja tamu (session, tanpa login).
*/
Route::prefix('keranjang')->name('cart.')->group(function () {
    Route::get('/', [CartController::class, 'index'])->name('index');
    Route::post('/tambah/{product}', [CartController::class, 'add'])->name('add');
    Route::patch('/update/{product}', [CartController::class, 'update'])->name('update');
    Route::delete('/hapus/{product}', [CartController::class, 'remove'])->name('remove');
    Route::delete('/kosongkan', [CartController::class, 'clear'])->name('clear');
});

Route::prefix('pesanan')->name('customer.pesanan.')->group(function () {
    Route::get('/review', [OrderController::class, 'reviewCart'])->name('review-cart');
    Route::post('/review', [OrderController::class, 'review'])->name('review');
    Route::post('/checkout', [OrderController::class, 'checkout'])->name('checkout');
    Route::get('/sukses/{kode_pesanan}', [OrderController::class, 'success'])
        ->where('kode_pesanan', '[A-Za-z0-9\-]+')
        ->name('sukses');
});

Route::prefix('customer')->name('customer.')->group(function () {
    // Pesanan custom cake: form -> review -> simpan final
    Route::get('/custom', [CustomerController::class, 'customForm'])->name('custom.create');
    Route::post('/custom', [CustomerController::class, 'reviewCustom'])->name('custom.review');
    Route::get('/custom/photo/{photo}', [CustomerController::class, 'previewCustomPhoto'])->whereNumber('photo')->name('custom.photo-preview');
    Route::post('/custom/store', [CustomerController::class, 'storeCustom'])->name('custom.store');

    // Chat Pembeli (guest-friendly dengan verifikasi keamanan 2 langkah + proteksi session)
    Route::prefix('chat')->name('chat.')->group(function () {
        Route::get('/', [CustomerChatController::class, 'index'])->name('index');
        Route::get('/pesanan/{kode_pesanan}', [CustomerChatController::class, 'showOrderChat'])
            ->where('kode_pesanan', '[A-Za-z0-9\-]+')
            ->middleware('customer.chat.access')
            ->name('order');
        Route::post('/verify-order', [CustomerChatController::class, 'verifyOrder'])->name('verify-order');
        Route::post('/inquiry', [CustomerChatController::class, 'startInquiry'])->name('inquiry');
        Route::post('/send', [CustomerChatController::class, 'sendMessage'])
            ->middleware('customer.chat.access')
            ->name('send');
        Route::post('/items', [CustomerChatController::class, 'addCustomItem'])
            ->middleware('customer.chat.access')
            ->name('items.store');
        Route::get('/poll', [CustomerChatController::class, 'pollMessages'])
            ->middleware('customer.chat.access')
            ->name('poll');
        Route::get('/attachments/{chatMessage}', [CustomerChatController::class, 'attachment'])
            ->middleware('customer.chat.access')
            ->name('attachment');
        Route::post('/end-session', [CustomerChatController::class, 'endSession'])->name('end-session');
        Route::post('/pin', [CustomerChatController::class, 'storePin'])->name('pin.store')->middleware('throttle:10,1');
    });
});

/*
|--------------------------------------------------------------------------
| Autentikasi Penjual / Admin
|--------------------------------------------------------------------------
| Login memakai username + password. Route bernama 'login' wajib ada karena
| middleware 'auth' mengalihkan tamu ke sana.
*/
Route::middleware('guest')->group(function () {
    Route::get('login', [LoginController::class, 'create'])->name('login');
    Route::post('login', [LoginController::class, 'store'])->name('login.store');
});

Route::post('logout', [LoginController::class, 'destroy'])
    ->middleware('auth')
    ->name('logout');

/*
|--------------------------------------------------------------------------
| Web Penjual / Admin (wajib login)
|--------------------------------------------------------------------------
| Akses bersama (admin & staff): dashboard, pesanan, dan lihat stok produk.
| Khusus admin: CRUD produk, pesanan (hapus), pengaturan, dan kategori.
*/
Route::prefix('admin')->name('admin.')->middleware('auth')->group(function () {
    Route::get('/', [AdminDashboardController::class, 'index'])->name('dashboard');

    // Profil akun pengguna yang sedang login (admin & staff)
    Route::get('profile', [AdminProfileController::class, 'edit'])->name('profile.edit');
    Route::put('profile', [AdminProfileController::class, 'update'])->name('profile.update');

    Route::middleware('role:admin,owner,staff')->group(function () {
        // Pesanan masuk & ubah status
        Route::get('pesanan', [AdminOrderController::class, 'index'])->name('pesanan.index');
        Route::patch('pesanan/{order}/status', [AdminOrderController::class, 'updateStatus'])->name('pesanan.update-status');

        // Lihat status stok/inventory (read-only untuk staff)
        Route::get('produk', [AdminProductController::class, 'index'])->name('produk.index');

        // Kasir / POS offline: penjualan tunai langsung di toko.
        Route::get('kasir', [CashierController::class, 'index'])->name('kasir.index');
        Route::post('kasir/store', [CashierController::class, 'store'])->name('kasir.store');

        // File sensitif dari private storage: bukti pembayaran & foto custom cake.
        Route::get('pesanan/{order}/bukti-pembayaran', [AdminOrderController::class, 'viewBuktiPembayaran'])
            ->name('orders.bukti');
        Route::get('pesanan/{order}/custom-photo/{photo?}', [AdminOrderController::class, 'viewCustomPhoto'])
            ->name('orders.custom_photo');

        // Chat Pembeli ↔ Penjual (Admin/Owner selalu bisa, Staff jika can_chat aktif)
        Route::middleware('chat.permission')->prefix('chat')->name('chat.')->group(function () {
            Route::get('/', [AdminChatController::class, 'index'])->name('index');
            Route::get('/threads', [AdminChatController::class, 'pollThreads'])->name('threads');
            Route::get('/attachments/{chatMessage}', [AdminChatController::class, 'attachment'])->name('attachment');
            Route::get('/{thread}/messages', [AdminChatController::class, 'pollMessages'])->name('messages');
            Route::post('/{thread}/reply', [AdminChatController::class, 'reply'])->name('reply');
            Route::post('/{thread}/approve', [AdminChatController::class, 'approve'])->name('approve');
            Route::post('/{thread}/cancel', [AdminChatController::class, 'cancel'])->name('cancel');
        });
    });

    Route::middleware('role:admin,owner')->group(function () {
        // Pulihkan produk yang di-soft delete.
        Route::patch('produk/{product}/restore', [AdminProductController::class, 'restore'])
            ->name('produk.restore')
            ->withTrashed();

        // Produk (CRUD). Parameter URL tetap {product} agar cocok dengan route model binding.
        Route::resource('produk', AdminProductController::class)
            ->parameters(['produk' => 'product'])
            ->except(['show', 'index']);

        Route::delete('pesanan/{order}', [AdminOrderController::class, 'destroy'])->name('pesanan.destroy');

        // Pengaturan toko: profil, rekening bank, dan QRIS (single-row).
        Route::get('settings', [AdminStoreSettingController::class, 'index'])->name('settings.index');
        Route::put('settings', [AdminStoreSettingController::class, 'update'])->name('settings.update');
        Route::post('settings/banners/reorder', [AdminStoreSettingController::class, 'reorderBanners'])->name('settings.banners.reorder');
        Route::post('settings/banners/{banner}/move-up', [AdminStoreSettingController::class, 'moveUpBanner'])->name('settings.banners.move-up');
        Route::post('settings/banners/{banner}/move-down', [AdminStoreSettingController::class, 'moveDownBanner'])->name('settings.banners.move-down');
        Route::delete('settings/banners/{banner}', [AdminStoreSettingController::class, 'deleteBannerItem'])->name('settings.banners.destroy');

        // Pengaturan Banner Promosi (khusus role owner/admin).
        Route::prefix('banners')->name('banners.')->group(function () {
            Route::get('/', [AdminBannerController::class, 'index'])->name('index');
            Route::post('/', [AdminBannerController::class, 'store'])->name('store');
            Route::put('settings', [AdminBannerController::class, 'updateSettings'])->name('settings');
            Route::put('{banner}', [AdminBannerController::class, 'update'])->name('update');
            Route::delete('{banner}', [AdminBannerController::class, 'destroy'])->name('destroy');
            Route::patch('{banner}/toggle', [AdminBannerController::class, 'toggle'])->name('toggle');
        });

        // Pengaturan Varian Custom Cake (CRUD)
        Route::resource('pengaturan', AdminSettingController::class)
            ->parameters(['pengaturan' => 'cakeOption'])
            ->except(['show']);

        // Kategori Kue (CRUD), ditampilkan di halaman Pengaturan.
        Route::prefix('pengaturan')->group(function () {
            Route::resource('kategori', AdminCategoryController::class)
                ->parameters(['kategori' => 'category'])
                ->except(['show']);
        });

        // Laporan penjualan (khusus admin).
        Route::get('laporan', [AdminReportController::class, 'index'])->name('reports.index');

        // Log Aktivitas Pengguna (khusus owner/admin).
        Route::get('logs', [AdminActivityLogController::class, 'index'])->name('logs.index');

        // Kelola akun admin/staf (khusus admin).
        Route::resource('users', UserController::class)->except(['show']);
    });
});

/*
|--------------------------------------------------------------------------
| Web Staf (wajib login, khusus role staff)
|--------------------------------------------------------------------------
| Panel terpisah dari admin. Hanya memuat menu operasional harian:
| beranda, pesanan, produk (stok & status), kategori (read-only), dan kasir.
*/
Route::prefix('staff')->name('staff.')->middleware(['auth', 'role:staff'])->group(function () {
    Route::get('/', [StaffDashboardController::class, 'index'])->name('dashboard');

    // Profil akun staf yang sedang login.
    Route::get('profile', [StaffProfileController::class, 'edit'])->name('profile.edit');
    Route::put('profile', [StaffProfileController::class, 'update'])->name('profile.update');

    // Pesanan masuk & ubah status.
    Route::get('pesanan', [StaffOrderController::class, 'index'])->name('pesanan.index');
    Route::patch('pesanan/{order}/status', [StaffOrderController::class, 'updateStatus'])->name('pesanan.update-status');

    // File sensitif dari private storage: bukti pembayaran & foto custom cake.
    Route::get('pesanan/{order}/bukti-pembayaran', [StaffOrderController::class, 'viewBuktiPembayaran'])
        ->name('orders.bukti');
    Route::get('pesanan/{order}/custom-photo/{photo?}', [StaffOrderController::class, 'viewCustomPhoto'])
        ->name('orders.custom_photo');

    // Stok produk (termasuk aksi cepat stok & status) dan daftar kategori (read-only).
    Route::get('produk', [StaffProductController::class, 'index'])->name('produk.index');
    Route::patch('produk/{product}/stok', [StaffProductStockController::class, 'update'])->name('produk.stock.update');
    Route::get('kategori', [StaffCategoryController::class, 'index'])->name('kategori.index');

    // Kasir / POS offline: penjualan tunai langsung di toko.
    Route::get('kasir', [StaffCashierController::class, 'index'])->name('kasir.index');
    Route::post('kasir/store', [StaffCashierController::class, 'store'])->name('kasir.store');

    // Chat Pembeli (Khusus Staf yang memiliki izin akses chat)
    Route::middleware('chat.permission')->prefix('chat')->name('chat.')->group(function () {
        Route::get('/', [AdminChatController::class, 'index'])->name('index');
        Route::get('/threads', [AdminChatController::class, 'pollThreads'])->name('threads');
        Route::get('/attachments/{chatMessage}', [AdminChatController::class, 'attachment'])->name('attachment');
        Route::get('/{thread}/messages', [AdminChatController::class, 'pollMessages'])->name('messages');
        Route::post('/{thread}/reply', [AdminChatController::class, 'reply'])->name('reply');
        Route::post('/{thread}/approve', [AdminChatController::class, 'approve'])->name('approve');
        Route::post('/{thread}/cancel', [AdminChatController::class, 'cancel'])->name('cancel');
    });
});
