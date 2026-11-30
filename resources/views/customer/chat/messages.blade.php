@foreach ($thread->messages as $msg)
    @php
        $isCustomer = $msg->sender_type === 'customer';
        $isSystem = $msg->sender_type === 'system';
        $senderBadge = match ($msg->sender_type) {
            'admin' => 'Admin',
            'staff' => 'Staf Penjual',
            default => 'Penjual',
        };
        $attachmentUrl = $msg->attachment_path
            ? route('customer.chat.attachment', $msg, false).'?thread_id='.$msg->thread_id
            : null;
    @endphp
    @if ($isSystem)
        <div id="msg-{{ $msg->id }}" data-message-id="{{ $msg->id }}" class="flex justify-center">
            <div class="max-w-xl rounded-2xl px-4 py-2 text-[11px] sm:text-xs bg-amber-50 text-amber-900 border border-amber-200/80 text-center shadow-2xs">
                <p class="whitespace-pre-wrap leading-relaxed">{{ $msg->message }}</p>
                <span class="block text-[10px] text-amber-700/70 mt-0.5">{{ $msg->created_at->format('H:i') }}</span>
            </div>
        </div>
    @else
        <div id="msg-{{ $msg->id }}" data-message-id="{{ $msg->id }}" class="flex flex-col {{ $isCustomer ? 'items-end' : 'items-start' }}">
            <div class="max-w-[88%] sm:max-w-[78%] md:max-w-[68%] lg:max-w-[58%] rounded-2xl px-3.5 sm:px-4.5 py-2.5 sm:py-3 text-xs sm:text-sm shadow-2xs break-words {{ $isCustomer ? 'bg-[#6B0F1A] text-white rounded-br-xs' : 'bg-white text-stone-800 border border-[#F4E1D9] rounded-bl-xs' }}">
                @if (! $isCustomer)
                    <div class="flex items-center gap-1.5 mb-1.5 pb-1 border-b border-stone-100">
                        <span class="font-bold text-[11px] sm:text-xs text-[#6B0F1A]">{{ $storeSenderName }}</span>
                        <span class="text-[9px] sm:text-[10px] px-1.5 py-0.5 bg-rose-50 text-[#6B0F1A] font-bold rounded">{{ $senderBadge }}</span>
                    </div>
                @endif
                @if ($attachmentUrl)
                    <a href="{{ $attachmentUrl }}" target="_blank" rel="noopener">
                        <img src="{{ $attachmentUrl }}"
                             alt="Lampiran chat"
                             loading="lazy"
                             class="mb-2 max-h-60 sm:max-h-80 lg:max-h-96 max-w-full rounded-xl object-contain border border-stone-100">
                    </a>
                @endif
                @if (filled($msg->message))
                    <p class="whitespace-pre-wrap leading-relaxed">{{ $msg->message }}</p>
                @endif
                <div class="text-[10px] sm:text-[11px] mt-1 flex items-center justify-end gap-1.5 {{ $isCustomer ? 'text-rose-200' : 'text-stone-400' }}">
                    <span>{{ $msg->created_at->format('H:i') }}</span>
                    @if ($isCustomer)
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
