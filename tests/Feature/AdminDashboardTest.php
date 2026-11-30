<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminDashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_cannot_access_admin_dashboard(): void
    {
        $response = $this->get(route('admin.dashboard'));

        $response->assertRedirect(route('login'));
    }

    public function test_admin_can_access_admin_dashboard_and_see_summary(): void
    {
        $admin = User::factory()->create([
            'name' => 'Budi Santoso',
            'role' => 'admin',
        ]);

        $category = Category::factory()->create();
        Product::factory()->count(3)->create(['category_id' => $category->id]);
        Order::factory()->count(2)->create();

        $response = $this->actingAs($admin)->get(route('admin.dashboard'));

        $response->assertOk();
        $response->assertViewIs('admin.dashboard');
        $response->assertViewHasAll([
            'totalProduk',
            'pesananMasuk',
            'pelangganAktif',
            'pendapatanHariIni',
            'bestSellers',
            'pesananTerbaru',
        ]);
        $response->assertSee('Selamat datang, Budi Santoso');
        $response->assertSee('Total Produk');
        $response->assertSee('Pesanan Masuk');
        $response->assertSee('Pelanggan Aktif');
        $response->assertSee('Pendapatan Hari Ini');
        $response->assertSee('Produk Best Seller');
        $response->assertSee('Pesanan Terbaru');
        $response->assertSee('Pintasan Cepat');
    }

    public function test_staff_can_also_access_admin_dashboard(): void
    {
        $staff = User::factory()->staff()->create([
            'name' => 'Siti Staff',
        ]);

        $response = $this->actingAs($staff)->get(route('admin.dashboard'));

        $response->assertOk();
        $response->assertSee('Selamat datang, Siti Staff');
    }

    public function test_admin_mobile_drawer_uses_shared_navigation_on_operational_pages(): void
    {
        $admin = User::factory()->create([
            'name' => 'Budi Santoso',
            'role' => 'admin',
        ]);

        foreach ([route('admin.dashboard'), route('admin.pesanan.index'), route('admin.produk.index')] as $url) {
            $response = $this->actingAs($admin)->get($url);

            $response->assertOk();
            $response->assertSee('id="mobileSidebarDrawer"', false);
            $response->assertSee('Chat Pembeli');
            $response->assertSee('Kelola User');
            $response->assertSee('Kasir');
            $response->assertSee('Laporan');
            $response->assertSee('Profil →', false);
            $response->assertSee('Lihat Web Toko ↗', false);
            $response->assertDontSee('Laporan &amp; Kasir', false);
            $response->assertDontSee('>Pelanggan</span>', false);
        }
    }

    public function test_admin_mobile_drawer_hides_admin_only_links_from_staff(): void
    {
        $staffWithChat = User::factory()->staff()->create([
            'name' => 'Siti Staff',
            'can_chat' => true,
        ]);

        $response = $this->actingAs($staffWithChat)->get(route('admin.pesanan.index'));

        $response->assertOk();
        $response->assertSee('Chat Pembeli');
        $response->assertSee('Kasir');
        $response->assertDontSee('Kelola User');
        $response->assertDontSee('Laporan');
        $response->assertDontSee('Pengaturan');
        $response->assertSee('Profil →', false);

        $staffWithoutChat = User::factory()->staff()->create([
            'name' => 'Dewi Staff',
            'can_chat' => false,
        ]);

        $this->actingAs($staffWithoutChat)
            ->get(route('admin.pesanan.index'))
            ->assertOk()
            ->assertDontSee('Chat Pembeli');
    }
}
