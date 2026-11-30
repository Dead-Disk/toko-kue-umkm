@forelse ($threads as $th)
    @php
        $isActive = $activeThread && $activeThread->id === $th->id;
    @endphp
    <a href="{{ route($panel === 'staff' ? 'staff.chat.index' : 'admin.chat.index', ['thread_id' => $th->id]) }}"
       class="thread-item block p-3.5 hover:bg-stone-50/80 transition-colors {{ $isActive ? 'bg-amber-50/50 border-l-4 border-[#6B0F1A]' : '' }}"
       data-thread-id="{{ $th->id }}">
        <div class="flex items-start justify-between gap-2">
            <div class="min-w-0 flex-1">
                <div class="flex items-center gap-1.5">
                    <p class="text-xs font-bold text-stone-900 truncate">{{ $th->customer_name }}</p>
                    @if ($th->order_code)
                        <span class="text-[9px] px-1.5 py-0.2 rounded bg-amber-100 text-amber-800 font-mono font-semibold shrink-0">
                            #{{ $th->order_code }}
                        </span>
                    @endif
                    @if ($th->order)
                        <span class="text-[9px] px-1.5 py-0.2 rounded font-semibold shrink-0 {{ $th->order->status === \App\Enums\StatusPesanan::Pending ? 'bg-amber-50 text-amber-700 border border-amber-200' : ($th->order->status === \App\Enums\StatusPesanan::Proses ? 'bg-sky-50 text-sky-700 border border-sky-200' : 'bg-stone-100 text-stone-600') }}">
                            {{ $th->order->status->label() }}
                        </span>
                    @endif
                </div>
                <p class="text-[11px] text-stone-400 font-mono mt-0.5">{{ $th->customer_phone }}</p>
                <p class="text-xs text-stone-500 truncate mt-1 leading-tight thread-last-message">
                    {{ $th->latestMessage?->message ?? 'Belum ada pesan' }}
                </p>
            </div>
            <div class="text-right shrink-0">
                <span class="text-[10px] text-stone-400 thread-time">
                    {{ $th->last_message_at ? $th->last_message_at->format('H:i') : '' }}
                </span>
                <div class="mt-1">
                    <span class="thread-badge inline-flex items-center justify-center px-1.5 py-0.5 rounded-full text-[10px] font-bold bg-[#6B0F1A] text-white {{ $th->unread_admin_count > 0 ? '' : 'hidden' }}">
                        {{ $th->unread_admin_count }}
                    </span>
                </div>
            </div>
        </div>
    </a>
@empty
    <div class="p-8 text-center text-stone-400 text-xs">
        <svg class="w-8 h-8 mx-auto mb-2 text-stone-300" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 12h.01M12 12h.01M16 12h.01M21 12c0 4.418-4.03 8-9 8a9.863 9.863 0 01-4.255-.949L3 20l1.395-3.72C3.512 15.042 3 13.574 3 12c0-4.418 4.03-8 9-8s9 3.582 9 8z"/></svg>
        <span>Belum ada pesan dari pembeli.</span>
    </div>
@endforelse
