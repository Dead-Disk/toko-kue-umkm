<?php

namespace App\Models;

use Database\Factories\OrderItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'order_id',
    'product_id',
    'jumlah',
    'subtotal',
    'catatan',
    'deskripsi_custom',
    'foto_referensi',
    'foto_referensi_kedua',
    'foto_referensi_tambahan',
    'ukuran_kue',
    'rasa_kue',
    'addons',
])]
class OrderItem extends Model
{
    /** @use HasFactory<OrderItemFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'jumlah' => 'integer',
            'subtotal' => 'integer',
            'addons' => 'array',
            'foto_referensi_tambahan' => 'array',
        ];
    }

    /**
     * Pesanan induk dari item ini.
     *
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * Produk yang dipesan (null bila tipe pesanan custom).
     *
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
