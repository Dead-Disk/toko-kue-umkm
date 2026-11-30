@foreach ($activeThread->messages as $msg)
    @php
        $isCustomer = $msg->sender_type === 'customer';
        $isStaff = $msg->sender_type === 'staff';
        $isAdmin = $msg->sender_type === 'admin';
        $isSystem = $msg->sender_type === 'system';
    @endphp
    @if ($isSystem)
        <div id="admin-msg-{{ $msg->id }}" data-message-id="{{ $msg->id }}" class="flex justify-center">
            <div class="max-w-xl rounded-2xl px-4 py-2 text-[11px] sm:text-xs bg-amber-50 text-amber-900 border border-amber-200/80 text-center shadow-2xs">
                <p class="whitespace-pre-wrap leading-relaxed">{{ $msg->message }}</p>
                <span class="block text-[10px] text-amber-700/70 mt-0.5">{{ $msg->created_at->format('H:i') }} WIB</span>
            </div>
        </div>
    @else
        <div id="admin-msg-{{ $msg->id }}" data-message-id="{{ $msg->id }}" class="flex flex-col {{ $isCustomer ? 'items-start' : 'items-end' }}">
            <div class="max-w-[85%] sm:max-w-[75%] rounded-2xl px-4 py-2.5 text-xs sm:text-sm shadow-2xs break-words {{ $isCustomer ? 'bg-white text-stone-800 border border-stone-200 rounded-bl-xs' : 'bg-[#6B0F1A] text-white rounded-br-xs' }}">
                {{-- Header Pengirim --}}
                <div class="flex items-center gap-1.5 mb-1 pb-1 border-b {{ $isCustomer ? 'border-stone-100' : 'border-white/10' }}">
                    @if ($isCustomer)
                        <span class="font-bold text-[11px] text-stone-900">{{ $msg->sender_name }}</span>
                        <span class="text-[9px] px-1.5 py-0.2 bg-stone-100 text-stone-600 font-medium rounded">Pembeli</span>
                    @else
                        <span class="font-bold text-[11px] text-amber-200">{{ $msg->sender_name }}</span>
                        @if ($isAdmin)
                            <span class="text-[9px] px-1.5 py-0.2 bg-purple-900/60 text-purple-200 font-semibold rounded border border-purple-400/30">
                                Admin
                            </span>
                        @else
                            <span class="text-[9px] px-1.5 py-0.2 bg-sky-900/60 text-sky-200 font-semibold rounded border border-sky-400/30">
                                Staf
                            </span>
                        @endif
                    @endif
                </div>

                @if ($msg->attachment_path)
                    <a href="{{ route($panel.'.chat.attachment', $msg, false) }}" target="_blank" rel="noopener">
                        <img src="{{ route($panel.'.chat.attachment', $msg, false) }}"
                             alt="Lampiran chat"
                             loading="lazy"
                             class="mb-2 max-h-64 max-w-full rounded-lg object-contain">
                    </a>
                @endif
                @if (filled($msg->message))
                    <p class="whitespace-pre-wrap leading-relaxed">{{ $msg->message }}</p>
                @endif

                <div class="text-[10px] mt-1 flex items-center justify-end gap-1.5 {{ $isCustomer ? 'text-stone-400' : 'text-rose-200' }}">
                    <span>{{ $msg->created_at->format('H:i') }} WIB</span>
                    @if (! $isCustomer)
                        @if ($msg->is_read)
                            <span class="read-status inline-flex items-center gap-0.5 text-sky-300 font-medium" data-is-read="1">
                                <svg class="w-3.5 h-3.5 shrink-0" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24" aria-hidden="true">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M2 12l5 5L17 7M9 12l5 5L22 7"/>
                                </svg>
                                <span>Dibaca</span>
                            </span>
                        @else
                            <span class="read-status inline-flex items-center gap-0.5 text-rose-200/80" data-is-read="0">
                                <svg class="w-3.5 h-3.5 shrink-0" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24" aria-hidden="true">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/>
                                </svg>
                                <span>Terkirim</span>
                            </span>
                        @endif
                    @endif
                </div>
            </div>
        </div>
    @endif
@endforeach
