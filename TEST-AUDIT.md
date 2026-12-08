# Audit Test Suite — Toko Kue UMKM

Dokumen ini berisi hasil audit test case yang **kurang benar / lemah / menyesatkan**.
Tidak ada file test atau kode aplikasi yang diubah saat audit ini dilakukan.

Tanggal audit: 8 Desember 2026
Runner: `php artisan test --compact` (PHPUnit 12, Laravel 13, PHP 8.5)

---

## 1. Baseline

```
382 test · 2045 assertion · 376 passed
1 failed  → AdminBannerTest::test_customer_beranda_renders_banner_carousel_with_configured_size_and_duration
5 error   → GD extension is not installed (4 × ChatSystemTest, 1 × CustomOrderChatRulesTest)
```

Cara reproduksi:

```bash
php artisan test --compact
php artisan test --compact --filter=test_customer_beranda_renders_banner_carousel_with_configured_size_and_duration
```

---

## 2. Ringkasan temuan

| # | Prioritas | File:Baris | Inti masalah |
|---|---|---|---|
| 1 | 🔴 Tinggi | `tests/Feature/AdminBannerTest.php:165–193` | Test gagal; `banner_size` tidak pernah dirender di beranda (hero mode) |
| 2 | ⚪ Infra | `ChatSystemTest.php:273,439,478,512`, `CustomOrderChatRulesTest.php:219` | Butuh ekstensi GD, error di environment tanpa GD |
| 3 | 🔴 Tinggi | `tests/Feature/AdminReportTest.php:86` | Nama klaim `mingguan`, tapi filter mingguan tidak pernah diuji |
| 4 | 🟠 Sedang | `tests/Feature/CustomOrderTest.php:388–412` | Nama klaim tanggal ambil tampil di admin, assertion hanya cek kode pesanan |
| 5 | 🟠 Sedang | `tests/Feature/CustomerProductTest.php:77–88` | `assertSee('disabled')` terlalu longgar |
| 6 | 🟠 Sedang | `tests/Feature/CustomerProductTest.php:551–568` | `assertSee('disabled')` terlalu longgar |
| 7 | 🟠 Sedang | `tests/Feature/AdminOrderTest.php:154–165` | Test bukti bayar privat hanya `assertOk()` |
| 8 | 🟠 Sedang | `tests/Feature/AdminOrderTest.php:167–183` | Nama "staff" tapi memakai route `admin.*` |
| 9 | 🟠 Sedang | `tests/Feature/CustomOrderChatRulesTest.php:236–240` | `assertDatabaseHas` yang hampir selalu benar |
| 10 | 🟡 Rendah | `tests/Feature/CashierTest.php:24–40` | Loop admin+staff tanpa membedakan perilaku role |
| 11 | 🔴 Tinggi | `tests/Feature/AdminStoreSettingTest.php:357–376` | "scale & size & duration" hanya dicek ke DB, bukan rendering |
| 12 | 🟡 Rendah | `tests/Feature/ChatSystemTest.php:2165–2219, 2221–2294` | Assertion ke string class Tailwind lengkap (rapuh) |
| 13 | 🟡 Rendah | `tests/Feature/StaffPanelTest.php:50–107` | Sama: assertion ke class Tailwind (rapuh) |
| 14 | 🟡 Rendah | `tests/Feature/AdminDashboardTest.php:68–89` | Assertion markup persis (rapuh, tapi masih menguji role) |
| 15 | 🔴 Tinggi | `tests/Feature/TokoKueViewsTest.php:82–102` | View dirender dengan data buatan, bukan lewat controller |
| 16 | 🟡 Rendah | `tests/Unit/ExampleTest.php:14` | `assertTrue(true)` — tautologi |
| 17 | 🟡 Rendah | `tests/Feature/ExampleTest.php:15–19` | Duplikat test landing page |
| 18 | 🔴 Tinggi | `AdminBannerTest.php:53–73` + `AdminStoreSettingTest.php:357–376` | Duplikasi cakupan banner, keduanya tidak cek rendering |
| 19 | 🟡 Rendah | `tests/Feature/AdminCategoryTest.php:37–50` | Assertion tautologis ke accessor `name` |
| 20 | 🟠 Sedang | Banyak file | Upload file fake bukan gambar → validasi gambar tidak teruji |
| 21 | 🟠 Sedang | 10 route | Route tanpa test sama sekali |

---

## 3. Detail temuan

### A. Test gagal / ekspektasi tidak cocok dengan implementasi

#### A.1 `tests/Feature/AdminBannerTest.php:165–193` — gagal di baris 190

```php
public function test_customer_beranda_renders_banner_carousel_with_configured_size_and_duration(): void
{
    // ...
    $setting->banner_size = '16:9';
    // ...
    $response->assertSee('aspect-[16/9]');   // baris 190 — GAGAL
}
```

**Penyebab:**
`resources/views/components/banner-carousel.blade.php:24` memakai `$aspectClass` **hanya ketika `withHero = false`**:

```blade
<div id="{{ $previewId }}Track" class="relative w-full
    {{ $withHero ? 'min-h-[540px] … overflow-visible' : $aspectClass . ' overflow-hidden' }}">
```

Beranda customer memanggil komponen dengan `:with-hero="true"` (`resources/views/customer/beranda/index.blade.php:43`), sehingga `aspect-[16/9]` tidak pernah muncul. Yang dirender hanya `min-h-[540px] …`.

**Kesimpulan:** ini **bug nyata** (setting ukuran banner tidak berpengaruh ke beranda) **atau** ekspektasi test yang sudah kedaluwarsa. Perlu keputusan produk:

- Jika ukuran banner harus berlaku di beranda → perbaiki view/komponen.
- Jika hero memang sengaja fixed-height → ganti test ini, dan jangan tampilkan opsi "ukuran banner" di pengaturan seolah memengaruhi beranda.

#### A.2 Test yang butuh GD (5 error)

- `tests/Feature/ChatSystemTest.php:273`
- `tests/Feature/ChatSystemTest.php:439`
- `tests/Feature/ChatSystemTest.php:478`
- `tests/Feature/ChatSystemTest.php:512`
- `tests/Feature/CustomOrderChatRulesTest.php:219`

Semua memakai `UploadedFile::fake()->image(...)`, yang melempar `LogicException('GD extension is not installed.')` karena memakai `imagecreatetruecolor()`.

**Opsi:**
1. Pasang `ext-gd` di environment/CI.
2. Ganti ke `createWithContent()` dengan byte PNG asli agar tidak bergantung GD (sekaligus memperbaiki temuan E.3).

---

### B. Test lolos tapi tidak menguji apa yang diklaim namanya

#### B.1 `tests/Feature/AdminReportTest.php:86` — `test_admin_can_filter_report_by_harian_mingguan_and_bulanan`

Isi test hanya memanggil:

```php
$harianResponse  = … get(route('admin.reports.index', ['periode' => 'harian']));
$bulananResponse = … get(route('admin.reports.index', ['periode' => 'bulanan']));
```

Tidak ada request `periode=mingguan` sama sekali. Cabang `mingguan` di `AdminReportController::resolveDateRange()` tidak pernah dieksekusi oleh test mana pun (`grep mingguan tests/` → hanya nama test ini).

**Dampak:** perhitungan `startOfWeek()/endOfWeek()` dan label minggu bisa rusak total tanpa ada test yang gagal.

**Saran:** tambahkan data order minggu ini + minggu lalu, lalu assert filter mingguan.

#### B.2 `tests/Feature/CustomOrderTest.php:388–412` — `test_custom_order_saves_tanggal_ambil_and_shows_on_review_and_admin`

Test menulis tanggal ke order dan mengecek halaman review, tetapi bagian admin hanya:

```php
$adminResponse = $this->actingAs($seller)->get(route('admin.pesanan.index'));
$adminResponse->assertOk();
$adminResponse->assertSee($order->kode_pesanan);   // baris 411
```

Tanggal ambil tidak pernah dicek di halaman admin. Test tetap hijau walau tanggal hilang dari tabel admin.

**Perbandingan yang benar:** `tests/Feature/GuestCartTest.php:546–547`

```php
$adminResponse->assertSee('Tanggal Ambil:');
$adminResponse->assertSee($order->tanggal_ambil->format('d M Y'));
```

#### B.3 `tests/Feature/CustomerProductTest.php:77–88` — `test_catalog_disables_order_button_for_out_of_stock_products`

```php
$response->assertSee('Pesan (Habis)');
$response->assertSee('disabled', false);   // baris 86
```

String `disabled` muncul di banyak elemen (input, tombol, dsb). Assertion ini tidak membuktikan tombol produk habis yang di-disable.

**Saran:** assert potongan markup tombol spesifik, misalnya kombinasi `Pesan (Habis)` + `disabled` pada elemen yang sama, atau tambahkan `aria-disabled="true"`.

#### B.4 `tests/Feature/CustomerProductTest.php:551–568` — `test_product_page_disables_unconfigured_payment_methods`

Pola yang sama di baris 566:

```php
$response->assertSee('disabled', false);
```

Tidak membuktikan radio/opsi Transfer Bank dan QRIS yang ter-disable.

#### B.5 `tests/Feature/AdminOrderTest.php:154–165` — `test_admin_can_view_the_private_payment_proof`

```php
$this->actingAs($seller)
    ->get(route('admin.orders.bukti', $order))
    ->assertOk();
```

Tidak ada pengecekan:
- isi file / `Content-Type`,
- user lain yang tidak berhak (mis. staff vs admin, order orang lain),
- perilaku ketika path menunjuk ke file di luar direktori.

Bug "route mengembalikan file yang salah" akan lolos. Test `test_private_upload_route_returns_not_found_when_file_is_missing` (baris 192) juga hanya mengecek status.

Variabel `$seller` juga menyesatkan — `User::factory()` default-nya role `admin`.

#### B.6 `tests/Feature/AdminOrderTest.php:167–183` — `test_staff_can_view_the_private_custom_photo`

Nama dan fixture memakai **staff**, tetapi yang dipanggil:

```php
->get(route('admin.orders.custom_photo', $order))   // route admin, bukan staff
```

Route `staff.orders.custom_photo` (ada di `routes/web.php:244`) tidak pernah diuji. Test ini tidak membuktikan apa pun tentang panel staff.

#### B.7 `tests/Feature/CustomOrderChatRulesTest.php:236–240`

```php
$this->assertDatabaseHas('chat_messages', [
    'thread_id' => $thread->id,
    'sender_type' => 'customer',
]);
```

Thread dari `createCustomOrderWithThread()` sudah berisi pesan customer sebelumnya, sehingga assertion ini hampir pasti **selalu benar**. Tidak membuktikan bahwa penambahan item menghasilkan notifikasi/pesan baru.

**Saran:** hitung jumlah pesan sebelum vs sesudah, atau cek pesan sistem dengan isi spesifik.

#### B.8 `tests/Feature/CashierTest.php:24–40` — `test_admin_and_staff_can_open_the_cashier_page`

```php
foreach ([$admin, $staff] as $user) {
    $response = $this->actingAs($user)->get(route('admin.kasir.index'));
    $response->assertOk();
    // assertion identik untuk kedua role
}
```

Tidak ada perilaku yang berbeda antara admin dan staff, jadi penggabungan ini tidak menguji perbedaan hak akses. Jika tujuannya hanya "keduanya boleh buka", nama test sebaiknya dibuat eksplisit; jika ingin menguji perbedaan (mis. tombol khusus admin), perlu assertion terpisah.

#### B.9 `tests/Feature/AdminStoreSettingTest.php:357–376` — `test_admin_can_update_banner_scale_and_size_and_duration_in_store_settings`

```php
$this->assertSame('contain', $setting->banner_scale);
$this->assertSame('16:9', $setting->banner_size);
$this->assertSame(5, $setting->banner_slide_duration);
```

Hanya memverifikasi kolom DB. Tidak ada assertion bahwa nilai ini benar-benar muncul di HTML. Inilah penyebab temuan A.1 tidak tertangkap: **tidak ada satu pun test** yang memverifikasi `banner_scale`/`banner_size` sampai ke output.

Cek cepat:

```bash
grep -rn "aspect-\|bannerAspectRatioClass\|banner_scale\|banner_size" tests/
# hanya menemukan test yang gagal (AdminBannerTest:190) + assert DB
```

---

### C. Assertion menguji implementasi, bukan perilaku (rapuh)

#### C.1 `tests/Feature/ChatSystemTest.php:2165–2219`

`test_staff_chat_renders_mobile_safe_headers_and_scroll_containers` menempelkan string class Tailwind lengkap:

```php
$response->assertSee('class="mb-3 flex flex-wrap items-center justify-between gap-x-3 gap-y-2 shrink-0"', false)
    ->assertSee('class="p-3 sm:px-5 sm:py-3.5 border-b border-stone-200 bg-white flex flex-wrap items-center justify-between gap-x-3 gap-y-2 shrink-0 shadow-2xs"', false)
    // … 10+ baris serupa
```

Masalah:
- Merah hanya karena urutan/spasi class berubah.
- Tidak membuktikan "mobile safe" (tidak ada browser).
- Menyulitkan refactor UI.

**Saran:** assert ke `id`, `data-*`, atau struktur, bukan seluruh atribut `class`.

#### C.2 `tests/Feature/ChatSystemTest.php:2221–2294`

Pola yang sama untuk drawer mobile: assertion ke class panjang (`fixed inset-y-0 left-0 z-50 w-[88vw] …`), lalu campuran `classList.remove('-translate-x-full')` dari JS inline. Rapuh dan tidak menguji interaksi nyata.

#### C.3 `tests/Feature/StaffPanelTest.php:50–107`

Empat test:

- `test_staff_dashboard_uses_admin_mobile_layout_pattern`
- `test_staff_dashboard_keeps_desktop_layout_variants`
- `test_staff_order_page_uses_admin_mobile_layout_pattern`
- `test_staff_category_page_uses_admin_compact_mobile_summary_cards`

Isinya hanya deretan:

```php
$response->assertSee('grid grid-cols-2 xl:grid-cols-4 gap-2.5 sm:gap-4 mb-7', false);
$response->assertSee('sm:hidden shrink-0 flex items-center justify-end', false);
```

Mengunci CSS, bukan perilaku. Nilainya rendah dibanding biaya perawatan.

#### C.4 `tests/Feature/AdminDashboardTest.php:68–89`

`test_admin_mobile_drawer_uses_shared_navigation_on_operational_pages` masih menguji sesuatu yang berarti (link mana yang muncul per role), tetapi cara assert-nya memakai markup persis:

```php
$response->assertDontSee('Laporan &amp; Kasir', false);
$response->assertDontSee('>Pelanggan</span>', false);
```

Lebih baik assert `route('admin.logs.index')` ada/tidak ada.

---

### D. Test tautologis / duplikatif

#### D.1 `tests/Unit/ExampleTest.php:14`

```php
public function test_that_true_is_true(): void
{
    $this->assertTrue(true);
}
```

Nol nilai. Aman dihapus.

#### D.2 `tests/Feature/ExampleTest.php:15–19`

```php
$this->get('/')->assertStatus(200);
```

Duplikat dari banyak test lain (`TokoKueViewsTest::test_customer_landing_page_renders_with_navigation_links`, `TopProductsTest`, dll). Boleh dihapus.

#### D.3 Duplikasi cakupan banner

- `tests/Feature/AdminBannerTest.php:53–73`
- `tests/Feature/AdminStoreSettingTest.php:357–376`

Keduanya mengecek persistensi `banner_scale`/`banner_size`/`banner_slide_duration` lewat endpoint berbeda, dan **tidak satu pun** mengecek rendering. Duplikasi ini menyamarkan celah cakupan.

#### D.4 `tests/Feature/AdminCategoryTest.php:37–50` — `test_store_accepts_the_name_input_as_alias`

```php
$category = Category::firstWhere('nama_kategori', 'Tart Ulang Tahun');
$this->assertNotNull($category);
$this->assertSame('Tart Ulang Tahun', $category->name);
```

`name` adalah accessor alias dari `nama_kategori` (`app/Models/Category.php:29`), jadi assertion terakhir tautologis — akan selalu benar selama kolomnya terisi. Bagian yang bermakna hanya `assertNotNull`.

**Saran:** assert `$category->nama_kategori` saja, atau cek bahwa payload `name` benar-benar dipetakan ke `nama_kategori`.

---

### E. View diuji dengan data buatan (bukan integrasi)

#### E.1 `tests/Feature/TokoKueViewsTest.php:82–102` — `test_customer_landing_page_renders_active_banners_when_provided`

```php
$view = $this->view('customer.beranda.index', [
    'categories'    => collect(),
    'produks'       => collect(),
    'topProducts'   => collect(),
    'storeSetting'  => StoreSetting::current(),
    'banners'       => [
        [
            'title'  => 'Promo Diskon Kemerdekaan',
            'image'  => 'https://example.com/promo.png',
            'link'   => 'https://example.com/promo',
            'badge'  => 'Spesial',
        ],
    ],
]);
```

Shape array ini **bukan** yang dikirim `CustomerController::index()`, yang mengirim model `Banner` / objek `judul`, `gambar_url`, `subjudul`. View memang punya fallback key (`judul` atau `title`, `gambar_url` atau `image`), sehingga test lolos, tetapi ini tidak menguji jalur controller → view.

Itulah sebabnya regresi banner (temuan A.1) tidak tertangkap oleh test ini.

**Saran:** ganti dengan `$this->get(route('customer.index'))` + `Banner::factory()`.

---

### F. Upload file palsu bukan gambar → validasi gambar tidak teruji

Pola yang berulang:

```php
UploadedFile::fake()->create('x.jpg', 100);   // file kosong, bukan byte gambar
```

Saya verifikasi langsung terhadap aturan `['required','image','mimes:jpg,jpeg,png,webp,svg','max:3072']`:

```
create('probe.png', 100, 'image/png')                → PASS
create('probe2.png', 100)                            → PASS
createWithContent('probe3.png', 'ini bukan gambar')  → PASS  (!!)
```

Artinya aturan `image|mimes` di aplikasi praktis **hanya mengecek ekstensi nama file**, dan test-test berikut tidak membuktikan validasi gambar sama sekali:

| File | Baris | Contoh |
|---|---|---|
| `tests/Feature/AdminProductTest.php` | 66–92 (upload di 80) | `create('brownies.jpg', 100)` |
| `tests/Feature/CustomOrderTest.php` | 75–122 (upload di 81) | `create('referensi.jpg', 100)` |
| `tests/Feature/AdminBannerTest.php` | 75–110 (upload di 80) | `create('promo-ramadhan.png', 100, 'image/png')` |
| `tests/Feature/AdminProductTest.php` | 217–231 (upload di 227) | `create('baru.jpg', 100)` |
| `tests/Feature/GuestCartTest.php` | 30–33 | `paymentProof()` |
| `tests/Feature/CustomerProductTest.php` | 36–39 | `paymentProof()` |

Untuk `paymentProof()` masih wajar karena tujuannya menguji alur pembayaran, bukan validasi. Tapi empat test pertama **mengklaim** menguji upload foto produk/banner/referensi.

**Kontras (pola yang sudah benar):**

- `tests/Feature/AdminProductTest.php:263` — base64 PNG 1×1 asli
- `tests/Feature/AdminProductTest.php:289` — base64 JPEG asli

**Implikasi:** tidak ada test yang membuktikan file teks bernama `.png` **ditolak**. Perlu `createWithContent()` + `assertSessionHasErrors('foto')`, atau fixture PNG asli.

---

### G. Celah cakupan rute (tanpa test sama sekali)

Hasil pembandingan `route:list` terhadap isi direktori `tests/`:

| Method | URI | Route name |
|---|---|---|
| POST | `admin/chat/{thread}/cancel` | `admin.chat.cancel` |
| GET | `admin/pengaturan/create` | `admin.pengaturan.create` |
| GET | `admin/pengaturan/kategori/{category}/edit` | `admin.kategori.edit` |
| GET | `admin/pengaturan/{cakeOption}/edit` | `admin.pengaturan.edit` |
| GET | `admin/users/{user}/edit` | `admin.users.edit` |
| POST | `staff/chat/{thread}/approve` | `staff.chat.approve` |
| POST | `staff/kasir/store` | `staff.kasir.store` |
| GET | `staff/pesanan/{order}/bukti-pembayaran` | `staff.orders.bukti` |
| GET | `staff/pesanan/{order}/custom-photo` | `staff.orders.custom_photo` |
| PUT | `staff/profile` | `staff.profile.update` |

Yang paling berisiko:

1. **`staff.kasir.store`** — seluruh alur transaksi POS untuk staf tidak diuji, padahal `admin.kasir.store` diuji lengkap di `CashierTest` (validasi item, potong stok, merge baris produk sama, dsb). `StaffCashierController::store` adalah implementasi terpisah (`routes/web.php:254`), jadi rawan drift.
2. **`staff.profile.update`** — ganti data/password dari panel staf tidak diuji. `StaffProfileController` terpisah dari `AdminProfileController`, padahal `AdminProfileTest` sudah lengkap.
3. **`staff.chat.approve` / `admin.chat.cancel`** — asimetris: `admin.chat.approve` diuji (`CustomOrderChatRulesTest.php:282–296`) dan `staff.chat.cancel` diuji (`:302–311`), tetapi dua sisi lainnya tidak.
4. **`staff.orders.bukti` / `staff.orders.custom_photo`** — berkaitan dengan temuan B.6.
5. **Route `edit`** (`admin.kategori.edit`, `admin.pengaturan.edit`, `admin.users.edit`) — halaman edit form tidak diuji, hanya `update`-nya.

Cara reproduksi:

```bash
php artisan route:list --except-vendor
grep -rn "nama.route" tests/
```

---

## 4. Prioritas perbaikan

### 🔴 Tinggi (fungsional / bisa menyembunyikan bug nyata)

1. **A.1** — putuskan: perbaiki rendering `banner_size` atau betulkan ekspektasi test. Saat ini suite tidak hijau.
2. **B.1** — tambahkan test filter `mingguan` (dan `kustom`, jika belum lengkap) di `AdminReportTest`.
3. **B.9 + D.3** — tambahkan test integrasi yang membuktikan `banner_size` → class aspek dan `banner_scale` → class `object-fit` benar-benar muncul di HTML.
4. **E.1** — ubah `TokoKueViewsTest` agar menguji lewat route + factory, bukan view dengan array buatan.

### 🟠 Sedang (assertion tidak membuktikan klaim)

5. **B.2** — assert `Tanggal Ambil` + tanggal di halaman admin.
6. **B.7** — ganti `assertDatabaseHas` chat yang selalu benar dengan jumlah/isi pesan.
7. **B.5 / B.6** — perketat test file privat: cek `Content-Type`/isi, dan uji route `staff.*` yang sebenarnya.
8. **B.3 / B.4** — ganti `assertSee('disabled')` dengan assertion elemen spesifik.
9. **F** — ganti fake upload dengan konten PNG/JPEG asli; tambahkan test penolakan file non-gambar.
10. **G** — prioritaskan `staff.kasir.store` dan `staff.profile.update`.

### 🟡 Rendah (kualitas & perawatan)

11. **C.1–C.4** — longgarkan assertion class Tailwind ke `id`/`data-*`.
12. **B.8** — perjelas maksud test cashier admin+staff.
13. **D.1 / D.2** — hapus test contoh bawaan.
14. **D.4** — ganti assertion `name` menjadi `nama_kategori`.

### ⚪ Infra

15. **A.2** — pasang `ext-gd` di CI, atau lepas ketergantungan GD dengan fixture byte gambar.

---

## 5. Catatan tambahan

- `tests/Feature/ProductImageTest.php:14–26` meng-assert `content-type: image/jpeg` untuk file yang isinya bukan JPEG. Ini sebenarnya menguji perilaku *mime guessing berdasarkan ekstensi* pada route, bukan kesetiaan gambar. Tidak salah, tapi jangan dijadikan bukti validasi gambar.
- `tests/Feature/GuestCartTest.php:41–51` meng-assert seluruh array `session('cart')` secara persis. Ini kuat, tetapi rapuh terhadap penambahan key baru. Boleh dipertahankan, hanya perlu disadari.
- Di `tests/Feature/ChatSystemTest.php` terdapat 60 test dalam satu file (2305 baris) dengan 57 pemanggilan `ChatThread::create`/`ChatMessage::create` manual. Pertimbangkan memecah per area (akses/keamanan, kirim pesan, attachment, UI) dan memakai helper factory agar lebih mudah dirawat.
